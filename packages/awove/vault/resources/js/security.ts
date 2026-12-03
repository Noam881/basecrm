import { computed, onBeforeUnmount, onMounted, readonly, ref } from "vue";
import { t } from "@/lib/i18n";
import { csrf, type AuthStatus } from "./types";
import { sourceImportFailure, type SourceImportFailure } from "./import-state";
const status = ref<AuthStatus | null>(null);
const remaining = ref(0);
const ready = ref(false);
const failureRoutes = {
    "/vault/api/auth/status": "AUTH_STATUS",
    "/vault/api/auth/enroll": "AUTH_ENROLL",
    "/vault/api/auth/enroll/confirm": "AUTH_ENROLL_CONFIRM",
    "/vault/api/auth/password": "AUTH_PASSWORD",
    "/vault/api/auth/email-start": "AUTH_EMAIL_START",
    "/vault/api/auth/resend": "AUTH_RESEND",
    "/vault/api/auth/email": "AUTH_EMAIL",
    "/vault/api/auth/factor": "AUTH_FACTOR",
    "/vault/api/auth/lock": "AUTH_LOCK",
    "/vault/api/auth/approve": "AUTH_APPROVE",
    "/vault/api/auth/reset": "AUTH_RESET",
    "/vault/api/imports/monday": "MONDAY_STATUS",
    "/vault/api/imports/monday/activity": "ACTIVITY_STATUS",
    "/vault/api/imports/monday/boards": "BOARD_STATUS",
    "/vault/api/imports/monday/workdocs": "WORKDOC_STATUS",
    "/vault/api/source-history": "HISTORY_STATUS",
    "/vault/api/board-history": "BOARD_HISTORY_STATUS",
    "/vault/api/items": "ITEM_LIST",
    "/vault/api/options": "OPTIONS",
} as const;
const failureShapes = [
    [/^\/vault\/api\/items\/[^/?#]+\/content$/, "ITEM_CONTENT"],
    [/^\/vault\/api\/items\/[^/?#]+\/files$/, "FILE_UPLOAD"],
    [/^\/vault\/api\/items\/[^/?#]+$/, "ITEM_SHOW"],
    [/^\/vault\/api\/files\/[^/?#]+(?:\/download)?$/, "FILE_DOWNLOAD"],
    [/^\/vault\/api\/source-history\/[^/?#]+\/entry$/, "HISTORY_ENTRY"],
    [/^\/vault\/api\/source-history\/[^/?#]+\/export$/, "HISTORY_EXPORT"],
    [/^\/vault\/api\/board-history\/[^/?#]+\/entry$/, "BOARD_HISTORY_ENTRY"],
    [/^\/vault\/api\/imports\/monday\/activity\/next$/, "ACTIVITY_NEXT"],
    [
        /^\/vault\/api\/imports\/monday\/boards\/threads\/next$/,
        "BOARD_THREAD_NEXT",
    ],
    [
        /^\/vault\/api\/imports\/monday\/boards\/assets\/next$/,
        "BOARD_ASSET_NEXT",
    ],
    [/^\/vault\/api\/imports\/monday\/workdocs\/next$/, "WORKDOC_NEXT"],
    [
        /^\/vault\/api\/imports\/monday\/workdocs\/[^/?#]+\/source$/,
        "WORKDOC_SOURCE",
    ],
    [/^\/vault\/api\/imports\/monday\/next$/, "MONDAY_NEXT"],
    [/^\/vault\/api\/imports\/monday\/next-file$/, "MONDAY_NEXT_FILE"],
    [
        /^\/vault\/api\/imports\/monday\/items\/[^/?#]+\/source$/,
        "MONDAY_SOURCE",
    ],
] as const;
export type VaultFailure = {
    service:
        | (typeof failureRoutes)[keyof typeof failureRoutes]
        | (typeof failureShapes)[number][1]
        | "UNKNOWN";
    status: number;
};
const failure = ref<VaultFailure | null>(null);
export const vaultFailure = readonly(failure);
function rememberFailure(url: string, code: number) {
    // Keep only code-owned aliases and a status. Never retain URLs, identifiers,
    // response messages, headers or authentication material in this notice.
    // Preserve the request that first caused this lock, including across polls.
    if (failure.value) return;
    const path = url.split("?", 1)[0];
    const service =
        (Object.hasOwn(failureRoutes, path)
            ? failureRoutes[path as keyof typeof failureRoutes]
            : undefined) ??
        failureShapes.find(([shape]) => shape.test(path))?.[1] ??
        "UNKNOWN";
    failure.value = {
        service,
        status: Number.isInteger(code) && code >= 100 && code <= 599 ? code : 0,
    };
}
const cleaners = new Set<() => void>();
const controllers = new Set<AbortController>();
let generation = 0;
// Poll ordering is independent of sensitive-content lifetime. A routine status
// refresh must never cancel an in-flight item read or clear an edited form.
let statusRevision = 0;
let deadline = 0;
let blockedExpiry: string | null = null;
let interval: ReturnType<typeof setInterval> | undefined;
let expiryTimer: ReturnType<typeof setTimeout> | undefined;
let channel: BroadcastChannel | null = null;
let mounts = 0;
let polling: ReturnType<typeof setInterval> | undefined;
export class VaultRequestError extends Error {
    constructor(
        message: string,
        public code: number,
        public errors: Record<string, string[]> = {},
        public importFailure?: SourceImportFailure,
        public retryAfterSeconds?: number,
    ) {
        super(message);
    }
}
function clearDom() {
    if (typeof document === "undefined") return;
    document
        .querySelectorAll<HTMLElement>("[data-vault-sensitive]")
        .forEach((node) => {
            if (
                node instanceof HTMLInputElement ||
                node instanceof HTMLTextAreaElement
            )
                node.value = "";
            else node.textContent = "";
        });
}
export function clearSensitive(lock = false) {
    generation++;
    statusRevision++;
    for (const controller of controllers) controller.abort();
    controllers.clear();
    for (const clear of cleaners) clear();
    clearDom();
    if (lock) {
        blockedExpiry = status.value?.expires_at ?? blockedExpiry;
        if (status.value) status.value = { ...status.value, unlocked: false };
        remaining.value = 0;
        deadline = 0;
        if (expiryTimer) clearTimeout(expiryTimer);
    }
}
export function securityGeneration() {
    return generation;
}
export function currentGeneration(value: number) {
    return value === generation && isUnlocked();
}
export function isUnlocked() {
    return (
        ready.value && !!status.value?.unlocked && deadline > performance.now()
    );
}
function expireWindow(expiresAt: string | null) {
    if (
        !status.value?.unlocked ||
        !expiresAt ||
        status.value.expires_at !== expiresAt
    )
        return;
    clearSensitive(true);
    channel?.postMessage({ kind: "expired", expires_at: expiresAt });
}
function tick() {
    remaining.value = Math.max(
        0,
        Math.ceil((deadline - performance.now()) / 1000),
    );
    if (status.value?.unlocked && deadline <= performance.now()) {
        expireWindow(status.value.expires_at);
    }
}
export function adoptStatus(next: AuthStatus, started = performance.now()) {
    // Explicit authentication results supersede every poll already in flight.
    statusRevision++;
    applyStatus(next, started);
    channel?.postMessage({ kind: "refresh" });
}
function applyStatus(next: AuthStatus, started: number) {
    const left = Math.max(
        0,
        Date.parse(next.expires_at ?? "") -
            Date.parse(next.server_now) -
            (performance.now() - started),
    );
    const permitted =
        next.unlocked && next.expires_at !== blockedExpiry && left > 0;
    const proposed = performance.now() + (Number.isFinite(left) ? left : 0);
    const sameWindow =
        status.value?.expires_at === next.expires_at && status.value?.unlocked;
    if (permitted && !sameWindow) failure.value = null;
    if (!permitted && status.value?.unlocked) clearSensitive(true);
    deadline = permitted
        ? sameWindow
            ? Math.min(deadline, proposed)
            : proposed
        : 0;
    status.value = { ...next, unlocked: permitted };
    ready.value = true;
    if (expiryTimer) clearTimeout(expiryTimer);
    if (permitted)
        expiryTimer = setTimeout(
            () => {
                expireWindow(next.expires_at);
            },
            Math.max(0, deadline - performance.now()),
        );
    tick();
}
export async function request<T>(
    url: string,
    method = "GET",
    body?: unknown,
    sensitive = false,
): Promise<T> {
    return performRequest<T>(url, method, body, sensitive);
}
async function performRequest<T>(
    url: string,
    method = "GET",
    body?: unknown,
    sensitive = false,
    lockOnFailure = true,
): Promise<T> {
    if (sensitive && !isUnlocked())
        throw new VaultRequestError(
            t("Unlock the Vault before continuing."),
            423,
        );
    const captured = generation;
    const capturedWindow = status.value?.expires_at;
    const authMutation = method !== "GET" && url.startsWith("/vault/api/auth/");
    // Enrollment also returns setup data without calling adoptStatus(). Keep
    // pre-mutation polls from restoring an earlier authentication step.
    if (authMutation) statusRevision++;
    const controller = new AbortController();
    if (sensitive) controllers.add(controller);
    try {
        const multipart = body instanceof FormData;
        const response = await fetch(url, {
            method,
            cache: "no-store",
            credentials: "same-origin",
            signal: controller.signal,
            headers: {
                Accept: "application/json",
                "X-XSRF-TOKEN": csrf(),
                ...(multipart || body === undefined
                    ? {}
                    : { "Content-Type": "application/json" }),
            },
            ...(body === undefined
                ? {}
                : { body: multipart ? body : JSON.stringify(body) }),
        });
        if (
            lockOnFailure &&
            [401, 403, 404, 419, 423, 503].includes(response.status)
        ) {
            const ownsFailure =
                captured === generation &&
                capturedWindow === status.value?.expires_at;
            // Preserve the existing lock policy for stale generic errors, but
            // never attribute an older window's failure to the current grant.
            clearSensitive(true);
            if (ownsFailure) rememberFailure(url, response.status);
        }
        if (!response.ok) {
            const result = await response.json().catch(() => ({}));
            // Only retain bounded, numeric cooldown metadata, never arbitrary headers.
            const retryAfter = response.headers.get("Retry-After");
            const retryAfterSeconds =
                response.status === 429 &&
                retryAfter !== null &&
                /^[1-9][0-9]{0,2}$/.test(retryAfter) &&
                String(Number(retryAfter)) === retryAfter &&
                Number(retryAfter) <= 900
                    ? Number(retryAfter)
                    : undefined;
            throw new VaultRequestError(
                result.message ??
                    t("The Vault request could not be completed."),
                response.status,
                result.errors ?? {},
                sourceImportFailure(response.status, result.import_error),
                retryAfterSeconds,
            );
        }
        const result = await response.json();
        if (sensitive && !currentGeneration(captured))
            throw new VaultRequestError(
                t("The Vault is locked. Sensitive content was cleared."),
                423,
            );
        if (authMutation) statusRevision++;
        return result as T;
    } finally {
        controllers.delete(controller);
    }
}
export async function refreshStatus() {
    const captured = ++statusRevision;
    const started = performance.now();
    try {
        // The poll owns both its result and its failure. An authentication result
        // or a newer mount/poll may supersede this request while it is in flight.
        const result = await performRequest<AuthStatus>(
            "/vault/api/auth/status",
            "GET",
            undefined,
            false,
            false,
        );
        if (captured === statusRevision) {
            // Navigation can temporarily set ready=false while retaining the
            // same live grant. Observe an early server lock without changing it.
            const serverLocked =
                status.value?.unlocked === true &&
                deadline > performance.now() &&
                result.unlocked === false;
            applyStatus(result, started);
            if (serverLocked) rememberFailure("/vault/api/auth/status", 200);
        }
        return result;
    } catch (error) {
        if (captured !== statusRevision) return;
        clearSensitive(true);
        rememberFailure(
            "/vault/api/auth/status",
            error instanceof VaultRequestError ? error.code : 0,
        );
        throw error;
    }
}
export async function lockVault() {
    failure.value = null;
    clearSensitive(true);
    channel?.postMessage({ kind: "locked" });
    const result = await request<AuthStatus>(
        "/vault/api/auth/lock",
        "POST",
        {},
    );
    adoptStatus(result);
}
export async function downloadFile(
    id: string,
    valid: () => boolean = () => true,
): Promise<void> {
    return downloadEndpoint(
        `/vault/api/files/${encodeURIComponent(id)}/download`,
        valid,
    );
}
export async function downloadWorkdoc(
    id: string,
    valid: () => boolean = () => true,
): Promise<void> {
    return downloadEndpoint(
        `/vault/api/imports/monday/workdocs/${encodeURIComponent(id)}/source`,
        valid,
    );
}
export async function downloadSource(
    id: string,
    valid: () => boolean = () => true,
): Promise<void> {
    return downloadEndpoint(
        `/vault/api/imports/monday/items/${encodeURIComponent(id)}/source`,
        valid,
    );
}
export async function downloadSourceEvent(
    id: number,
    valid: () => boolean = () => true,
): Promise<void> {
    return downloadEndpoint(
        `/vault/api/source-history/${encodeURIComponent(id)}/export`,
        valid,
    );
}
async function downloadEndpoint(
    endpoint: string,
    valid: () => boolean,
): Promise<void> {
    if (!isUnlocked())
        throw new VaultRequestError(
            t("Unlock the Vault before continuing."),
            423,
        );
    const captured = generation;
    const capturedWindow = status.value?.expires_at;
    const controller = new AbortController();
    controllers.add(controller);
    let url: string | null = null;
    try {
        const response = await fetch(endpoint, {
            method: "POST",
            cache: "no-store",
            credentials: "same-origin",
            signal: controller.signal,
            headers: {
                "X-XSRF-TOKEN": csrf(),
                Accept: "application/octet-stream",
            },
        });
        if ([401, 403, 404, 419, 423, 503].includes(response.status)) {
            const ownsFailure =
                captured === generation &&
                capturedWindow === status.value?.expires_at;
            clearSensitive(true);
            if (ownsFailure) rememberFailure(endpoint, response.status);
        }
        if (!response.ok)
            throw new VaultRequestError(
                t("The attachment could not be downloaded."),
                response.status,
            );
        const blob = await response.blob();
        if (!currentGeneration(captured) || !valid())
            throw new VaultRequestError(
                t("The Vault is locked. Sensitive content was cleared."),
                423,
            );
        const disposition = response.headers.get("content-disposition") ?? "";
        const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/i)?.[1];
        const ordinary = disposition.match(/filename="([^"]+)"/)?.[1];
        let name = "document";
        try {
            name = encoded ? decodeURIComponent(encoded) : (ordinary ?? name);
        } catch {
            /* Use a neutral download name. */
        }
        url = URL.createObjectURL(blob);
        const anchor = document.createElement("a");
        anchor.href = url;
        anchor.download = name;
        anchor.click();
        anchor.remove();
    } finally {
        controllers.delete(controller);
        if (url) URL.revokeObjectURL(url);
    }
}
function pageHide() {
    clearSensitive();
}
function pageShow() {
    clearSensitive();
    ready.value = false;
    void refreshStatus().catch(() => undefined);
}
function visibility() {
    if (document.visibilityState === "visible") {
        tick();
        void refreshStatus().catch(() => undefined);
    }
}
export function useVaultSecurity(cleaner: () => void) {
    onMounted(() => {
        cleaners.add(cleaner);
        mounts++;
        if (mounts === 1) {
            interval = setInterval(tick, 250);
            polling = setInterval(() => {
                if (document.visibilityState === "visible")
                    void refreshStatus().catch(() => undefined);
            }, 10000);
            window.addEventListener("pagehide", pageHide);
            window.addEventListener("pageshow", pageShow);
            window.addEventListener("beforeunload", pageHide);
            document.addEventListener("visibilitychange", visibility);
            if (typeof BroadcastChannel !== "undefined") {
                channel = new BroadcastChannel("basecrm-vault-lock");
                channel.onmessage = (event) => {
                    if (event.data?.kind === "locked") {
                        failure.value = null;
                        clearSensitive(true);
                    } else if (
                        event.data?.kind === "expired" &&
                        typeof event.data.expires_at === "string" &&
                        Number.isFinite(Date.parse(event.data.expires_at)) &&
                        event.data.expires_at === status.value?.expires_at
                    )
                        clearSensitive(true);
                    else if (event.data?.kind === "refresh")
                        void refreshStatus().catch(() => undefined);
                };
            }
        }
        void refreshStatus().catch(() => {
            ready.value = true;
        });
    });
    onBeforeUnmount(() => {
        cleaner();
        cleaners.delete(cleaner);
        mounts--;
        if (mounts === 0) {
            clearSensitive();
            ready.value = false;
            if (interval) clearInterval(interval);
            if (polling) clearInterval(polling);
            if (expiryTimer) clearTimeout(expiryTimer);
            channel?.close();
            channel = null;
            window.removeEventListener("pagehide", pageHide);
            window.removeEventListener("pageshow", pageShow);
            window.removeEventListener("beforeunload", pageHide);
            document.removeEventListener("visibilitychange", visibility);
        }
    });
    return {
        status: readonly(status),
        remaining: readonly(remaining),
        ready: readonly(ready),
        failure: vaultFailure,
        unlocked: computed(
            () =>
                ready.value && !!status.value?.unlocked && remaining.value > 0,
        ),
        refreshStatus,
        lockVault,
    };
}
