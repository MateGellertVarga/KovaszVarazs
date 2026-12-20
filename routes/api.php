<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderItemController;
use App\Http\Controllers\OrderScheduleController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CostController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\OrderSeedController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\RegistrationRequestController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\UserController;
use App\Mail\OrderReminderEmail;
use App\Mail\RegistrationAcceptedEmail;
use App\Models\OrderSchedule;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/* Public endpoints */

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('send-password-reset-email', [UserController::class, 'sendPasswordResetEmail']);
    Route::post('reset-password', [UserController::class, 'resetPassword']);
});

Route::get('products', [ProductController::class, 'index']);
Route::get('products/{product}', [ProductController::class, 'show']);


/* Authenticated user endpoints */

Route::middleware('auth:sanctum')->prefix('auth')->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [UserController::class, 'show']);
    Route::put('me', [UserController::class, 'update']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('announcements/active', [AnnouncementController::class, 'active']);
    Route::get('orderSchedules', [OrderScheduleController::class, 'index']);
    Route::get('orderSchedules/{orderSchedule}', [OrderScheduleController::class, 'show']);
    Route::post('orders', [OrderController::class, 'store']);
    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{orderSchedule}', [OrderController::class, 'getOrdersByOrderSchedule']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
    Route::put('orders/{order}', [OrderController::class, 'update']);
    Route::delete('orders/{order}', [OrderController::class, 'destroy']);
});

/* Admin-only endpoints */
Route::middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::post('products', [ProductController::class, 'store']);
    Route::put('products/{product}', [ProductController::class, 'update']);
    Route::delete('products/{product}', [ProductController::class, 'destroy']);

    Route::post('orderSchedules', [OrderScheduleController::class, 'store']);
    Route::put('orderSchedules/{orderSchedule}', [OrderScheduleController::class, 'update']);
    Route::delete('orderSchedules/{orderSchedule}', [OrderScheduleController::class, 'destroy']);

    Route::get('recipes', [RecipeController::class, 'index']);
    Route::post('recipes', [RecipeController::class, 'store']);
    Route::put('recipes/{recipe}', [RecipeController::class, 'update']);
    Route::delete('recipes/{recipe}', [RecipeController::class, 'destroy']);
    Route::get('recipes/calculate-schedule/{id}', [RecipeController::class, 'calculateForSchedule']);

    Route::get('seeds', [OrderSeedController::class, 'index']);
    Route::post('seeds', [OrderSeedController::class, 'store']);
    Route::put('seeds/{seed}', [OrderSeedController::class, 'update']);
    Route::delete('seeds/{seed}', [OrderSeedController::class, 'destroy']);

    Route::get('costs', [CostController::class, 'index']);
    Route::post('costs', [CostController::class, 'store']);
    Route::get('costs/{cost}', [CostController::class, 'show']);
    Route::put('costs/{cost}', [CostController::class, 'update']);
    Route::delete('costs/{cost}', [CostController::class, 'destroy']);

    Route::get('statistics/monthly', [StatisticsController::class, 'monthly']);
    Route::get('statistics/yearly', [StatisticsController::class, 'yearly']);
    Route::get('statistics/monthlyTop', [StatisticsController::class, 'monthlyTop']);
    Route::get('statistics/yearlyTop', [StatisticsController::class, 'yearlyTop']);

    Route::get('customers', [CustomerController::class, 'index']);
    Route::get('customers/duplicates', [CustomerController::class, 'duplicates']);
    Route::post('customers/distinct', [CustomerController::class, 'markDistinct']);
    Route::put('customers/{customer}', [CustomerController::class, 'update']);
    Route::post('customers/{customer}/merge', [CustomerController::class, 'merge']);
    Route::post('customers/{customer}/aliases/{alias}/detach', [CustomerController::class, 'detachAlias']);

    Route::get('announcements', [AnnouncementController::class, 'index']);
    Route::post('announcements', [AnnouncementController::class, 'store']);
    Route::put('announcements/{announcement}', [AnnouncementController::class, 'update']);
    Route::delete('announcements/{announcement}', [AnnouncementController::class, 'destroy']);

    Route::get('/registration-requests', [RegistrationRequestController::class, 'index']);
    Route::post('/registration-requests/{id}/approve', [RegistrationRequestController::class, 'approve']);
    Route::post('/registration-requests/{id}/reject', [RegistrationRequestController::class, 'reject']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate']);
    Route::patch('/users/{id}/reminder', [UserController::class, 'toggleReminder']);
    Route::delete('/users/{id}', [AuthController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'admin'])->prefix('auth')->group(function () {
    Route::post('/fcm-token', [AuthController::class, 'updateFcmToken']);
});

Route::get('/test-email-trigger', function () {
    $schedule = OrderSchedule::first();
    if (!$schedule) {
        return "Nincs egyetlen sütési időpont sem az adatbázisban a teszthez!";
    }
    $user = User::where('is_active', true)
        ->where('role', '!=', 'admin')
        ->first();
    if (!$user) {
        return "Nincs aktív user a rendszerben!";
    }
    Mail::to($user->email)->send(new OrderReminderEmail($user, $schedule));
    return "Teszt e-mail elküldve ide: {$user->email} a következő sütési naphoz: {$schedule->available_date}";
});

// local testing route for email preview
// Route::get('/mail-preview', function () {
//     $schedule = new OrderSchedule(['available_date' => '2026-06-10']);
//     $user = new User(['name' => 'Teszt Elek']);
//     return (new OrderReminderEmail($user, $schedule))->render();
// });

// Route::get('/mail-preview', function () {
//     $user = new User(['name' => 'Teszt Elek']);
//     return (new RegistrationAcceptedEmail($user))->render();
// });
