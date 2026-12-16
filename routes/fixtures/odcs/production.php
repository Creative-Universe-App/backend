<?php

use App\Http\Controllers\Fixtures\ODCS\Photo\PhotoController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/production/agendas')->middleware(RequireLocalPortalFixture::class)
    ->controller(PhotoController::class)->group(function () {
        Route::post('/', 'schedule');
        Route::get('{agenda}', 'agenda')->whereNumber('agenda');
        Route::post('{agenda}/finish', 'finishAgenda')->whereNumber('agenda');
    });
