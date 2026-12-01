<?php

use Awove\Vault\DataController;
use Awove\Vault\Http\BoardController;
use Awove\Vault\Http\MondayActivityController;
use Awove\Vault\Http\MondayImportController;
use Awove\Vault\Http\MondayWorkdocController;
use Awove\Vault\Http\NoStore;
use Awove\Vault\Http\SourceEventReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', NoStore::class, 'auth', 'verified', 'crm.module:vault'])->prefix('vault/api')->name('vault.')->group(function () {
    Route::get('imports/monday/boards', [BoardController::class, 'status'])->name('imports.monday.boards.status');
    Route::post('imports/monday/boards/threads/next', [BoardController::class, 'thread'])->name('imports.monday.boards.thread');
    Route::post('imports/monday/boards/assets/next', [BoardController::class, 'asset'])->name('imports.monday.boards.asset');
    Route::post('imports/monday/boards/assets/{transfer}/reconcile', [BoardController::class, 'reconcile'])->whereUuid('transfer')->name('imports.monday.boards.reconcile');
    Route::get('board-history', [BoardController::class, 'listing'])->name('board-history.index');
    Route::post('board-history/{mapping}/entry', [BoardController::class, 'entry'])->whereNumber('mapping')->name('board-history.entry');
    Route::post('board-history/{mapping}/export', [BoardController::class, 'export'])->whereNumber('mapping')->name('board-history.export');
    Route::post('board-history/{mapping}/assets/{transfer}/download', [BoardController::class, 'download'])->whereNumber('mapping')->whereUuid('transfer')->name('board-history.download');
    Route::get('source-history', [SourceEventReviewController::class, 'index'])->name('source-history.index');
    Route::post('source-history/{mapping}/entry', [SourceEventReviewController::class, 'entry'])->whereNumber('mapping')->name('source-history.entry');
    Route::post('source-history/{mapping}/export', [SourceEventReviewController::class, 'export'])->whereNumber('mapping')->name('source-history.export');
    Route::get('imports/monday/activity', [MondayActivityController::class, 'status'])->name('imports.monday.activity.status');
    Route::post('imports/monday/activity/next', [MondayActivityController::class, 'next'])->name('imports.monday.activity.next');
    Route::get('options', [DataController::class, 'options'])->name('options');
    Route::get('items', [DataController::class, 'listing'])->name('items.index');
    Route::get('items/{id}', [DataController::class, 'show'])->whereUuid('id')->name('items.show');
    Route::post('items', [DataController::class, 'store'])->name('items.store');
    Route::patch('items/{id}', [DataController::class, 'update'])->whereUuid('id')->name('items.update');
    Route::delete('items/{id}', [DataController::class, 'remove'])->whereUuid('id')->name('items.delete');
    Route::post('items/{id}/content', [DataController::class, 'content'])->whereUuid('id')->name('items.content');
    Route::post('items/{id}/files', [DataController::class, 'upload'])->whereUuid('id')->name('files.upload');
    Route::post('files/{id}/download', [DataController::class, 'download'])->whereUuid('id')->name('files.download');
    Route::delete('files/{id}', [DataController::class, 'removeFile'])->whereUuid('id')->name('files.delete');
    Route::get('imports/monday', [MondayImportController::class, 'status'])->name('imports.monday.status');
    Route::post('imports/monday/next', [MondayImportController::class, 'next'])->name('imports.monday.next');
    Route::post('imports/monday/next-file', [MondayImportController::class, 'nextFile'])->name('imports.monday.next-file');
    Route::post('imports/monday/files/{id}/reconcile', [MondayImportController::class, 'reconcile'])->whereUuid('id')->name('imports.monday.files.reconcile');
    Route::post('imports/monday/items/{id}/source', [MondayImportController::class, 'export'])->whereUuid('id')->name('imports.monday.export');
    Route::get('imports/monday/workdocs', [MondayWorkdocController::class, 'status'])->name('imports.monday.workdocs.status');
    Route::post('imports/monday/workdocs/next', [MondayWorkdocController::class, 'next'])->name('imports.monday.workdocs.next');
    Route::post('imports/monday/workdocs/{id}/source', [MondayWorkdocController::class, 'export'])->whereUuid('id')->name('imports.monday.workdocs.export');
});
