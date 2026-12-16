<?php

use App\Http\Controllers\Portal\Messages\MessageController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/messages')->name('portal.messages.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(MessageController::class)->group(function () {
        Route::get('contacts', 'contacts');
        Route::get('conversations', 'index')->name('index');
        Route::post('conversations', 'store');
        Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation')->name('history');
        Route::post('conversations/{conversation}/messages', 'send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/media', 'media')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}', 'showMessage')->whereNumber(['conversation', 'message'])->name('show');
        Route::get('conversations/{conversation}/messages/{message}/reference', 'openReference')->whereNumber(['conversation', 'message']);
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->whereNumber(['conversation', 'message']);
        Route::post('conversations/{conversation}/read', 'advanceReadCheckpoint')->whereNumber('conversation');
        Route::patch('conversations/{conversation}/preferences', 'preferences')->whereNumber('conversation');
    });
