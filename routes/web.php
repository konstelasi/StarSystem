<?php

use App\Access\Ability;
use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DatabaseCopyController;
use App\Http\Controllers\Admin\GuideController;
use App\Http\Controllers\Admin\HealthController;
use App\Http\Controllers\Admin\InstallLogController;
use App\Http\Controllers\Admin\InviteController;
use App\Http\Controllers\Admin\KeepingTimeController;
use App\Http\Controllers\Admin\MailController;
use App\Http\Controllers\Admin\OwnershipController;
use App\Http\Controllers\Admin\PasswordResetLinkController;
use App\Http\Controllers\Admin\PreviewAddressController;
use App\Http\Controllers\Admin\PublicAccessController;
use App\Http\Controllers\Admin\ReleaseNoticeController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\RunBackgroundWorkController;
use App\Http\Controllers\Admin\SiteSettingsController;
use App\Http\Controllers\Admin\TickSecretController;
use App\Http\Controllers\Admin\TwoFactorRequirementController;
use App\Http\Controllers\Admin\UpdateController;
use App\Http\Controllers\Admin\UserBulkController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserSessionController;
use App\Http\Controllers\Admin\UserSuspensionController;
use App\Http\Controllers\Auth\OwnerRecoveryController;
use App\Http\Controllers\InvitationController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// An invitation link. Open to anyone who holds it, so it is throttled, and
// outside `site.member` because the person is not a member yet.
Route::middleware('throttle:20,1')->group(function () {
    Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept');
});

// A locked-out install owner's way back, so it needs no sign-in. See the
// controller for what stands in for one.
Route::controller(OwnerRecoveryController::class)->prefix('owner-recovery')->name('owner-recovery')->group(function () {
    Route::get('/', 'show')->middleware('throttle:30,1,owner-recovery-page');

    Route::middleware('throttle:10,1,owner-recovery')->group(function () {
        Route::post('check', 'check')->name('.check');
        Route::post('/', 'store')->name('.store');
    });
});

