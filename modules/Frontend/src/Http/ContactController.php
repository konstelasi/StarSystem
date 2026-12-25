<?php

namespace Modules\Frontend\Http;

use App\Http\Controllers\Controller;
use App\Mail\MailSetup;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Modules\Frontend\Contact\ContactForm;
use Modules\Frontend\Contact\NewMessage;
use Modules\Frontend\Contact\VisitorMessage;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\PageRenderer;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Takes what a visitor sends through the contact form. Anybody can call it, so
 * it stores nothing but a message, within limits, and it has no session: a
 * refused form is drawn again in the answer itself, and a sent one leads back
 * to the page.
 */
class ContactController extends Controller
{
    /** Messages one network address may send to a site in ten minutes. Many phones can share one address. */
    private const PER_VISITOR = 10;

    /** Good messages one network address may send to a site in a day, so it can't use up the site's. */
    private const PER_VISITOR_A_DAY = 30;

    /** Messages a site takes in a day. Likely spam has as many of its own, so it can't use up the others'. */
    private const PER_SITE = 200;

    /** A message with more web addresses than this is likely spam. */
    private const MOST_LINKS = 3;

    private const NOT_STORED = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly ContactForm $form,
        private readonly PageRenderer $renderer,
        private readonly CurrentSite $site,
    ) {}

    public function __invoke(Request $request): Response|RedirectResponse
    {
        $page = $this->settings->contact()['page'];
        abort_if($page === '' || $request->post('page') !== $page, 404, '', self::NOT_STORED);
        abort_if($this->fromAnotherWebsite($request), 403, '', self::NOT_STORED);

        // A draft or a page since renamed shows no form, so it takes nothing.
        $match = $this->form->match();
        abort_unless($this->form->isOn($match), 404, '', self::NOT_STORED);

        // Not through redirect(), which would write the address in full.
        $sent = new RedirectResponse($this->form->pagePath($match).'?sent=1#contact-form', 303, self::NOT_STORED);

        // Only a program fills in the field nobody sees. It is told what a person would be.
        if (! in_array($request->post('website'), [null, ''], true)) {
            return $sent;
        }

        $typed = [
            'name' => $this->line($request->post('name')),
            'email' => $this->line($request->post('email')),
            'phone' => $this->line($request->post('phone')),
            'message' => $this->text($request->post('message')),
        ];

        // Counted before anything is checked, so wrong tries count too.
        if (RateLimiter::hit($this->visitorKey($request), 600) > self::PER_VISITOR) {
            return $this->refused($match, $typed, $this->tooMany(), 429);
        }

        $problems = $this->problems($typed);

        if ($problems !== []) {
            return $this->refused($match, $typed, $problems, 422);
        }

        // Only what is about to be kept counts for a day, so wrong tries use up none of it.
        if (RateLimiter::hit($this->visitorKey($request).':day', 86400) > self::PER_VISITOR_A_DAY) {
            return $this->refused($match, $typed, $this->tooMany(), 429);
        }

        $suspicious = preg_match_all('~https?://|(?<![/.\w])www\.~i', $typed['name']."\n".$typed['message']) > self::MOST_LINKS;

        if (RateLimiter::hit(($suspicious ? 'contact-spam:' : 'contact:').$this->site->tenantId(), 86400) > self::PER_SITE) {
            // The Messages page tells the owner that people were turned away.
            if (! $suspicious) {
                Cache::put($this->form->fullKey(), now()->toIso8601String(), 86400);
            }

            return $this->refused($match, $typed, $this->tooMany(), 429);
        }

        $this->tell(VisitorMessage::create([
            ...$typed,
            'phone' => $typed['phone'] === '' ? null : $typed['phone'],
            'page' => $page,
            'suspicious' => $suspicious,
        ]));

        return $sent;
    }

    /**
     * A refused form is shown at the address it was sent to. Whoever opens that
     * address afterwards is led to the page with the form.
     */
    public function show(): RedirectResponse
    {
        $match = $this->form->match();
        abort_unless($this->form->isOn($match), 404, '', self::NOT_STORED);

        return new RedirectResponse($this->form->pagePath($match), 303, self::NOT_STORED);
    }

    /**
     * Emails the owner, when an address is set and the install can send mail.
     * It goes after the answer, so a slow mail server keeps nobody waiting, and
     * the message is kept when sending fails.
     */
    private function tell(VisitorMessage $message): void
    {
        $to = $this->settings->contact()['email'];

        if ($to === '' || $message->suspicious || ! MailSetup::configured()) {
            return;
        }

        $siteName = $this->site->get()->name;

        defer(function () use ($to, $message, $siteName): void {
            try {
                Mail::to($to)->send(new NewMessage($message, $siteName));
            } catch (Throwable $e) {
                report($e);
                $message->update(['mail_failed' => true]);
            }
        });
    }

    /**
     * Browsers name the website a form was sent from. A request without the
     * header is let through, since the limits hold for it all the same.
     */
    private function fromAnotherWebsite(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return $origin !== null && strcasecmp((string) parse_url($origin, PHP_URL_HOST), $request->getHost()) !== 0;
    }

    /**
     * The network address is counted here and never kept with a message. One
     * connection is given a whole block of IPv6 addresses, so the block counts.
     */
    private function visitorKey(Request $request): string
    {
        $address = (string) $request->ip();
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? (string) inet_pton($address) : '';

        // An IPv4 address written as IPv6 starts like every other one, so it counts whole.
        if (strlen($packed) === 16 && ! str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $address = bin2hex(substr($packed, 0, 8));
        }

        return 'contact:'.$this->site->tenantId().':'.hash('sha256', $address);
    }

    /**
     * A field of one line. Line breaks and other control characters would end
     * up in the headers of the email about the message.
     */
    private function line(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\p{Cc}+/u', ' ', mb_scrub($value, 'UTF-8'))) : '';
    }

    /**
     * The message. A browser sends each line break as two characters and counts it as one.
     */
    private function text(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8'));

        return trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text));
    }

    /**
     * @param  array<string, string>  $typed
     * @return array<string, string> One sentence for each field that is wrong, in the site's language.
     */
    private function problems(array $typed): array
    {
        $say = fn (string $sentence): string => (string) __($sentence, [], $this->form->locale());
        $email = $say('Write an email address, such as name@example.com.');

        $errors = Validator::make($typed, [
            'name' => ['required', 'max:120'],
            'email' => ['required', 'max:190', 'email:rfc', 'not_regex:/[\s<>]/'],
            'phone' => ['max:40'],
            'message' => ['required', 'max:5000'],
        ], [
            'name.required' => $say('Write your name.'),
            'name.max' => $say('Keep the name within 120 characters.'),
            'email.required' => $say('Write your email address.'),
            'email.max' => $say('Keep the email address within 190 characters.'),
            'email.email' => $email,
            'email.not_regex' => $email,
            'phone.max' => $say('Keep the phone number within 40 characters.'),
            'message.required' => $say('Write your message.'),
            'message.max' => $say('Keep the message within 5,000 characters.'),
        ])->errors();

        return array_filter(array_combine(array_keys($typed), array_map(fn (string $field) => $errors->first($field), array_keys($typed))));
    }

    /**
     * @return array<string, string>
     */
    private function tooMany(): array
    {
        return ['form' => (string) __('Too many messages were sent just now. Try again later.', [], $this->form->locale())];
    }

    /**
     * The page again, with everything they typed and why it was not taken.
     *
     * @param  array<string, string>  $typed
     * @param  array<string, string>  $problems
     */
    private function refused(FrontendMatch $match, array $typed, array $problems, int $status): Response
    {
        return response($this->renderer->html($match, $typed, $problems), $status, [
            ...self::NOT_STORED,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ]);
    }
}
