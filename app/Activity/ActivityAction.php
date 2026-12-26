<?php

namespace App\Activity;

/**
 * Every kind of event the activity log records, with the short label the
 * Activity page shows.
 *
 * The code owns this list. A row in ss_activity keeps its action name for
 * good, so rename one only with a migration for the rows already written.
 */
final class ActivityAction
{
    public const LOGIN = 'auth.login';

    public const LOGIN_FAILED = 'auth.failed';

    public const LOGOUT = 'auth.logout';

    public const PASSWORD_RESET = 'auth.password_reset';

    public const PASSWORD_CHANGED = 'auth.password_changed';

    public const SESSIONS_ENDED = 'auth.sessions_ended';

    public const TWO_FACTOR_ENABLED = 'auth.two_factor_enabled';

    public const TWO_FACTOR_DISABLED = 'auth.two_factor_disabled';

    public const TWO_FACTOR_FAILED = 'auth.two_factor_failed';

    public const USER_ROLE_CHANGED = 'user.role_changed';

    public const USER_REMOVED = 'user.removed';

    public const USER_JOINED = 'user.joined';

    public const OWNERSHIP_TRANSFERRED = 'user.ownership_transferred';

    public const USER_SUSPENDED = 'user.suspended';

    public const USER_RESUMED = 'user.resumed';

    public const USER_SIGNED_OUT = 'user.signed_out';

    public const USER_RESET_LINK = 'user.reset_link';

    public const INVITE_SENT = 'invite.sent';

    public const INVITE_RESENT = 'invite.resent';

    public const INVITE_WITHDRAWN = 'invite.withdrawn';

    public const ROLE_CREATED = 'role.created';

    public const ROLE_UPDATED = 'role.updated';

    public const ROLE_DELETED = 'role.deleted';

    public const ROLE_DUPLICATED = 'role.duplicated';

    public const TWO_FACTOR_REQUIREMENT_CHANGED = 'role.two_factor_changed';

    public const KEY_CREATED = 'api_key.created';

    public const KEY_UPDATED = 'api_key.updated';

    public const KEY_ROTATED = 'api_key.rotated';

    public const KEY_REVOKED = 'api_key.revoked';

    public const AI_APPS_SWITCHED_ON = 'ai_apps.switched_on';

    public const AI_APPS_SWITCHED_OFF = 'ai_apps.switched_off';

    public const AI_APP_CONNECTED = 'ai_app.connected';

    public const AI_APP_RENEWED = 'ai_app.renewed';

    public const WEBHOOK_ADDED = 'webhook.added';

    public const WEBHOOK_SWITCHED = 'webhook.switched';

    public const WEBHOOK_DELETED = 'webhook.deleted';

    public const SITE_UPDATED = 'site.updated';

    public const MODEL_CREATED = 'model.created';

    public const MODEL_UPDATED = 'model.updated';

    public const MODEL_DELETED = 'model.deleted';

    public const HISTORY_UPDATED = 'site.history_updated';

    public const ENTRY_HISTORY_DELETED = 'entry.history_deleted';

    public const MODEL_MADE_PUBLIC = 'public_access.opened';

    public const MODEL_MADE_PRIVATE = 'public_access.closed';

    public const PUBLISHED_BOX_CHANGED = 'public_access.box_changed';

    public const AI_CONNECTED = 'ai.connected';

    public const AI_REMOVED = 'ai.removed';

    public const PREVIEW_ADDRESS_SET = 'preview.address_set';

    public const PREVIEW_ADDRESS_REMOVED = 'preview.address_removed';

    public const ACCOUNT_UPDATED = 'account.updated';

    public const ACCOUNT_EMAIL_REQUESTED = 'account.email_requested';

    public const ACCOUNT_DELETED = 'account.deleted';

    public const IMPORT_STARTED = 'import.started';

    public const IMPORT_FINISHED = 'import.finished';

    public const IMPORT_UNDONE = 'import.undone';

    public const INSTALL_UPDATE_STARTED = 'install.update_started';

    public const INSTALL_UPDATE_FINISHED = 'install.update_finished';

    public const INSTALL_UPDATE_FAILED = 'install.update_failed';

    public const INSTALL_MODULE_UPLOADED = 'install.module_uploaded';

    public const INSTALL_MODULE_ENABLED = 'install.module_enabled';

    public const INSTALL_MODULE_DISABLED = 'install.module_disabled';

    public const INSTALL_MODULE_UPGRADED = 'install.module_upgraded';

    public const INSTALL_MODULE_REMOVED = 'install.module_removed';

    public const INSTALL_MAIL_CHANGED = 'install.mail_changed';

    public const INSTALL_MAIL_REMOVED = 'install.mail_removed';

    public const INSTALL_OWNERSHIP = 'install.ownership_transferred';

    public const INSTALL_RECOVERY_USED = 'install.recovery_used';

    public const INSTALL_RESET_LINK = 'install.reset_link';

    public const INSTALL_TWO_FACTOR_REMOVED = 'install.two_factor_removed';

    public const INSTALL_TICK_RENEWED = 'install.tick_renewed';

    public const INSTALL_KEEPING_CHANGED = 'install.keeping_changed';

    public const INSTALL_DATABASE_COPIED = 'install.database_copied';

