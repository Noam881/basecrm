<?php

namespace Awove\Vault\Http;

use Awove\Vault\AuditLog;
use Illuminate\Http\Request;

/** Closed endpoint/status evidence only; never send request values to a reporter. */
final class FailureDiagnostics
{
    private const RECORDED = '_vault_http_failure_recorded';

    private const STATUSES = [401, 403, 404, 419, 423, 500, 503];

    private const ROUTES = [
        'vault.imports.monday.status' => 'MONDAY_STATUS',
        'vault.imports.monday.next' => 'MONDAY_NEXT',
        'vault.imports.monday.next-file' => 'MONDAY_NEXT_FILE',
        'vault.imports.monday.files.reconcile' => 'MONDAY_FILE_RECONCILE',
        'vault.imports.monday.export' => 'MONDAY_SOURCE',
        'vault.imports.monday.workdocs.status' => 'WORKDOC_STATUS',
        'vault.imports.monday.workdocs.next' => 'WORKDOC_NEXT',
        'vault.imports.monday.workdocs.export' => 'WORKDOC_SOURCE',
        'vault.imports.monday.activity.status' => 'ACTIVITY_STATUS',
        'vault.imports.monday.activity.next' => 'ACTIVITY_NEXT',
        'vault.imports.monday.boards.status' => 'BOARD_STATUS',
        'vault.imports.monday.boards.thread' => 'BOARD_THREAD_NEXT',
        'vault.imports.monday.boards.asset' => 'BOARD_ASSET_NEXT',
        'vault.imports.monday.boards.reconcile' => 'BOARD_ASSET_RECONCILE',
        'vault.source-history.index' => 'HISTORY_STATUS',
        'vault.source-history.entry' => 'HISTORY_ENTRY',
        'vault.source-history.export' => 'HISTORY_EXPORT',
        'vault.board-history.index' => 'BOARD_HISTORY_STATUS',
        'vault.board-history.entry' => 'BOARD_HISTORY_ENTRY',
        'vault.board-history.export' => 'BOARD_HISTORY_EXPORT',
        'vault.board-history.download' => 'BOARD_HISTORY_DOWNLOAD',
        'vault.options' => 'OPTIONS',
        'vault.items.index' => 'ITEM_LIST',
        'vault.items.show' => 'ITEM_SHOW',
        'vault.items.store' => 'ITEM_CREATE',
        'vault.items.update' => 'ITEM_UPDATE',
        'vault.items.delete' => 'ITEM_DELETE',
        'vault.items.content' => 'ITEM_CONTENT',
        'vault.files.upload' => 'FILE_UPLOAD',
        'vault.files.download' => 'FILE_DOWNLOAD',
        'vault.files.delete' => 'FILE_DELETE',
    ];

    private const AUTH_PATHS = [
        'GET:vault/api/auth/status' => 'AUTH_STATUS',
        'POST:vault/api/auth/enroll' => 'AUTH_ENROLL',
        'POST:vault/api/auth/enroll/confirm' => 'AUTH_ENROLL_CONFIRM',
        'POST:vault/api/auth/password' => 'AUTH_PASSWORD',
        'POST:vault/api/auth/email-start' => 'AUTH_EMAIL_START',
        'POST:vault/api/auth/resend' => 'AUTH_RESEND',
        'POST:vault/api/auth/email' => 'AUTH_EMAIL',
        'POST:vault/api/auth/factor' => 'AUTH_FACTOR',
        'POST:vault/api/auth/lock' => 'AUTH_LOCK',
        'POST:vault/api/auth/approve' => 'AUTH_APPROVE',
        'POST:vault/api/auth/reset' => 'AUTH_RESET',
    ];

    public static function record(Request $request, int $status): void
    {
        if (! $request->is('vault/api/*') || ! in_array($status, self::STATUSES, true) || $request->attributes->get(self::RECORDED) === true) {
            return;
        }
        $request->attributes->set(self::RECORDED, true);
        try {
            $user = $request->user();
            if (! $user?->exists || $user->id < 1) {
                return;
            }
            $alias = self::ROUTES[$request->route()?->getName()] ?? self::AUTH_PATHS[$request->method().':'.$request->path()] ?? 'UNKNOWN';
            AuditLog::record($user, 'http.'.strtolower($alias).'.'.$status, result: $status >= 500 ? 'failed' : 'denied');
        } catch (\Throwable) {
            // Unavailable storage must not alter the original response or trigger raw logging.
        }
    }
}
