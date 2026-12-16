<?php

use App\Http\Controllers\Fixtures\ODCS\Photo\PhotoController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/photo/requests')->middleware(RequireLocalPortalFixture::class)
    ->controller(PhotoController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{photo}', 'show')->whereNumber('photo');
        Route::post('{photo}/{action}', 'execute')->whereNumber('photo')->whereIn('action', ['assign', 'moodboard', 'review', 'offer', 'receive']);
    });
