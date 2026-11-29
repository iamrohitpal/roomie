<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\GroupController;
use App\Http\Controllers\Api\V1\RoommateController;
use App\Http\Controllers\Api\V1\SettlementController;
use App\Http\Controllers\FcmController;
use App\Http\Middleware\EnsureApiGroupSelected;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public Auth Routes
    Route::post('/auth/send-otp', [AuthController::class, 'sendOtp']);
    Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp']);

    // Authenticated Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // FCM Token Management
        Route::post('/fcm-token', [FcmController::class, 'updateToken']);
        Route::post('/fcm-token/delete', [FcmController::class, 'deleteToken']);

        // Group Management (no active group required)
        Route::get('/groups', [GroupController::class, 'index']);
        Route::post('/groups', [GroupController::class, 'store']);
        Route::post('/groups/join', [GroupController::class, 'join']);
        Route::post('/groups/{id}/clear-data', [GroupController::class, 'clearData']);
        Route::get('/groups/{id}/export-csv', [GroupController::class, 'exportCsv']);

        // Group-Scoped Routes (require X-Group-Id header or single group)
        Route::middleware([EnsureApiGroupSelected::class])->group(function () {
            Route::get('/dashboard', [DashboardController::class, 'index']);

            Route::get('/expenses', [ExpenseController::class, 'index']);
            Route::post('/expenses', [ExpenseController::class, 'store']);
            Route::get('/expenses/{id}', [ExpenseController::class, 'show']);
            Route::put('/expenses/{id}', [ExpenseController::class, 'update']);
            Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy']);

            Route::get('/roommates', [RoommateController::class, 'index']);
            Route::post('/roommates', [RoommateController::class, 'store']);
            Route::post('/roommates/add-user/{user}', [RoommateController::class, 'addFromUser']);
            Route::delete('/roommates/{roommate}', [RoommateController::class, 'destroy']);

            Route::get('/settlements', [SettlementController::class, 'index']);
            Route::post('/settlements', [SettlementController::class, 'store']);
        });
    });
});
