<?php

use App\Http\Controllers\Auth\DevelopmentAdminController;
use App\Http\Controllers\Auth\PortalAccountController;
use App\Http\Controllers\Auth\PortalAccountLifecycleController;
use App\Http\Controllers\Auth\PortalOnboardingController;
use App\Http\Controllers\Auth\PortalSessionController;
use App\Http\Controllers\PortalOperationsController;
use App\Http\Middleware\RequireDevelopmentAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('api/dev/admin')->name('dev.admin.')->middleware(RequireDevelopmentAdmin::class)
    ->controller(DevelopmentAdminController::class)->group(function () {
        Route::get('csrf', 'csrf');
        Route::post('login', 'login')->middleware('throttle:5,1');
        Route::get('home', 'home')->name('home');
        Route::get('profile', 'profile');
        Route::patch('profile', 'updateProfile');
        Route::post('password', 'changePassword')
            ->middleware([RequireDevelopmentAdmin::class.':app.development_password_change', 'throttle:5,1']);
        Route::get('history', 'history');
        Route::get('devices', 'deviceIndex');
        Route::delete('devices/{device}', 'deviceRevoke')->whereNumber('device');
        Route::post('logout', 'logout')->name('logout');
        Route::post('logout-all', 'logoutAll')->name('logout-all');
    });

Route::prefix('api/portal')->name('portal.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalSessionController::class)->group(function () {
        Route::get('csrf', 'csrf')->name('csrf');
        Route::post('login', 'login')->middleware('throttle:5,1,portal-auth')->name('login');
        Route::get('session', 'session')->name('session');
        Route::get('home', 'home')->name('home');
        Route::post('logout', 'logout')->name('logout');
    });

Route::prefix('api/portal')->name('portal.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalOnboardingController::class)->group(function () {
        Route::get('onboarding', 'status')->name('onboarding');
        Route::post('onboarding', 'submit')->name('onboarding.submit');
        Route::get('creative-approvals', 'index')->name('creative-approvals');
        Route::get('creative-approvals/{candidate}', 'show')->whereNumber('candidate')->name('creative-approvals.show');
        Route::post('creative-approvals/{candidate}/decision', 'decision')->whereNumber('candidate')->name('creative-approvals.decision');
    });

Route::get('api/portal/accounts', [PortalAccountLifecycleController::class, 'index'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/local-admins', [PortalAccountController::class, 'localAdmins'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::post('api/portal/accounts/{account}/reset-admin-password', [PortalAccountController::class, 'resetAdminPassword'])
    ->whereNumber('account')->middleware([RequireDevelopmentAdmin::class.':app.development_portal',
        RequireDevelopmentAdmin::class.':app.development_password_change', 'throttle:5,1,portal-admin-reset']);

Route::prefix('api/portal/accounts/{account}')->where(['account' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalAccountLifecycleController::class)->group(function () {
        Route::get('/', 'show');
        Route::get('history', 'history');
        Route::post('suspend', 'suspend');
        Route::post('resume', 'resume');
        Route::post('resign', 'resign');
        Route::post('reactivate', 'reactivate');
        Route::post('transfer', 'transfer');
        Route::put('assessment-hrd', 'assessmentHrd');
        Route::patch('name', 'correctMemberName');
        Route::post('revoke-sessions', 'revokeSessions');
    });

Route::patch('api/portal/account/department', [PortalAccountLifecycleController::class, 'transferOwn'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')->name('portal.account.department');

Route::prefix('api/portal/account')->name('portal.account.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalAccountController::class)->group(function () {
        Route::get('photo', 'photo')->name('photo');
        Route::post('photo', 'replacePhoto')->name('photo.replace');
        Route::delete('photo', 'removePhoto')->name('photo.remove');
        Route::get('/', 'profile')->name('profile');
        Route::patch('/', 'updateProfile')->name('profile.update');
        Route::post('password', 'changePassword')->name('password')
            ->middleware([RequireDevelopmentAdmin::class.':app.development_password_change', 'throttle:5,1,portal-password']);
        Route::get('preferences', 'preferences')->name('preferences');
        Route::get('departments', 'departments')->name('departments');
        Route::put('preferences', 'savePreferences')->name('preferences.save');
        Route::get('devices', 'devices')->name('devices');
        Route::delete('devices/{device}', 'revokeDevice')->whereNumber('device')->name('devices.revoke');
        Route::post('logout-all', 'logoutAll')->name('logout-all');
        Route::get('history', 'history')->name('history');
    });

require __DIR__.'/portal/support.php';

Route::get('api/portal/dashboard/admin', [PortalOperationsController::class, 'adminDashboard'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership', [PortalOperationsController::class, 'leadership'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership/design', [PortalOperationsController::class, 'leadershipDesign'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/operations/activity', [PortalOperationsController::class, 'activity'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::match(['get', 'post'], 'api/portal/operations/database-health', [PortalOperationsController::class, 'health'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

require __DIR__.'/portal/notifications.php';

require __DIR__.'/portal/messages.php';

require __DIR__.'/portal/odcs/design.php';

require __DIR__.'/portal/creative-space.php';

require __DIR__.'/portal/forms.php';

require __DIR__.'/portal/odcs/production.php';

require __DIR__.'/portal/retail.php';

// Fixture routes retain their separate testing-only gate.
require __DIR__.'/fixtures/auth.php';

require __DIR__.'/fixtures/communication.php';

require __DIR__.'/fixtures/support.php';

require __DIR__.'/fixtures/odcs/design.php';

require __DIR__.'/fixtures/odcs/video.php';

require __DIR__.'/fixtures/odcs/photo.php';

require __DIR__.'/fixtures/odcs/production.php';

require __DIR__.'/fixtures/creative-space.php';

require __DIR__.'/fixtures/retail.php';
require __DIR__.'/fixtures/forms.php';
