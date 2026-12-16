<?php

use App\Http\Controllers\Portal\Forms\FormDraftController;
use App\Http\Controllers\Portal\Forms\FormResponseController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/forms/drafts')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormDraftController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{form}', 'show')->whereNumber('form');
        Route::put('{form}', 'update')->whereNumber('form');
        Route::post('{form}/preview', 'preview')->whereNumber('form');
        Route::post('{form}/publish', 'publish')->whereNumber('form');
        Route::post('{form}/close', 'close')->whereNumber('form');
    });

Route::prefix('api/portal/forms/{form}/responses')->where(['form' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormResponseController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('export', 'export');
        Route::put('access/{account}', 'setAccess')->whereNumber('account');
        Route::post('/', 'store');
        Route::put('{response}', 'update')->whereNumber('response');
        Route::delete('{response}', 'delete')->whereNumber('response');
    });

Route::prefix('api/portal/forms/{form}/public')->where(['form' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormResponseController::class)->group(function () {
        Route::get('/', 'publicForm');
        Route::post('/', 'publicSubmit')->middleware('throttle:15,1,public-form');
    });
