<?php

use App\Http\Middleware\HandleInertiaRequests;
use Awove\Core\Http\ActiveUser;
use Awove\Signatures\Http\GuestController;
use Awove\Signatures\Http\SigningHeaders;
use Awove\Signatures\Http\WebhookController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'crm.module:signatures', SigningHeaders::class, 'throttle:60,1,signatures-page:'])
    ->withoutMiddleware([ActiveUser::class, HandleInertiaRequests::class])
    ->prefix('sign')->name('signatures.guest.')->group(function () {
        Route::get('/invitation/{id}', [GuestController::class, 'invitation'])->whereUuid('id')->name('invitation');
        Route::post('/invitation/{id}', [GuestController::class, 'exchange'])->whereUuid('id')->middleware('throttle:10,1,signatures-exchange:')->name('exchange');
        Route::get('/', [GuestController::class, 'show'])->name('show');
        Route::post('/challenge', [GuestController::class, 'challenge'])->middleware('throttle:5,1,signatures-challenge:')->name('challenge');
        Route::post('/verify', [GuestController::class, 'verify'])->middleware('throttle:10,1,signatures-verify:')->name('verify');
        Route::post('/accept', [GuestController::class, 'accept'])->middleware('throttle:10,1,signatures-accept:')->name('accept');
        Route::post('/decline', [GuestController::class, 'decline'])->name('decline');
        Route::get('/document', [GuestController::class, 'document'])->name('document');
        Route::get('/pages/{page}', [GuestController::class, 'preview'])->whereNumber('page')->name('preview');
    });

// Stateless signed provider callback; no browser cookies or CSRF exemption on any recipient action.
Route::post('/signatures/webhooks/resend', WebhookController::class)->middleware([SigningHeaders::class, 'throttle:120,1,signatures-webhook:'])->name('signatures.webhooks.resend');
