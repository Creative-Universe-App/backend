<?php

use App\Http\Controllers\Portal\Operations\OperationsController;
use App\Http\Middleware\RequireDevelopmentAdmin;
use Illuminate\Support\Facades\Route;

Route::get('api/portal/dashboard/admin', [OperationsController::class, 'adminDashboard'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership', [OperationsController::class, 'leadership'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership/design', [OperationsController::class, 'leadershipDesign'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::get('api/portal/operations/activity', [OperationsController::class, 'activity'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');

Route::match(['get', 'post'], 'api/portal/operations/database-health', [OperationsController::class, 'health'])
    ->middleware(RequireDevelopmentAdmin::class.':app.development_portal');
