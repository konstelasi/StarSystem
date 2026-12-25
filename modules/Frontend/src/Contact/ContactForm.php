<?php

namespace Modules\Frontend\Contact;

use App\Blocks\BlockList;
use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\EntryWritten;
use App\Models\SchemaField;
use App\Sites\CurrentSite;
use Illuminate\Support\HtmlString;
use Modules\Frontend\AddressLookup;
use Modules\Frontend\Blocks\ContactBlock;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRouter;
use Modules\Frontend\FrontendSettings;

/**
 * The form a visitor writes to the site's owner with. A site has one, on the
 * page at the root address that the Website page names.
 *
 * It carries no token and reads no session, so the page it is on stays the same
 * for every visitor and sets no cookie.
 */
final class ContactForm
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly FrontendRouter $router,
        private readonly AddressLookup $addresses,
        private readonly EntryManager $entries,
        private readonly EntryVersions $versions,
    ) {}

    /**
     * What visitors find at the address of the chosen page. The home page is at
     * "/", not under its own name.
     */
    public function match(): FrontendMatch
    {
        $page = $this->settings->contact()['page'];
        $match = $this->router->resolve($page);

        return $match->route?->homeSlug === $page ? $this->router->resolve('') : $match;
    }

    /**
     * An address of this site without scheme or host, so the browser keeps the
     * ones it has. Behind a proxy that ends https, a full address would say
     * http, and the form would not be sent. A folder the install is in stays.
     */
    public function path(string $address): string
    {
        return (string) parse_url(url($address), PHP_URL_PATH);
    }

    /**
     * Where visitors find the page the form is on, as a path.
     */
    public function pagePath(FrontendMatch $match): string
    {
        return $match->kind === FrontendMatch::HOME
            ? $this->path('').'/'
            : $this->path($this->settings->contact()['page']);
    }

    /**
     * Whether visitors can find the form. Without a page chosen there is none
     * to find, which counts as not shown.
     */
    public function isShown(): bool
    {
        return $this->settings->contact()['page'] !== '' && $this->isOn($this->match());
    }

    /**
     * Whether the form's page has a Contact form block a visitor gets, which
     * shows the form even in a theme that never prints it on its own.
     */
    public function isInBlocks(): bool
    {
        $match = $this->match();

        if (! $this->isOn($match)) {
            return false;
        }

        foreach ($match->model->fields as $field) {
            if ($field->type === 'blocks' && in_array(ContactBlock::KEY, array_column(BlockList::read(BlockList::visible($match->entry->fields[$field->key] ?? null)), 'type'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keeps the form on its page when that page's address changes, so the owner
     * doesn't stop getting messages without knowing. A draft counts too, since
     * a page is often renamed before it is published.
     */
    public function follow(EntryWritten $event): void
    {
        $page = $this->settings->contact()['page'];

        // A page taken out of the trash can come back under another address.
        if ($page === '' || ! in_array($event->change, [EntryChange::Updated, EntryChange::Restored], true)) {
            return;
        }

        $route = null;

        foreach ($this->settings->rows() as $row) {
            if ($row->modelId === $event->model->id && $row->isRoot()) {
                $route = $row;
            }
        }

        /** @var SchemaField|null $field */
        $field = $route === null ? null : $event->model->fields->firstWhere('id', $route->slugField);
        $entry = $field === null ? null : $this->entries->get($event->model, $event->entryId);

        if ($route === null || $field === null || $entry === null) {
            return;
        }

        $new = $entry->fields[$field->key] ?? null;

        if (! is_string($new) || $new === $page || preg_match(FrontendSettings::ADDRESS_PATTERN, $new) !== 1) {
            return;
        }

        $before = $this->versions->find($event->model, $entry->id, $this->entries->version($entry) - 1);

        // Another page can have taken the address while this one was in the trash, and has the form now.
        if ($before === null || $before->held($field)['value'] !== $page || $this->addresses->taken($event->model, $route, $page, $entry->id)) {
            return;
        }

        $this->settings->moveContactPage($page, $new);
    }

    /**
     * Whether what the address led to is the page the form is on.
     */
    public function isOn(FrontendMatch $match): bool
    {
        [$model, $route, $entry] = [$match->model, $match->route, $match->entry];

        if ($model === null || $route === null || $entry === null) {
            return false;
        }

        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);

        return $field !== null && $this->settings->isContactPage($route, $entry->fields[$field->key] ?? null);
    }

    /**
     * The form, ready to print, or nothing on every other page.
     *
     * @param  array<string, string>  $typed  What was typed into a form that was refused, by field.
     * @param  array<string, string>  $problems  Why it was refused, by field, or under "form" for the whole of it.
     * @param  bool  $sent  Whether a message was just sent.
     * @param  bool  $closed  Whether the button is off, on a page visitors can't see yet.
     */
    public function html(FrontendMatch $match, array $typed = [], array $problems = [], bool $sent = false, bool $closed = false): HtmlString
    {
        if (! $this->isOn($match)) {
            return new HtmlString('');
        }

        $contact = $this->settings->contact();

        return new HtmlString(view()->file(__DIR__.'/../../views/contact-form.blade.php', [
            // The fragment brings a visitor whose message was refused to the form, wherever on the page it is.
            'action' => $this->path('_contact').'#contact-form',
            'page' => $contact['page'],
            'note' => $contact['note'],
            'locale' => $this->locale(),
            'typed' => [...['name' => '', 'email' => '', 'phone' => '', 'message' => ''], ...$typed],
            'problems' => $problems,
            'sent' => $sent,
            'closed' => $closed,
        ])->render());
    }

    /**
     * Where it is noted that the form turned people away, having taken all it takes in a day.
     */
    public function fullKey(): string
    {
        return 'contact-full:'.$this->site->tenantId();
    }

    /**
     * The language of the form's words, which is the site's.
     */
    public function locale(): string
    {
        return $this->site->get()->locale ?: config()->string('app.locale');
    }
}
