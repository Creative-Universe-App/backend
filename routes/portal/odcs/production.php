<?php

use App\Http\Controllers\Portal\ODCS\Production\ProductionAgendaController;
use App\Http\Controllers\Portal\ODCS\Production\ProductionOutputController;
use App\Http\Controllers\Portal\ODCS\Production\ProductionRequestController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/agendas')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionAgendaController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('{agenda}', 'show')->whereNumber('agenda');
        Route::patch('{agenda}', 'update')->whereNumber('agenda');
        Route::post('{agenda}/cancel', 'cancel')->whereNumber('agenda');
    });

require __DIR__.'/video.php';

Route::prefix('api/portal/odcs/production/requests/{production}/outputs')->where(['production' => '[0-9]+', 'output' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionOutputController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('{output}/review', 'review');
        Route::post('{output}/revise', 'revise');
        Route::post('{output}/accept', 'accept');
        Route::post('{output}/publication', 'publication');
    });

require __DIR__.'/photo.php';

Route::prefix('api/portal/odcs/production/requests')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionRequestController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{production}', 'show')->whereNumber('production');
        Route::get('{production}/briefs', 'history')->whereNumber('production');
        Route::put('{production}/brief', 'updateBrief')->whereNumber('production');
        Route::post('{production}/submit', 'submit')->whereNumber('production');
        Route::post('{production}/brief-acc', 'approveVideoBrief')->whereNumber('production');
    });
