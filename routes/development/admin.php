<?php

use App\Http\Controllers\Development\Admin\AdminController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/dev/admin')->name('dev.admin.')->middleware(RequireLocalDevelopmentProfile::class)
    ->controller(AdminController::class)->group(function () {
        Route::get('csrf', 'csrf');
        Route::post('login', 'login')->middleware('throttle:5,1');
        Route::get('home', 'home')->name('home');
        Route::get('profile', 'profile');
        Route::patch('profile', 'updateProfile');
        Route::post('password', 'changePassword')
            ->middleware([RequireLocalDevelopmentProfile::class.':app.development_password_change', 'throttle:5,1']);
        Route::get('history', 'history');
        Route::get('devices', 'deviceIndex');
        Route::delete('devices/{device}', 'deviceRevoke')->whereNumber('device');
        Route::post('logout', 'logout')->name('logout');
        Route::post('logout-all', 'logoutAll')->name('logout-all');
    });
