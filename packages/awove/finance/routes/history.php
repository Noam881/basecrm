<?php

use Awove\Finance\EnsureFinanceAccess;
use Awove\Finance\History\Controller;
use Awove\Finance\History\SourceEventsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified', EnsureFinanceAccess::class.':history'])->prefix('finance/history')->group(function () {
    Route::get('/source-events/{record}/export', [SourceEventsController::class, 'export'])->whereNumber('record');
    Route::get('/', [Controller::class, 'index']);
    Route::get('/identities/{type}/{identity}', [Controller::class, 'identity'])->whereIn('type', ['contacts', 'companies'])->whereNumber('identity');
    Route::get('/{id}', [Controller::class, 'show'])->whereNumber('id');
    Route::get('/{id}/entries', [Controller::class, 'entries'])->whereNumber('id');
    Route::get('/{id}/entries/{entry}', [Controller::class, 'entry'])->whereNumber(['id', 'entry']);
    Route::get('/{id}/files', [Awove\Finance\History\Files\Controller::class, 'index'])->whereNumber('id');
    Route::get('/{id}/files/{attachment}/download', [Awove\Finance\History\Files\Controller::class, 'download'])->whereNumber('id')->whereUuid('attachment');
});
