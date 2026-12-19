<?php

use App\Http\Controllers\Api\Admin\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CashflowsWebhookController;
use App\Http\Controllers\Api\PlayerController;
use App\Http\Controllers\Api\PublicController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Public
Route::get('/settings', [PublicController::class, 'settings']);
Route::get('/home', [PublicController::class, 'home']);
Route::get('/competitions', [PublicController::class, 'competitions']);
Route::get('/competitions/{slug}', [PublicController::class, 'competition']);
Route::post('/basket/quote', [PublicController::class, 'quote'])->middleware('throttle:verity-record');
Route::get('/results', [PublicController::class, 'results']);
Route::get('/results/{slug}/entries', [PublicController::class, 'entries'])->middleware('throttle:verify');
Route::get('/verify/{code}', [PublicController::class, 'verify'])->middleware('throttle:verify');
Route::get('/verity/{ref}', [PublicController::class, 'verification'])->middleware('throttle:verity-record');
Route::get('/live/{slug}', [PublicController::class, 'live'])->middleware('throttle:verity-record');
Route::get('/winners', [PublicController::class, 'winners']);
Route::get('/breaches', [PublicController::class, 'breaches']);
Route::get('/media/{folder}/{file}', function (string $folder, string $file) {
    $path = $folder.'/'.basename($file);
    $disk = Storage::disk('local');
    abort_unless($disk->exists($path) && preg_match('/\.(jpe?g|png|webp)$/i', $path), 404);

    return $disk->response($path, null, ['Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
})->where(['folder' => 'winner-photos|prize-images', 'file' => '[A-Za-z0-9._-]+']);
Route::post('/contact', [PublicController::class, 'contact'])->middleware('throttle:contact');
Route::post('/preview/check', [\App\Http\Controllers\Api\Admin\PreviewController::class, 'check'])->middleware('throttle:30,1');
Route::get('/content', [PublicController::class, 'content']);
Route::post('/waitlist', [\App\Http\Controllers\Api\WaitlistController::class, 'store'])->middleware('throttle:waitlist');
Route::post('/payments/cashflows/webhook', CashflowsWebhookController::class);

// Auth
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/two-factor', [\App\Http\Controllers\Api\TwoFactorController::class, 'challenge'])->middleware('throttle:10,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:password');
Route::post('/auth/reset-password', [AuthController::class, 'reset'])->middleware('throttle:password');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::get('/account/two-factor', [\App\Http\Controllers\Api\TwoFactorController::class, 'status']);

    Route::post('/account/two-factor/setup', [\App\Http\Controllers\Api\TwoFactorController::class, 'setup'])->middleware('throttle:10,1');

    Route::post('/account/two-factor/confirm', [\App\Http\Controllers\Api\TwoFactorController::class, 'confirm'])->middleware('throttle:10,1');

    Route::post('/account/two-factor/recovery-codes', [\App\Http\Controllers\Api\TwoFactorController::class, 'newRecoveryCodes'])->middleware('throttle:10,1');

    Route::delete('/account/two-factor', [\App\Http\Controllers\Api\TwoFactorController::class, 'disable'])->middleware('throttle:10,1');

    Route::get('/account', [PlayerController::class, 'overview']);
    Route::get('/account/tickets', [PlayerController::class, 'tickets']);
    Route::get('/account/wallet', [PlayerController::class, 'wallet']);
    Route::get('/account/claims', [PlayerController::class, 'claims']);
    Route::post('/account/claims/{claim}', [PlayerController::class, 'updateClaim']);
    Route::post('/account/claims/{claim}/photo', [PlayerController::class, 'uploadPhoto']);
    Route::put('/account/profile', [PlayerController::class, 'updateProfile'])->middleware('throttle:profile');
    Route::put('/account/password', [PlayerController::class, 'updatePassword'])->middleware('throttle:password');
    Route::put('/account/play-limits', [PlayerController::class, 'playLimits']);
    Route::post('/account/close', [PlayerController::class, 'closeAccount'])->middleware('throttle:5,1');

    Route::post('/checkout', [PlayerController::class, 'checkout'])->middleware('throttle:checkout');
    Route::get('/orders/{reference}', [PlayerController::class, 'showOrder']);
    Route::post('/orders/{reference}/confirm', [PlayerController::class, 'confirmPayment']);
    Route::post('/tickets/{code}/reveal', [PlayerController::class, 'reveal']);
    Route::post('/free-entry', [PlayerController::class, 'freeEntry']);

    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::post('/uploads', [AdminController::class, 'upload']);
        Route::get('/reports', [AdminController::class, 'reports']);
        Route::get('/report-types', [\App\Http\Controllers\Api\Admin\ReportController::class, 'types']);
        Route::get('/reports/{type}', [\App\Http\Controllers\Api\Admin\ReportController::class, 'show'])->where('type', '[a-z]+');
        Route::get('/reports/{type}/export/{table}', [\App\Http\Controllers\Api\Admin\ReportController::class, 'export'])->where(['type' => '[a-z]+', 'table' => '[a-z_]+']);
        Route::get('/competitions', [AdminController::class, 'competitions']);
        Route::post('/competitions', [AdminController::class, 'storeCompetition']);
        Route::get('/competitions/{competition}', [AdminController::class, 'competition']);
        Route::put('/competitions/{competition}', [AdminController::class, 'updateCompetition']);
        Route::delete('/competitions/{competition}', [AdminController::class, 'destroyCompetition']);
        Route::post('/competitions/{competition}/instant-wins', [AdminController::class, 'addInstantWins']);
        Route::post('/competitions/{competition}/postal-entry', [AdminController::class, 'postalEntry']);
        Route::get('/draws', [AdminController::class, 'draws']);
        Route::post('/competitions/{competition}/draw/prepare', [AdminController::class, 'prepareDraw']);
        Route::post('/competitions/{competition}/draw/run', [AdminController::class, 'runDraw']);
        Route::get('/competitions/{competition}/draw/status', [AdminController::class, 'drawStatus']);
        Route::post('/competitions/{competition}/draw/replay', [AdminController::class, 'setReplay']);
        Route::post('/competitions/{competition}/draw/reveal', [AdminController::class, 'revealDraw']);
        Route::post('/competitions/{competition}/draw/announce', [AdminController::class, 'announceDraw']);
        // Forfeit / redraw a main-draw winner: requested by one admin, approved by another.
        Route::post('/claims/{claim}/forfeit', [AdminController::class, 'requestForfeit']);
        Route::post('/claims/{claim}/forfeit/approve', [AdminController::class, 'approveForfeit']);
        Route::delete('/claims/{claim}/forfeit', [AdminController::class, 'cancelForfeit']);
        Route::get('/orders', [AdminController::class, 'orders']);
        Route::get('/players', [AdminController::class, 'players']);
        Route::get('/players/{user}', [AdminController::class, 'player']);
        Route::post('/players/{user}/wallet', [AdminController::class, 'adjustWallet']);
        Route::post('/players/{user}/suspend', [AdminController::class, 'suspend']);
        Route::get('/wallet', [AdminController::class, 'walletLedger']);
        Route::get('/claims', [AdminController::class, 'claims']);
        Route::put('/claims/{claim}', [AdminController::class, 'updateClaimStatus']);
        Route::post('/claims/{claim}/photo', [AdminController::class, 'reviewPhoto']);
        Route::get('/claims/{claim}/id-document', [AdminController::class, 'idDocument']);
        Route::post('/orders/{reference}/refunded', [AdminController::class, 'markRefunded']);
        Route::get('/discount-codes', [AdminController::class, 'discountCodes']);
        Route::post('/discount-codes', [AdminController::class, 'storeDiscountCode']);
        Route::put('/discount-codes/{code}', [AdminController::class, 'updateDiscountCode']);
        Route::get('/settings', [AdminController::class, 'settings']);
        Route::get('/integrations', [AdminController::class, 'integrations']);
        Route::put('/settings', [AdminController::class, 'updateSettings']);
        Route::get('/messages', [AdminController::class, 'messages']);
        Route::get('/content', [\App\Http\Controllers\Api\Admin\ContentController::class, 'index']);
        Route::post('/content/{kind}', [\App\Http\Controllers\Api\Admin\ContentController::class, 'store'])->where('kind', 'categories|faqs|banners');
        Route::put('/content/{kind}/{id}', [\App\Http\Controllers\Api\Admin\ContentController::class, 'update'])->where(['kind' => 'categories|faqs|banners', 'id' => '[0-9]+']);
        Route::delete('/content/{kind}/{id}', [\App\Http\Controllers\Api\Admin\ContentController::class, 'destroy'])->where(['kind' => 'categories|faqs|banners', 'id' => '[0-9]+']);
        Route::get('/preview-link', [\App\Http\Controllers\Api\Admin\PreviewController::class, 'show']);
        Route::post('/preview-link/rotate', [\App\Http\Controllers\Api\Admin\PreviewController::class, 'rotate']);
        Route::post('/staff/{user}/reset-two-factor', [\App\Http\Controllers\Api\Admin\StaffController::class, 'resetTwoFactor']);
        Route::delete('/claims/{claim}/id-document', [AdminController::class, 'deleteIdDocument']);
        Route::get('/staff', [\App\Http\Controllers\Api\Admin\StaffController::class, 'index']);
        Route::post('/staff', [\App\Http\Controllers\Api\Admin\StaffController::class, 'store']);
        Route::post('/staff/{user}/invite', [\App\Http\Controllers\Api\Admin\StaffController::class, 'resend']);
        Route::put('/staff/{user}', [\App\Http\Controllers\Api\Admin\StaffController::class, 'update']);
        Route::delete('/staff/{user}', [\App\Http\Controllers\Api\Admin\StaffController::class, 'destroy']);
        Route::get('/audit', [\App\Http\Controllers\Api\Admin\StaffController::class, 'audit']);
        Route::get('/waitlist', [\App\Http\Controllers\Api\Admin\WaitlistController::class, 'index']);
        Route::get('/waitlist/export', [\App\Http\Controllers\Api\Admin\WaitlistController::class, 'export']);
        Route::delete('/waitlist/{signup}', [\App\Http\Controllers\Api\Admin\WaitlistController::class, 'destroy']);
    });
});
