<?php

use App\Http\Controllers\Fixtures\Retail\RetailController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/retail')->middleware(RequireLocalPortalFixture::class)
    ->controller(RetailController::class)->group(function () {
        Route::get('timeline', 'timeline');
        Route::get('performance', 'performance');
        Route::put('access/{scope}/{user}', 'access')->whereIn('scope', ['branding', 'report'])->whereNumber('user');
        Route::post('stores', 'createStore');
        Route::get('stores/{store}', 'showStore')->whereNumber('store');
        Route::patch('stores/{store}', 'updateStore')->whereNumber('store');
        Route::post('stores/{store}/openings', 'createOpening')->whereNumber('store');
        Route::patch('openings/{opening}', 'updateOpening')->whereNumber('opening');
        Route::post('tasks', 'createTask');
        Route::get('tasks', 'tasks');
        Route::post('tasks/{task}/status', 'status')->whereNumber('task');
        Route::patch('tasks/{task}/deadline', 'deadline')->whereNumber('task');
        Route::get('tasks/{task}', 'showTask')->whereNumber('task');
        Route::patch('tasks/{task}/people', 'people')->whereNumber('task');
        Route::post('tasks/{task}/files', 'upload')->whereNumber('task');
        Route::get('tasks/{task}/files/{file}', 'file')->whereNumber(['task', 'file']);
    });