    /**
     * The install log's actions, with their labels. A site's Activity page
     * never lists them.
     *
     * @return array<string, string>
     */
    public static function install(): array
    {
        return [
            self::INSTALL_UPDATE_STARTED => 'Started an update',
            self::INSTALL_UPDATE_FINISHED => 'An update finished',
            self::INSTALL_UPDATE_FAILED => 'An update failed',
            self::INSTALL_MODULE_UPLOADED => 'Uploaded a module',
            self::INSTALL_MODULE_ENABLED => 'Turned on a module',
            self::INSTALL_MODULE_DISABLED => 'Turned off a module',
            self::INSTALL_MODULE_UPGRADED => 'Updated a module',
            self::INSTALL_MODULE_REMOVED => 'Removed a module',
            self::INSTALL_MAIL_CHANGED => 'Changed the mail settings',
            self::INSTALL_MAIL_REMOVED => 'Removed the saved mail settings',
            self::INSTALL_OWNERSHIP => 'Handed over ownership of the installation',
            self::INSTALL_RECOVERY_USED => 'Used the owner recovery file',
            self::INSTALL_RESET_LINK => 'Made a password reset link for an account',
            self::INSTALL_TWO_FACTOR_REMOVED => 'Turned off two-factor sign-in for an account',
            self::INSTALL_TICK_RENEWED => 'Renewed the secret address for background work',
            self::INSTALL_KEEPING_CHANGED => 'Changed how long records are kept',
            self::INSTALL_DATABASE_COPIED => 'Downloaded a copy of the database',
        ];
    }

    /**
     * The actions by area, each with its label.
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        return [
            'Sign-in' => [
                self::LOGIN => 'Signed in',
                self::LOGIN_FAILED => 'Failed to sign in',
                self::LOGOUT => 'Signed out',
                self::PASSWORD_RESET => 'Reset a forgotten password',
                self::PASSWORD_CHANGED => 'Changed their password',
                self::SESSIONS_ENDED => 'Signed out their other devices',
                self::TWO_FACTOR_ENABLED => 'Turned on two-factor sign-in',
                self::TWO_FACTOR_DISABLED => 'Turned off two-factor sign-in',
                self::TWO_FACTOR_FAILED => 'Gave a wrong two-factor code',
            ],
            'People' => [
                self::USER_ROLE_CHANGED => 'Changed someone\'s role',
                self::USER_REMOVED => 'Removed someone from the site',
                self::USER_JOINED => 'Joined the site',
                self::OWNERSHIP_TRANSFERRED => 'Handed over ownership of the installation',
                self::USER_SUSPENDED => 'Paused someone\'s access',
                self::USER_RESUMED => 'Resumed someone\'s access',
                self::USER_SIGNED_OUT => 'Signed someone out of their devices',
                self::USER_RESET_LINK => 'Made a password reset link for someone',
                self::INVITE_SENT => 'Invited someone',
                self::INVITE_RESENT => 'Sent an invitation again',
                self::INVITE_WITHDRAWN => 'Withdrew an invitation',
            ],
            'Roles' => [
                self::ROLE_CREATED => 'Created a role',
                self::ROLE_UPDATED => 'Changed a role',
                self::ROLE_DELETED => 'Deleted a role',
                self::ROLE_DUPLICATED => 'Copied a role',
                self::TWO_FACTOR_REQUIREMENT_CHANGED => 'Changed which roles must use two-factor sign-in',
            ],
            'API keys' => [
                self::KEY_CREATED => 'Created an API key',
                self::KEY_UPDATED => 'Changed an API key',
                self::KEY_ROTATED => 'Gave an API key a new secret',
                self::KEY_REVOKED => 'Revoked an API key',
            ],
            'Webhooks' => [
                self::WEBHOOK_ADDED => 'Added a webhook',
                self::WEBHOOK_SWITCHED => 'Switched a webhook on or off',
                self::WEBHOOK_DELETED => 'Deleted a webhook',
            ],
            'AI apps' => [
                self::AI_APPS_SWITCHED_ON => 'Let AI apps connect to the site',
                self::AI_APPS_SWITCHED_OFF => 'Stopped AI apps from connecting',
                self::AI_APP_CONNECTED => 'Connected an AI app',
                self::AI_APP_RENEWED => 'Renewed the connection of an AI app',
            ],
            'Site' => [
                self::SITE_UPDATED => 'Changed the site\'s settings',
                self::HISTORY_UPDATED => 'Changed how long old versions of entries are kept',
                self::MODEL_MADE_PUBLIC => 'Opened a model to everyone',
                self::MODEL_MADE_PRIVATE => 'Made a model private',
                self::PUBLISHED_BOX_CHANGED => 'Changed what publishes a model\'s entries',
                self::AI_CONNECTED => 'Set up AI help',
                self::AI_REMOVED => 'Turned off AI help',
                self::PREVIEW_ADDRESS_SET => 'Set where previews open',
                self::PREVIEW_ADDRESS_REMOVED => 'Removed the preview address',
            ],
            'Models' => [
                self::MODEL_CREATED => 'Created a model',
                self::MODEL_UPDATED => 'Changed a model',
                self::MODEL_DELETED => 'Deleted a model',
            ],
            'Entries' => [
                self::ENTRY_HISTORY_DELETED => 'Deleted the history of an entry',
            ],
            'Import' => [
                self::IMPORT_STARTED => 'Started an import from WordPress',
                self::IMPORT_FINISHED => 'Finished an import from WordPress',
                self::IMPORT_UNDONE => 'Undid an import from WordPress',
            ],
            'Account' => [
                self::ACCOUNT_UPDATED => 'Changed their profile',
                self::ACCOUNT_EMAIL_REQUESTED => 'Asked to change their email',
                self::ACCOUNT_DELETED => 'Deleted their account',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(array_merge(...array_values(self::groups())));
    }

    /**
     * The label for an action, or the action itself when it is one this
     * version doesn't know, such as a row written by a newer one.
     */
    public static function label(string $action): string
    {
        return array_merge(self::install(), ...array_values(self::groups()))[$action] ?? $action;
    }
}
