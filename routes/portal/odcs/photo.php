<?php

use App\Http\Controllers\Portal\ODCS\Photo\PhotoMoodboardController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/requests/{production}/moodboards')->where(['production' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(PhotoMoodboardController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::put('assignment', 'assign');
        Route::post('{version}/decision', 'decide')->whereNumber('version');
    });
