<?php

use App\Http\Controllers\Fixtures\ODCS\Video\VideoController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/video/requests')->middleware(RequireLocalPortalFixture::class)
    ->controller(VideoController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{video}', 'show')->whereNumber('video');
        Route::post('{video}/{action}', 'execute')->whereNumber('video')
            ->whereIn('action', ['brief', 'brief-acc', 'assign', 'plan', 'authorize', 'shoot', 'output', 'review', 'revise', 'handoff', 'publish', 'monitor']);
    });
