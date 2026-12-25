<?php

namespace Modules\Frontend\Contact;

use App\Models\SchemaField;
use App\Sites\CurrentSite;
use Illuminate\Support\HtmlString;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendSettings;

/**
 * The form a visitor writes to the site's owner with. A site has one, on the
 * page at the root address that the Site page names.
 *
 * It carries no token and reads no session, so the page it is on stays the same
 * for every visitor and sets no cookie.
 */
final class ContactForm
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
    ) {}

    /**
     * Whether what the address led to is the page the form is on.
     */
    public function isOn(FrontendMatch $match): bool
    {
        $page = $this->settings->contact()['page'];
        [$model, $route, $entry] = [$match->model, $match->route, $match->entry];

        if ($page === '' || $model === null || $route === null || $entry === null || ! $route->isRoot()) {
            return false;
        }

        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);

        return $field !== null && ($entry->fields[$field->key] ?? null) === $page;
    }

    /**
     * The form, ready to print, or nothing on every other page.
     *
     * @param  array<string, string>  $typed  What was typed into a form that was refused, by field.
     * @param  array<string, string>  $problems  Why it was refused, by field, or under "form" for the whole of it.
     * @param  bool  $sent  Whether a message was just sent.
     */
    public function html(FrontendMatch $match, array $typed = [], array $problems = [], bool $sent = false): HtmlString
    {
        if (! $this->isOn($match)) {
            return new HtmlString('');
        }

        $contact = $this->settings->contact();

        return new HtmlString(view()->file(__DIR__.'/../../views/contact-form.blade.php', [
            'action' => url('_contact'),
            'page' => $contact['page'],
            'note' => $contact['note'],
            'locale' => $this->locale(),
            'typed' => [...['name' => '', 'email' => '', 'phone' => '', 'message' => ''], ...$typed],
            'problems' => $problems,
            'sent' => $sent,
        ])->render());
    }

    /**
     * The language of the form's words, which is the site's.
     */
    public function locale(): string
    {
        return $this->site->get()->locale ?: config()->string('app.locale');
    }
}
