<?php

use App\Http\Controllers\Auth\DevelopmentAdminController;
use App\Http\Controllers\Auth\DoranFixtureLoginController;
use App\Http\Controllers\Auth\FixtureOnboardingController;
use App\Http\Controllers\Auth\FixturePortalController;
use App\Http\Controllers\Auth\LocalPortalSessionController;
use App\Http\Controllers\Auth\PortalAccountController;
use App\Http\Controllers\Auth\PortalAccountLifecycleController;
use App\Http\Controllers\Auth\PortalOnboardingController;
use App\Http\Controllers\Auth\PortalSessionController;
use App\Http\Controllers\FixtureAssessmentController;
use App\Http\Controllers\FixtureCommunicationController;
use App\Http\Controllers\FixtureCreativeSpaceController;
use App\Http\Controllers\FixtureDesignController;
use App\Http\Controllers\FixtureLoginSupportController;
use App\Http\Controllers\FixtureOperationsController;
use App\Http\Controllers\FixturePhotoController;
use App\Http\Controllers\FixtureSupportController;
use App\Http\Controllers\FixtureVideoController;
use App\Http\Controllers\PortalCreativeAssessmentController;
use App\Http\Controllers\PortalCreativeReportController;
use App\Http\Controllers\PortalCreativeSpaceController;
use App\Http\Controllers\PortalDesignCancellationController;
use App\Http\Controllers\PortalDesignDraftController;
use App\Http\Controllers\PortalDesignHandoffController;
use App\Http\Controllers\PortalDesignPauseController;
use App\Http\Controllers\PortalDesignReplacementController;
use App\Http\Controllers\PortalDesignRequestController;
use App\Http\Controllers\PortalDesignSpecialController;
use App\Http\Controllers\PortalDesignWorkController;
use App\Http\Controllers\PortalFormDraftController;
use App\Http\Controllers\PortalFormResponseController;
use App\Http\Controllers\PortalLoginSupportController;
use App\Http\Controllers\PortalMessageController;
use App\Http\Controllers\PortalNotificationController;
use App\Http\Controllers\PortalOperationsController;
use App\Http\Controllers\PortalPhotoMoodboardController;
use App\Http\Controllers\PortalProductionAgendaController;
use App\Http\Controllers\PortalProductionIntakeController;
use App\Http\Controllers\PortalProductionOutputController;
use App\Http\Controllers\PortalRetailKvController;
use App\Http\Controllers\PortalRetailOpeningController;
use App\Http\Controllers\PortalRetailStoreController;
use App\Http\Controllers\PortalSupportController;
use App\Http\Controllers\PortalVideoPreproductionController;
use App\Http\Middleware\RequireDevelopmentAdmin;
use App\Http\Middleware\RequireLocalPortalFixture;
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

Route::prefix('api/portal/support')->name('portal.support.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalLoginSupportController::class)->group(function () {
        Route::post('login-tickets', 'store')->middleware('throttle:10,1,portal-login-support');
        Route::get('login-queue', 'queue')->name('login-queue');
        Route::get('login-queue/{reference}', 'show')->whereUuid('reference')->name('login-detail');
        Route::post('login-queue/{reference}/{action}', 'update')->whereUuid('reference')
            ->whereIn('action', ['assign', 'reopen', 'status', 'follow-up', 'request-handoff']);
    });

Route::prefix('api/portal/support/tickets')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalSupportController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('/', 'index');
        Route::get('queue', 'queue');
        Route::get('summary', 'summary');
        Route::get('{ticket}', 'show')->whereNumber('ticket');
        Route::get('{ticket}/attachment', 'attachment')->whereNumber('ticket');
        Route::post('{ticket}/claim', 'claim')->whereNumber('ticket');
        Route::patch('{ticket}/status', 'status')->whereNumber('ticket');
        Route::post('{ticket}/assignment', 'assign')->whereNumber('ticket');
        Route::post('{ticket}/handoff-request', 'requestHandoff')->whereNumber('ticket');
    });

