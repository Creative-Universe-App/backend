<?php

use App\Http\Controllers\Portal\ODCS\Video\VideoPreproductionController;
use App\Http\Middleware\RequireDevelopmentAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/requests/{production}')->where(['production' => '[0-9]+'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal')
    ->controller(VideoPreproductionController::class)->group(function () {
        Route::get('preproduction', 'show');
        Route::put('preproduction', 'save');
        Route::put('preproduction/priority', 'priority');
        Route::put('assignments/{stage}', 'assign');
    });
