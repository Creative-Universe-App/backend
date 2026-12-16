<?php

use App\Http\Controllers\Fixtures\CreativeSpace\AssessmentController;
use App\Http\Controllers\Fixtures\CreativeSpace\CreativeSpaceController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(AssessmentController::class)->group(function () {
        Route::put('assessments/{member}/{period}', 'save')->whereNumber('member');
        Route::post('assessments/{member}/{period}/publish', 'publish')->whereNumber('member');
        Route::post('assessments/{member}/{period}/correct', 'correct')->whereNumber('member');
        Route::get('reports/{member}/{period}', 'summary')->whereNumber('member');
        Route::get('reports/{member}/{period}/detail', 'detail')->whereNumber('member');
        Route::get('reports/{member}/{period}/pdf', 'pdf')->whereNumber('member');
    });

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(CreativeSpaceController::class)->group(function () {
        Route::get('directory', 'index');
        Route::get('showcase/{member}', 'showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->whereNumber('member')->name('fixture.creative-space.photo');
        Route::get('membership-history/{member}', 'history')->whereNumber('member');
    });