Route::get('api/portal/support/guides', [PortalSupportController::class, 'guides'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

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

Route::prefix('api/portal/notifications')->name('portal.notifications.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalNotificationController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('read-all', 'readAll');
        Route::post('broadcast-auth', 'authorizeChannel');
        Route::post('{notification}/read', 'read')->whereNumber('notification');
        Route::post('{notification}/open', 'open')->whereNumber('notification');
    });

Route::prefix('api/portal/messages')->name('portal.messages.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalMessageController::class)->group(function () {
        Route::get('contacts', 'contacts');
        Route::get('conversations', 'index')->name('index');
        Route::post('conversations', 'store');
        Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation')->name('history');
        Route::post('conversations/{conversation}/messages', 'send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/media', 'media')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}', 'showMessage')->whereNumber(['conversation', 'message'])->name('show');
        Route::get('conversations/{conversation}/messages/{message}/reference', 'openReference')->whereNumber(['conversation', 'message']);
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->whereNumber(['conversation', 'message']);
        Route::post('conversations/{conversation}/read', 'checkpoint')->whereNumber('conversation');
        Route::patch('conversations/{conversation}/preferences', 'preferences')->whereNumber('conversation');
    });

Route::prefix('api/portal/odcs/design/drafts')->name('portal.design.drafts.')
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignDraftController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store');
        Route::get('{draft}', 'show')->whereNumber('draft');
        Route::patch('{draft}', 'update')->whereNumber('draft');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignRequestController::class)->group(function () {
        Route::get('drafts/{draft}/estimate', 'estimate')->whereNumber('draft');
        Route::post('drafts/{draft}/submit', 'submit')->whereNumber('draft');
        Route::get('requests', 'index')->name('portal.design.requests.index');
        Route::get('requests/{design}', 'show')->whereNumber('design')->name('portal.design.requests.show');
        Route::get('requests/{design}/briefs', 'briefs')->whereNumber('design');
        Route::get('requests/{design}/history', 'history')->whereNumber('design');
        Route::post('requests/{design}/return', 'returnBrief')->whereNumber('design');
        Route::post('requests/{design}/resubmit', 'resubmit')->whereNumber('design');
        Route::patch('requests/{design}/target', 'updateTarget')->whereNumber('design');
        Route::post('requests/{design}/target-changes', 'requestTargetChange')->whereNumber('design');
        Route::post('requests/{design}/target-changes/{change}/decision', 'decideTargetChange')->whereNumber(['design', 'change']);
        Route::post('requests/{design}/acc', 'accept')->whereNumber('design');
    });

