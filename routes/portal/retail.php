<?php

use App\Http\Controllers\Portal\Retail\RetailKvController;
use App\Http\Controllers\Portal\Retail\RetailOpeningController;
use App\Http\Controllers\Portal\Retail\RetailStoreController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailStoreController::class)->group(function () {
        Route::put('branding-access/{account}', 'access')->whereNumber('account');
        Route::get('vendors', 'vendors');
        Route::get('stores', 'index');
        Route::post('stores', 'store');
        Route::get('stores/{store}', 'show')->whereNumber('store');
        Route::patch('stores/{store}', 'update')->whereNumber('store');
        Route::get('stores/{store}/history', 'history')->whereNumber('store');
    });

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailOpeningController::class)->group(function () {
        Route::get('timeline', 'timeline');
        Route::get('stores/{store}/openings', 'index')->whereNumber('store');
        Route::post('stores/{store}/openings', 'store')->whereNumber('store');
        Route::patch('openings/{opening}', 'update')->whereNumber('opening');
        Route::get('openings/{opening}/history', 'history')->whereNumber('opening');
    });

Route::prefix('api/portal/retail/tasks')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailKvController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{task}', 'show')->whereNumber('task')->name('portal.retail.tasks.show');
        Route::patch('{task}/people', 'people')->whereNumber('task');
        Route::post('{task}/files', 'upload')->whereNumber('task');
        Route::get('{task}/files/{file}', 'file')->whereNumber(['task', 'file']);
        Route::post('{task}/status', 'status')->whereNumber('task');
        Route::patch('{task}/deadline', 'deadline')->whereNumber('task');
    });

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailKvController::class)->group(function () {
        Route::get('performance', 'performance');
        Route::get('designers', 'designers');
        Route::put('performance-access/{account}', 'reportAccess')->whereNumber('account');
        Route::get('stores/{store}/tasks', 'storeTasks')->whereNumber('store');
    });
