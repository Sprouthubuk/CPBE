<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConversionController;
use App\Http\Controllers\Api\FakePayController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\LoyaltyController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PostalController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\V1\DataController;
use App\Http\Controllers\Api\VaultCaseController;
use App\Http\Middleware\PlatformApiToken;
use Illuminate\Support\Facades\Route;

// The contract is docs/api.md. Everything here is under /api.

Route::middleware('throttle:api')->group(function () {
    Route::get('health', HealthController::class);
    Route::get('site', [PublicController::class, 'site']);
    Route::get('competitions', [PublicController::class, 'competitions']);
    Route::get('competitions/{slug}', [PublicController::class, 'competition']);
    Route::get('competitions/{slug}/winning-numbers', [PublicController::class, 'winningNumbers']);
    Route::get('winners/instant', [PublicController::class, 'instantWinners']);
    Route::get('winners/draws', [PublicController::class, 'drawWinners']);
    Route::get('entry-lists', [PublicController::class, 'entryLists']);
    Route::get('entry-lists/{slug}', [PublicController::class, 'entryList']);
    Route::get('pages/{slug}', [PublicController::class, 'page']);
    Route::post('contact', [PublicController::class, 'contact'])->middleware('throttle:contact');
    Route::post('basket/price', [OrderController::class, 'price']);
    Route::get('recommendations', [ConversionController::class, 'recommendations']);
    Route::get('experiments', [ConversionController::class, 'experiments']);
    Route::post('experiments/{key}/seen', [ConversionController::class, 'seen'])->where('key', '[a-z0-9_]{1,40}');
    Route::post('vault-case', [VaultCaseController::class, 'build'])->middleware('throttle:vault-case');
    Route::post('vault-case/{id}/added', [VaultCaseController::class, 'added'])->middleware('throttle:vault-case');
    Route::get('referrals/{code}', [ReferralController::class, 'invite'])->middleware('throttle:vault-case');

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:signup');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:password');
        Route::post('reset-password', [AuthController::class, 'reset'])->middleware('throttle:password');
        Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verify'])->middleware('signed')->name('verification.verify');
        Route::post('email/resend', [AuthController::class, 'resend'])->middleware(['auth:sanctum', 'throttle:6,1']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AccountController::class, 'me']);
        Route::get('me/wallet/transactions', [AccountController::class, 'transactions']);
        Route::get('me/tickets', [AccountController::class, 'tickets']);
        Route::get('me/tickets/{number}/{competition}', [AccountController::class, 'ticketPage']);
        Route::get('me/limits', [AccountController::class, 'limits']);
        Route::post('me/limits', [AccountController::class, 'setLimits']);
        Route::post('me/limits/skip', [AccountController::class, 'skipLimits']);
        Route::post('me/break', [AccountController::class, 'takeBreak']);
        Route::post('me/self-exclude', [AccountController::class, 'selfExclude']);
        Route::patch('me/profile', [AccountController::class, 'profile']);
        Route::patch('me/address', [AccountController::class, 'address']);
        Route::patch('me/preferences', [AccountController::class, 'preferences']);
        Route::post('me/password', [AuthController::class, 'password'])->middleware('throttle:login');
        Route::post('me/deposits', [AccountController::class, 'deposit'])->middleware('throttle:money');
        Route::post('me/withdrawals', [AccountController::class, 'withdraw'])->middleware('throttle:money');
        Route::post('me/id-check', [AccountController::class, 'idCheck'])->middleware('throttle:money');

        Route::post('checkout', [OrderController::class, 'checkout'])->middleware('throttle:money');
        Route::get('orders/{number}', [OrderController::class, 'show']);
        Route::post('orders/{number}/return', [OrderController::class, 'return']);
        Route::post('orders/{number}/play', [OrderController::class, 'play']);
        Route::get('orders/{number}/repeat', [ConversionController::class, 'repeat']);
        Route::get('me/referrals', [ReferralController::class, 'mine']);
        Route::get('me/membership', [MembershipController::class, 'mine']);
        Route::post('me/membership', [MembershipController::class, 'join'])->middleware('throttle:money');
        Route::post('me/membership/change', [MembershipController::class, 'change'])->middleware('throttle:money');
        Route::post('me/membership/cancel', [MembershipController::class, 'cancel']);
        Route::post('me/membership/keep', [MembershipController::class, 'keep']);
        Route::post('me/membership/pay', [MembershipController::class, 'payNow'])->middleware('throttle:money');
        Route::get('me/loyalty', [LoyaltyController::class, 'mine']);
        Route::post('me/loyalty/redeem', [LoyaltyController::class, 'redeem'])->middleware('throttle:money');
        Route::get('me/vouchers/{voucher}/draws', [ReferralController::class, 'draws']);
        Route::post('me/vouchers/{voucher}/redeem', [ReferralController::class, 'redeem'])->middleware('throttle:money');
        Route::post('me/postal-references', [PostalController::class, 'reference'])->middleware('throttle:30,1');
    });
});

Route::post('webhooks/cashflows', [OrderController::class, 'webhook'])->middleware('throttle:120,1');
Route::post('webhooks/postal', [PostalController::class, 'provider'])->middleware('throttle:60,1');
Route::post('webhooks/sms-opt-out', [ConversionController::class, 'smsOptOut'])->middleware('throttle:120,1');

// The stand-in payment page, only when the fake gateway is in use (never in production).
if (config('services.cashflows.driver') === 'fake' && ! app()->environment('production')) {
    Route::get('fake-pay/{ref}', [FakePayController::class, 'page']);
    Route::get('fake-pay/{ref}/{result}', [FakePayController::class, 'settle'])->whereIn('result', ['paid', 'failed', 'cancelled']);
}

// Amendment 2: read-only API for the Client's own tools (tokens made in Admin → API & Webhooks).
Route::prefix('v1')->middleware([PlatformApiToken::class, 'throttle:120,1'])->group(function () {
    Route::get('competitions', [DataController::class, 'competitions']);
    Route::get('orders', [DataController::class, 'orders']);
    Route::get('players', [DataController::class, 'players']);
    Route::get('postal-entries', [DataController::class, 'postalEntries']);
    Route::get('daily-totals', [DataController::class, 'dailyTotals']);
});