Route::prefix('api/portal/odcs/design/requests/{design}')->where(['design' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignWorkController::class)->group(function () {
        Route::post('start', 'start');
        Route::post('reassign', 'reassign');
        Route::post('urgent', 'requestUrgent');
        Route::post('urgent/decision', 'decideUrgent');
        Route::get('outputs', 'outputs');
        Route::get('outputs/{version}/file', 'outputFile')->whereNumber('version');
        Route::post('outputs', 'submitOutput');
        Route::post('review-spv', 'review');
        Route::post('review-orderer', 'reviewOrderer');
        Route::post('estimate-minor', 'estimateMinor');
        Route::get('timing', 'timing');
    });

Route::prefix('api/portal/odcs/design/special')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->where(['project' => '[0-9]+', 'milestone' => '[0-9]+', 'account' => '[0-9]+', 'category' => '[a-z0-9-]+'])
    ->controller(PortalDesignSpecialController::class)->group(function () {
        Route::post('/', 'store');
        Route::match(['put', 'delete'], 'external-categories/{category}/{account}', 'grant');
        Route::get('{project}', 'show');
        Route::post('{project}/client-acc', 'clientAcc');
        Route::post('{project}/ceo-decision', 'ceoDecision');
        Route::post('{project}/close', 'close');
        Route::post('{project}/milestones', 'milestone');
        Route::put('{project}/milestones/{milestone}', 'milestone');
        Route::post('{project}/milestones/{milestone}/{action}', 'milestoneAction')->whereIn('action', ['estimate', 'confirm', 'finish']);
    });

Route::prefix('api/portal/odcs/design/requests/{design}')->where(['design' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignHandoffController::class)->group(function () {
        Route::post('handoff', 'choose');
        Route::post('handoff/confirm', 'confirm');
        Route::post('rating', 'rate');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignReplacementController::class)->group(function () {
        Route::get('replacements', 'index');
        Route::post('requests/{design}/replacements', 'propose')->whereNumber('design');
        Route::post('requests/{design}/replacements/{proposal}/decision', 'decide')->whereNumber(['design', 'proposal']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignPauseController::class)->group(function () {
        Route::get('pause-requests', 'index');
        Route::post('requests/{design}/pause-requests', 'requestPause')->whereNumber('design');
        Route::post('requests/{design}/pause', 'pause')->whereNumber('design');
        Route::post('requests/{design}/pause-requests/{pause}/decision', 'decide')->whereNumber(['design', 'pause']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalDesignCancellationController::class)->group(function () {
        Route::get('cancellations', 'index');
        Route::post('requests/{design}/cancellations', 'requestCancellation')->whereNumber('design');
        Route::post('requests/{design}/cancel', 'cancel')->whereNumber('design');
        Route::post('requests/{design}/cancellations/{cancellation}/decision', 'decide')->whereNumber(['design', 'cancellation']);
    });

Route::prefix('api/portal/creative-space/reports/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalCreativeReportController::class)->group(function () {
        Route::get('/', 'detail');
        Route::get('summary', 'summary');
        Route::get('pdf', 'pdf');
    });

Route::prefix('api/portal/creative-space/assessments/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalCreativeAssessmentController::class)->group(function () {
        Route::put('/', 'save');
        Route::post('publish', 'publish');
        Route::post('correct', 'correct');
    });

Route::prefix('api/portal/creative-space')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalCreativeSpaceController::class)->group(function () {
        Route::get('directory', 'index');
        Route::get('showcase/{member}', 'showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->whereNumber('member');
        Route::patch('showcase/{member}/name', 'rename')->whereNumber('member');
        Route::put('showcase/{member}/work-profile', 'updateWorkProfile')->whereNumber('member');
        Route::get('membership-history/{member}', 'history')->whereNumber('member');
    });

Route::prefix('api/portal/forms/drafts')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalFormDraftController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{form}', 'show')->whereNumber('form');
        Route::put('{form}', 'update')->whereNumber('form');
        Route::post('{form}/preview', 'preview')->whereNumber('form');
        Route::post('{form}/publish', 'publish')->whereNumber('form');
        Route::post('{form}/close', 'close')->whereNumber('form');
    });

Route::prefix('api/portal/forms/{form}/responses')->where(['form' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalFormResponseController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('export', 'export');
        Route::put('access/{account}', 'setAccess')->whereNumber('account');
        Route::post('/', 'store');
        Route::put('{response}', 'update')->whereNumber('response');
        Route::delete('{response}', 'delete')->whereNumber('response');
    });

Route::prefix('api/portal/forms/{form}/public')->where(['form' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalFormResponseController::class)->group(function () {
        Route::get('/', 'publicForm');
        Route::post('/', 'publicSubmit')->middleware('throttle:15,1,public-form');
    });

Route::prefix('api/portal/odcs/production/agendas')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalProductionAgendaController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{agenda}', 'show')->whereNumber('agenda');
        Route::patch('{agenda}', 'update')->whereNumber('agenda');
        Route::post('{agenda}/cancel', 'cancel')->whereNumber('agenda');
    });

Route::prefix('api/portal/odcs/production/requests/{production}')->where(['production' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalVideoPreproductionController::class)->group(function () {
        Route::get('preproduction', 'show');
        Route::put('preproduction', 'save');
        Route::put('preproduction/priority', 'priority');
        Route::put('assignments/{stage}', 'assign');
    });

Route::prefix('api/portal/odcs/production/requests/{production}/outputs')->where(['production' => '[0-9]+', 'output' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalProductionOutputController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('{output}/review', 'review');
        Route::post('{output}/revise', 'revise');
        Route::post('{output}/accept', 'accept');
        Route::post('{output}/publication', 'publication');
    });

Route::prefix('api/portal/odcs/production/requests/{production}/moodboards')->where(['production' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalPhotoMoodboardController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::put('assignment', 'assign');
        Route::post('{version}/decision', 'decide')->whereNumber('version');
    });

Route::prefix('api/portal/odcs/production/requests')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalProductionIntakeController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{production}', 'show')->whereNumber('production');
        Route::get('{production}/briefs', 'history')->whereNumber('production');
        Route::put('{production}/brief', 'updateBrief')->whereNumber('production');
        Route::post('{production}/submit', 'submit')->whereNumber('production');
        Route::post('{production}/brief-acc', 'approveVideoBrief')->whereNumber('production');
    });

Route::prefix('api/portal/retail')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalRetailStoreController::class)->group(function () {
        Route::put('branding-access/{account}', 'access')->whereNumber('account');
        Route::get('vendors', 'vendors');
        Route::get('stores', 'index');
        Route::post('stores', 'store');
        Route::get('stores/{store}', 'show')->whereNumber('store');
        Route::patch('stores/{store}', 'update')->whereNumber('store');
        Route::get('stores/{store}/history', 'history')->whereNumber('store');
    });

