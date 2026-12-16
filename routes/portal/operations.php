<?php

use App\Http\Controllers\Portal\Operations\OperationsController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::get('api/portal/dashboard/admin', [OperationsController::class, 'adminDashboard'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership', [OperationsController::class, 'leadership'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership/design', [OperationsController::class, 'leadershipDesign'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/operations/activity', [OperationsController::class, 'activity'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::match(['get', 'post'], 'api/portal/operations/database-health', [OperationsController::class, 'health'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');
