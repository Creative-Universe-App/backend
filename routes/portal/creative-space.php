<?php

use App\Http\Controllers\Portal\CreativeSpace\CreativeAssessmentController;
use App\Http\Controllers\Portal\CreativeSpace\CreativeReportController;
use App\Http\Controllers\Portal\CreativeSpace\MemberProfileController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/creative-space/reports/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(CreativeReportController::class)->group(function () {
        Route::get('/', 'detail');
        Route::get('summary', 'summary');
        Route::get('pdf', 'pdf');
    });

Route::prefix('api/portal/creative-space/assessments/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(CreativeAssessmentController::class)->group(function () {
        Route::put('/', 'save');
        Route::post('publish', 'publish');
        Route::post('correct', 'correct');
    });

Route::prefix('api/portal/creative-space')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(MemberProfileController::class)->group(function () {
        Route::get('directory', 'index');
        Route::get('showcase/{member}', 'showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->whereNumber('member');
        Route::patch('showcase/{member}/name', 'rename')->whereNumber('member');
        Route::put('showcase/{member}/work-profile', 'updateWorkProfile')->whereNumber('member');
        Route::get('membership-history/{member}', 'history')->whereNumber('member');
    });