Route::prefix('api/portal/retail')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalRetailOpeningController::class)->group(function () {
        Route::get('timeline', 'timeline');
        Route::get('stores/{store}/openings', 'index')->whereNumber('store');
        Route::post('stores/{store}/openings', 'store')->whereNumber('store');
        Route::patch('openings/{opening}', 'update')->whereNumber('opening');
        Route::get('openings/{opening}/history', 'history')->whereNumber('opening');
    });

Route::prefix('api/portal/retail/tasks')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalRetailKvController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{task}', 'show')->whereNumber('task')->name('portal.retail.tasks.show');
        Route::patch('{task}/people', 'people')->whereNumber('task');
        Route::post('{task}/files', 'upload')->whereNumber('task');
        Route::get('{task}/files/{file}', 'file')->whereNumber(['task', 'file']);
        Route::post('{task}/status', 'status')->whereNumber('task');
        Route::patch('{task}/deadline', 'deadline')->whereNumber('task');
    });

Route::prefix('api/portal/retail')->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(PortalRetailKvController::class)->group(function () {
        Route::get('performance', 'performance');
        Route::get('designers', 'designers');
        Route::put('performance-access/{account}', 'reportAccess')->whereNumber('account');
        Route::get('stores/{store}/tasks', 'storeTasks')->whereNumber('store');
    });

