<?php

use App\Http\Controllers\Fixtures\Communication\CommunicationController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/communication')->middleware(RequireLocalPortalFixture::class)
    ->controller(CommunicationController::class)->group(function () {
        Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation');
        Route::post('conversations/{conversation}/messages', 'send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->whereNumber(['conversation', 'message']);
        Route::get('inbox', 'inbox');
    });
