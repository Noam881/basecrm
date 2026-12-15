<?php

use Awove\Signatures\StaffController;
use Awove\Signatures\StaffHeaders;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified', 'crm.module:signatures', StaffHeaders::class])->prefix('signatures')->name('signatures.')->group(function () {
    Route::get('/', [StaffController::class, 'index'])->name('index');
    Route::get('/templates', [StaffController::class, 'templates'])->name('templates.index');
    Route::post('/templates', [StaffController::class, 'createTemplate'])->name('templates.store');
    Route::get('/templates/{template}', [StaffController::class, 'template'])->whereNumber('template')->name('templates.show');
    Route::post('/templates/{template}/versions', [StaffController::class, 'newVersion'])->whereNumber('template')->name('versions.store');
    Route::post('/templates/{template}/duplicate', [StaffController::class, 'duplicate'])->whereNumber('template')->name('templates.duplicate');
    Route::post('/templates/{template}/archive', [StaffController::class, 'archive'])->whereNumber('template')->name('templates.archive');
    Route::get('/templates/{template}/versions/{version}/pages/{page}', [StaffController::class, 'templatePage'])->whereNumber(['template', 'version', 'page'])->name('templates.pages');
    Route::get('/prepare', [StaffController::class, 'prepare'])->name('prepare');
    Route::get('/identities', [StaffController::class, 'identities'])->name('identities');
    Route::get('/identities/{type}/{identity}', [StaffController::class, 'identityPanel'])->whereIn('type', ['contacts', 'companies'])->whereNumber('identity')->name('identities.panel');
    Route::get('/leads/{lead}', [StaffController::class, 'leadPanel'])->whereNumber('lead')->name('leads.panel');
    Route::post('/requests', [StaffController::class, 'store'])->name('requests.store');
    Route::get('/requests/{id}', [StaffController::class, 'show'])->whereUuid('id')->name('requests.show');
    Route::post('/requests/{id}/{action}', [StaffController::class, 'action'])->whereUuid('id')->whereIn('action', ['send', 'remind', 'cancel', 'reissue', 'retry', 'copy'])->name('requests.action');
    Route::post('/requests/{id}/legal-hold', [StaffController::class, 'hold'])->whereUuid('id')->name('requests.hold');
    Route::get('/requests/{id}/pages/{page}', [StaffController::class, 'requestPage'])->whereUuid('id')->whereNumber('page')->name('requests.pages');
    Route::get('/requests/{id}/artifacts/{artifact}', [StaffController::class, 'artifact'])->whereUuid(['id', 'artifact'])->name('requests.artifacts');
    Route::get('/requests/{id}/export', [StaffController::class, 'export'])->whereUuid('id')->name('requests.export');
});
