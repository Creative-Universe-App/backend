<?php

use App\Http\Controllers\Fixtures\ODCS\Design\DesignController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/design')->middleware(RequireLocalPortalFixture::class)
    ->controller(DesignController::class)->group(function () {
        Route::post('requests', 'store');
        Route::post('requests/{design}/acc', 'accept')->whereNumber('design');
        Route::get('requests/{design}', 'execute')->whereNumber('design');
        Route::post('requests/{design}/{action}', 'execute')->whereNumber('design')
            ->whereIn('action', ['start', 'versions', 'review-internal', 'review-orderer', 'propose-replacement', 'decide-replacement', 'handoff-mode', 'handoff', 'rating', 'reassign']);
    });