Route::middleware(['auth', 'site.member', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::get('admin/guides/{name}', GuideController::class)->name('admin.guides.show')->where('name', '[a-z-]+');

    Route::get('admin/health', HealthController::class)->middleware('can:'.Ability::HEALTH_VIEW)->name('admin.health');

    Route::post('admin/health/run', RunBackgroundWorkController::class)->middleware(['can:manage-install', 'throttle:6,1'])->name('admin.health.run');

    Route::post('admin/health/tick-secret', TickSecretController::class)->middleware(['can:manage-install', RequirePassword::class, 'throttle:6,1'])->name('admin.health.tick-secret');

    Route::get('admin/activity', ActivityController::class)->middleware('can:'.Ability::ACTIVITY_VIEW)->name('admin.activity');
    Route::get('admin/activity/export', [ActivityController::class, 'export'])->middleware(['can:'.Ability::ACTIVITY_VIEW, 'throttle:6,1'])->name('admin.activity.export');

    // How long activity rows and trash are kept, for every site.
    Route::put('admin/activity/keeping', [KeepingTimeController::class, 'activity'])->middleware('can:manage-install')->name('admin.activity.keeping');
    Route::put('admin/health/trash', [KeepingTimeController::class, 'trash'])->middleware('can:manage-install')->name('admin.health.trash');

    // Which models anyone may read without signing in.
    Route::prefix('admin/public-access')->name('admin.public-access.')->controller(PublicAccessController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:'.Ability::PUBLIC_ACCESS_VIEW)->name('index');
        Route::put('{model}', 'update')->middleware('can:'.Ability::PUBLIC_ACCESS_UPDATE)->name('update')->whereNumber('model');
        Route::delete('{model}', 'destroy')->middleware('can:'.Ability::PUBLIC_ACCESS_UPDATE)->name('destroy')->whereNumber('model');
    });

    // The site's name and domains. A domain ends up in emailed links, so
    // changing them asks for the password again.
    Route::middleware(RequirePassword::class)->prefix('admin/site-settings')->name('admin.site-settings.')->controller(SiteSettingsController::class)->group(function () {
        Route::get('/', 'edit')->middleware('can:'.Ability::SITE_VIEW)->name('edit');
        Route::put('/', 'update')->middleware('can:'.Ability::SITE_UPDATE)->name('update');
    });

    // Who can use the site and as what. Changing it asks for the password
    // again, like modules and updates.
    Route::middleware(RequirePassword::class)
        ->prefix('admin/users')
        ->name('admin.users.')
        ->controller(UserController::class)
        ->group(function () {
            Route::get('/', 'index')->middleware('can:'.Ability::USERS_VIEW)->name('index');
            Route::get('{member}', 'show')->middleware('can:'.Ability::USERS_VIEW)->name('show')->whereNumber('member');
            Route::post('invites', [InviteController::class, 'store'])->middleware('can:'.Ability::USERS_INVITE)->name('invites.store');
            Route::post('invites/{invite}/resend', [InviteController::class, 'resend'])->middleware('can:'.Ability::USERS_INVITE)->name('invites.resend')->whereNumber('invite');
            Route::delete('invites/{invite}', [InviteController::class, 'destroy'])->middleware('can:'.Ability::USERS_INVITE)->name('invites.destroy')->whereNumber('invite');
            Route::put('bulk', [UserBulkController::class, 'update'])->middleware('can:'.Ability::USERS_UPDATE)->name('bulk.update');
            Route::delete('bulk', [UserBulkController::class, 'destroy'])->middleware('can:'.Ability::USERS_REMOVE)->name('bulk.destroy');
            Route::post('{member}/suspend', [UserSuspensionController::class, 'store'])->middleware('can:'.Ability::USERS_SUSPEND)->name('suspend')->whereNumber('member');
            Route::delete('{member}/suspend', [UserSuspensionController::class, 'destroy'])->middleware('can:'.Ability::USERS_SUSPEND)->name('resume')->whereNumber('member');
            Route::delete('{member}/sessions', [UserSessionController::class, 'destroy'])->middleware('can:'.Ability::USERS_SIGN_OUT)->name('sessions.destroy')->whereNumber('member');
            Route::post('{member}/reset-link', [PasswordResetLinkController::class, 'store'])->middleware(['can:'.Ability::USERS_RESET_PASSWORD, 'throttle:6,1'])->name('reset-link')->whereNumber('member');
            Route::post('ownership', OwnershipController::class)->middleware('can:transfer-ownership')->name('ownership');
            Route::put('{member}', 'update')->middleware('can:'.Ability::USERS_UPDATE)->name('update')->whereNumber('member');
            Route::delete('{member}', 'destroy')->middleware('can:'.Ability::USERS_REMOVE)->name('destroy')->whereNumber('member');
        });

    // The roles a site can give, behind the same password prompt.
    Route::middleware(RequirePassword::class)
        ->prefix('admin/roles')
        ->name('admin.roles.')
        ->controller(RoleController::class)
        ->group(function () {
            Route::get('/', 'index')->middleware('can:'.Ability::ROLES_VIEW)->name('index');
            Route::put('two-factor', TwoFactorRequirementController::class)->middleware('can:'.Ability::ROLES_UPDATE)->name('two-factor');
            Route::get('create', 'create')->middleware('can:'.Ability::ROLES_CREATE)->name('create');
            Route::post('/', 'store')->middleware('can:'.Ability::ROLES_CREATE)->name('store');
            Route::get('{role}', 'edit')->middleware('can:'.Ability::ROLES_VIEW)->name('edit');
            Route::put('{role}', 'update')->middleware('can:'.Ability::ROLES_UPDATE)->name('update');
            Route::delete('{role}', 'destroy')->middleware('can:'.Ability::ROLES_DELETE)->name('destroy');
            Route::post('{role}/duplicate', 'duplicate')->middleware('can:'.Ability::ROLES_CREATE)->name('duplicate');
        });

    // The keys outside programs use. A new secret is worth a password.
    Route::middleware(RequirePassword::class)
        ->prefix('admin/keys')
        ->name('admin.keys.')
        ->controller(ApiKeyController::class)
        ->group(function () {
            Route::get('/', 'index')->middleware('can:'.Ability::KEYS_VIEW)->name('index');
            Route::get('create', 'create')->middleware('can:'.Ability::KEYS_CREATE)->name('create');
            Route::post('/', 'store')->middleware('can:'.Ability::KEYS_CREATE)->name('store');
            Route::get('{key}', 'show')->middleware('can:'.Ability::KEYS_VIEW)->name('show')->whereNumber('key');
            Route::get('{key}/edit', 'edit')->middleware('can:'.Ability::KEYS_UPDATE)->name('edit')->whereNumber('key');
            Route::put('{key}', 'update')->middleware('can:'.Ability::KEYS_UPDATE)->name('update')->whereNumber('key');
            Route::post('{key}/rotate', 'rotate')->middleware('can:'.Ability::KEYS_UPDATE)->name('rotate')->whereNumber('key');
            Route::delete('{key}', 'revoke')->middleware('can:'.Ability::KEYS_REVOKE)->name('revoke')->whereNumber('key');
        });

    // Where a website built elsewhere shows drafts. Whoever has that address
    // receives what is previewed, so it asks for the password too.
    Route::middleware(RequirePassword::class)
        ->prefix('admin/preview-address')
        ->name('admin.preview-address.')
        ->controller(PreviewAddressController::class)
        ->group(function () {
            Route::get('/', 'edit')->middleware('can:'.Ability::KEYS_VIEW)->name('edit');
            Route::put('/', 'update')->middleware(['can:'.Ability::KEYS_CREATE, 'throttle:10,1,preview-address'])->name('update');
            Route::delete('/', 'destroy')->middleware('can:'.Ability::KEYS_REVOKE)->name('destroy');
        });

    // One mail server serves every site, so it is the install owner's.
    Route::controller(MailController::class)
        ->prefix('admin/mail')
        ->name('admin.mail')
        ->middleware(['can:manage-install', RequirePassword::class])
        ->group(function () {
            Route::get('/', 'edit');
            Route::put('/', 'update')->name('.update');
            Route::delete('/', 'destroy')->name('.destroy');
            Route::post('test', 'test')->middleware('throttle:6,1')->name('.test');
        });

    Route::get('admin/install-log', InstallLogController::class)->middleware('can:manage-install')->name('admin.install-log');

    // Help for someone who can't get in. It reaches the account on every
    // site, so it is the install owner's alone.
    Route::controller(AccountController::class)
        ->prefix('admin/accounts')
        ->name('admin.accounts')
        ->middleware(['can:manage-install', RequirePassword::class])
        ->group(function () {
            Route::get('/', 'index');
            Route::post('{account}/reset-link', 'resetLink')->middleware('throttle:6,1')->name('.reset-link')->whereNumber('account');
            Route::delete('{account}/two-factor', 'removeTwoFactor')->middleware('throttle:6,1')->name('.two-factor')->whereNumber('account');
        });

    // Updating replaces the program's files for every site, so it belongs to
    // the install owner alone.
    Route::controller(UpdateController::class)->prefix('admin/updates')->name('admin.updates')->middleware('can:manage-updates')->group(function () {
        Route::middleware(RequirePassword::class)->group(function () {
            Route::get('/', 'show');
            Route::post('start', 'start')->name('.start');
            Route::get('database-copy', DatabaseCopyController::class)->name('.copy');
        });

        Route::post('check', 'check')->name('.check');
        Route::get('notice', ReleaseNoticeController::class)->name('.notice');
        Route::post('step', 'step')->name('.step');
        Route::post('retry', 'retry')->name('.retry');
    });
});

require __DIR__.'/settings.php';
