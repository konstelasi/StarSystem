<?php

namespace Modules\Frontend\Contact;

use App\Models\User;
use App\Slots\Slot;
use App\Slots\SlotPart;
use Modules\Frontend\FrontendSettings;

/**
 * On the dashboard, that the contact form's page is not one visitors can find,
 * so no message can come. It is for who reads them and who sets the form up.
 */
final class HiddenFormPart implements SlotPart
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly ContactForm $form,
    ) {}

    public function script(): string
    {
        return 'messages.js';
    }

    public function component(): string
    {
        return 'HiddenForm';
    }

    public function props(Slot $slot, User $user): ?array
    {
        $page = $this->settings->contact()['page'];

        if ($page === '' || ! ($user->can('frontend.messages') || $user->can('frontend.update')) || $this->form->isShown()) {
            return null;
        }

        return [
            'page' => $page,
            'url' => $user->can('frontend.view')
                ? route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'site'], false)
                : null,
        ];
    }
}
