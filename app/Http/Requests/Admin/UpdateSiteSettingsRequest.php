<?php

namespace App\Http\Requests\Admin;

use App\Models\Site;
use App\Sites\CurrentSite;
use App\Sites\DomainName;
use App\Sites\SiteLanguage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The name, domains, language and time zone of the current site.
 */
class UpdateSiteSettingsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'domains' => ['required', 'array', 'list', 'max:20'],
            'domains.*' => ['required', 'string', 'max:300'],
            'main' => ['required', 'string'],
            // With the older names too, since some browsers and hosts still use them.
            'timezone' => ['required', 'timezone:all_with_bc'],
            'locale' => ['sometimes', 'required', Rule::in(array_column(SiteLanguage::options(app(CurrentSite::class)->get()->locale), 'code'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'domains.required' => 'List at least one domain.',
            'timezone.timezone' => 'Choose a time zone from the list, such as Asia/Jakarta.',
            'locale.in' => 'Choose a language from the list.',
            'domains.*.required' => 'Enter a domain, or remove this line.',
            'main.required' => 'Choose which domain is the main one.',
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkDomains($validator)];
    }

    /**
     * The domains as they are stored, the main one first.
     *
     * @return list<string>
     */
    public function domains(): array
    {
        $main = DomainName::normalise($this->string('main')->toString());
        $domains = array_map(fn (mixed $typed) => (string) DomainName::normalise((string) $typed), $this->array('domains'));

        return array_values(array_unique([(string) $main, ...$domains]));
    }

    private function checkDomains(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $site = app(CurrentSite::class)->get();
        $domains = [];

        foreach ($this->array('domains') as $position => $typed) {
            $domain = DomainName::normalise((string) $typed);

            if ($domain === null) {
                $validator->errors()->add("domains.{$position}", 'Enter the domain alone, such as toko.example, with no http://, port or path.');
            } elseif (in_array($domain, $domains, true)) {
                $validator->errors()->add("domains.{$position}", 'This domain is listed twice.');
            } elseif (Site::query()->whereKeyNot($site->id)->whereJsonContains('domains', $domain)->exists()) {
                $validator->errors()->add("domains.{$position}", 'Another site on this install already uses this domain.');
            }

            $domains[] = $domain;
        }

        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        if (! in_array(DomainName::normalise($this->string('main')->toString()), $domains, true)) {
            $validator->errors()->add('main', 'The main domain must be one of the listed domains. Choose another main domain before removing this one.');
        }

        // Removing the address the person is signed in at would pull the page
        // from under them on an install that only answers listed domains.
        $current = $this->getHost();

        if (in_array($current, $site->domains, true) && ! in_array($current, $domains, true)) {
            $validator->errors()->add('domains', "You are using {$current} right now. Sign in at another of this site's domains to remove it.");
        }
    }
}