// Fixture routes retain their separate testing-only gate.
Route::post('api/auth/doran/login', DoranFixtureLoginController::class)
    ->middleware([RequireLocalPortalFixture::class, 'throttle:20,1']);

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureOnboardingController::class)->group(function () {
        Route::get('onboarding', 'status');
        Route::post('onboarding', 'submit');
        Route::post('onboarding/logout', 'logout');
        Route::post('creative-approvals/{candidate}/decision', 'decision')->whereNumber('candidate');
        Route::post('lifecycle/{candidate}/{action}', 'lifecycle')->whereNumber('candidate')->whereIn('action', ['resign', 'reactivate']);
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(LocalPortalSessionController::class)->group(function () {
        Route::post('login', 'login')->middleware('throttle:20,1');
        Route::get('me', 'me');
        Route::get('admin', 'admin');
        Route::get('devices', 'index');
        Route::delete('devices/{device}', 'revoke')->whereNumber('device');
        Route::post('logout', 'logout');
        Route::post('logout-all', 'logoutAll');
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixturePortalController::class)->group(function () {
        Route::get('home', 'home');
        Route::get('home/modules/{module}', 'module');
        Route::get('account', 'account');
        Route::patch('account', 'updateAccount');
        Route::get('account/photo', 'photo');
        Route::post('account/photo', 'replacePhoto');
        Route::delete('account/photo', 'removePhoto');
    });

Route::prefix('api/communication')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureCommunicationController::class)->group(function () {
        Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation');
        Route::post('conversations/{conversation}/messages', 'send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->whereNumber(['conversation', 'message']);
        Route::get('inbox', 'inbox');
    });

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureSupportController::class)->group(function () {
        Route::get('guides', 'guides');
        Route::get('tickets', 'index');
        Route::post('tickets', 'store');
        Route::get('queue', 'queue');
        Route::get('tickets/{ticket}', 'show')->whereNumber('ticket');
        Route::post('tickets/{ticket}/claim', 'claim')->whereNumber('ticket');
        Route::patch('tickets/{ticket}/status', 'status')->whereNumber('ticket');
    });

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureLoginSupportController::class)->group(function () {
        Route::post('login-tickets', 'store')->middleware('throttle:10,1');
        Route::get('login-queue', 'queue');
        Route::get('login-queue/{reference}', 'show')->whereUuid('reference');
    });

Route::prefix('api/support/operations')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureOperationsController::class)->group(function () {
        Route::get('/', 'overview');
        Route::get('audit', 'audit');
    });

Route::prefix('api/odcs/design')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureDesignController::class)->group(function () {
        Route::post('requests', 'store');
        Route::post('requests/{design}/acc', 'accept')->whereNumber('design');
        Route::get('requests/{design}', 'execute')->whereNumber('design');
        Route::post('requests/{design}/{action}', 'execute')->whereNumber('design')
            ->whereIn('action', ['start', 'versions', 'review-internal', 'review-orderer', 'propose-replacement', 'decide-replacement', 'handoff-mode', 'handoff', 'rating', 'reassign']);
    });

Route::prefix('api/odcs/video/requests')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureVideoController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{video}', 'show')->whereNumber('video');
        Route::post('{video}/{action}', 'execute')->whereNumber('video')
            ->whereIn('action', ['brief', 'brief-acc', 'assign', 'plan', 'authorize', 'shoot', 'output', 'review', 'revise', 'handoff', 'publish', 'monitor']);
    });

Route::prefix('api/odcs/photo/requests')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixturePhotoController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{photo}', 'show')->whereNumber('photo');
        Route::post('{photo}/{action}', 'execute')->whereNumber('photo')->whereIn('action', ['assign', 'moodboard', 'review', 'offer', 'receive']);
    });

Route::prefix('api/odcs/production/agendas')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixturePhotoController::class)->group(function () {
        Route::post('/', 'schedule');
        Route::get('{agenda}', 'agenda')->whereNumber('agenda');
        Route::post('{agenda}/finish', 'finishAgenda')->whereNumber('agenda');
    });

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureAssessmentController::class)->group(function () {
        Route::put('assessments/{member}/{period}', 'save')->whereNumber('member');
        Route::post('assessments/{member}/{period}/publish', 'publish')->whereNumber('member');
        Route::post('assessments/{member}/{period}/correct', 'correct')->whereNumber('member');
        Route::get('reports/{member}/{period}', 'summary')->whereNumber('member');
        Route::get('reports/{member}/{period}/detail', 'detail')->whereNumber('member');
        Route::get('reports/{member}/{period}/pdf', 'pdf')->whereNumber('member');
    });

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(FixtureCreativeSpaceController::class)->group(function () {
        Route::get('directory', 'index');
        Route::get('showcase/{member}', 'showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->whereNumber('member')->name('fixture.creative-space.photo');
        Route::get('membership-history/{member}', 'history')->whereNumber('member');
    });

require __DIR__.'/fixtures/retail.php';
require __DIR__.'/fixtures/forms.php';
