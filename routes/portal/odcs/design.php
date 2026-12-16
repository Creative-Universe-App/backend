<?php

use App\Http\Controllers\Portal\ODCS\Design\DesignCancellationController;
use App\Http\Controllers\Portal\ODCS\Design\DesignDraftController;
use App\Http\Controllers\Portal\ODCS\Design\DesignHandoffController;
use App\Http\Controllers\Portal\ODCS\Design\DesignPauseController;
use App\Http\Controllers\Portal\ODCS\Design\DesignReplacementController;
use App\Http\Controllers\Portal\ODCS\Design\DesignRequestController;
use App\Http\Controllers\Portal\ODCS\Design\DesignSpecialController;
use App\Http\Controllers\Portal\ODCS\Design\DesignWorkController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/design/drafts')->name('portal.design.drafts.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignDraftController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store');
        Route::get('{draft}', 'show')->whereNumber('draft');
        Route::patch('{draft}', 'update')->whereNumber('draft');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignRequestController::class)->group(function () {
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
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignWorkController::class)->group(function () {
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

Route::prefix('api/portal/odcs/design/special')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->where(['project' => '[0-9]+', 'milestone' => '[0-9]+', 'account' => '[0-9]+', 'category' => '[a-z0-9-]+'])
    ->controller(DesignSpecialController::class)->group(function () {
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
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignHandoffController::class)->group(function () {
        Route::post('handoff', 'choose');
        Route::post('handoff/confirm', 'confirm');
        Route::post('rating', 'rate');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignReplacementController::class)->group(function () {
        Route::get('replacements', 'index');
        Route::post('requests/{design}/replacements', 'propose')->whereNumber('design');
        Route::post('requests/{design}/replacements/{proposal}/decision', 'decide')->whereNumber(['design', 'proposal']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignPauseController::class)->group(function () {
        Route::get('pause-requests', 'index');
        Route::post('requests/{design}/pause-requests', 'requestPause')->whereNumber('design');
        Route::post('requests/{design}/pause', 'pause')->whereNumber('design');
        Route::post('requests/{design}/pause-requests/{pause}/decision', 'decide')->whereNumber(['design', 'pause']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignCancellationController::class)->group(function () {
        Route::get('cancellations', 'index');
        Route::post('requests/{design}/cancellations', 'requestCancellation')->whereNumber('design');
        Route::post('requests/{design}/cancel', 'cancel')->whereNumber('design');
        Route::post('requests/{design}/cancellations/{cancellation}/decision', 'decide')->whereNumber(['design', 'cancellation']);
    });
