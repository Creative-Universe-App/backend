<?php

use App\Http\Controllers\Fixtures\Forms\FormController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/forms')->middleware(RequireLocalPortalFixture::class)->controller(FormController::class)->group(function () {
    Route::post('/', 'store');
    Route::get('{form}/preview', 'previewDefinition')->whereNumber('form');
    Route::post('{form}/preview', 'preview')->whereNumber('form');
    Route::patch('{form}/draft', 'draft')->whereNumber('form');
    Route::post('{form}/publish', 'publish')->whereNumber('form');
    Route::post('{form}/close', 'close')->whereNumber('form');
    Route::get('{form}/fill', 'fill')->whereNumber('form');
    Route::post('{form}/responses', 'submit')->whereNumber('form');
    Route::patch('{form}/responses/{response}', 'editResponse')->whereNumber(['form', 'response']);
    Route::get('{form}/responses', 'responses')->whereNumber('form');
    Route::get('{form}/export', 'export')->whereNumber('form');
    Route::get('{form}/versions/{version}', 'historicalDefinition')->whereNumber(['form', 'version']);
});
