import { retainedImportKey } from "./import-state";

export interface ActivityImportProgress {
    total: number;
    accepted: number;
    pending: number;
    blocked: number;
    pending_request_key: string | null;
    source_configured: boolean;
    minimum_remaining_seconds: 45;
    maximum_per_request: 100;
    migration_complete: false;
    blocked_reason?:
        "prohibited_data" | "oversize" | "source_changed" | "conflict";
}
interface ActivityImportResult extends ActivityImportProgress {
    state: "verified" | "complete" | "review_required";
    accepted_in_request: number;
    replayed: boolean;
}
export interface ActivityImportView {
    progress: ActivityImportProgress | null;
    busy: boolean;
    running: boolean;
    continuing: boolean;
    stopping: boolean;
    retained_request: boolean;
    message: string;
}
interface Dependencies {
    read: () => Promise<unknown>;
    next: (key: string) => Promise<unknown>;
    generation: () => number;
    current: (generation: number) => boolean;
    window: () => string | null;
    remaining: () => number;
    newKey: () => string;
    changed: (view: ActivityImportView) => void;
    imported: () => void;
    failureLabel: (error: unknown) => string;
}
const reasons = new Set([
    "prohibited_data",
    "oversize",
    "source_changed",
    "conflict",
]);
const fields = [
    "total",
    "accepted",
    "pending",
    "blocked",
    "pending_request_key",
    "source_configured",
    "minimum_remaining_seconds",
    "maximum_per_request",
    "migration_complete",
];
function invalid(): never {
    throw new Error("Invalid activity import progress.");
}
export function activityImportProgress(
    input: unknown,
    result = false,
): ActivityImportProgress | ActivityImportResult {
    if (!input || typeof input !== "object" || Array.isArray(input)) invalid();
    const data = input as Record<string, unknown>;
    const required = result
        ? [...fields, "state", "accepted_in_request", "replayed"]
        : fields;
    if (
        required.some((key) => !Object.hasOwn(data, key)) ||
        Object.keys(data).some(
            (key) => !required.includes(key) && key !== "blocked_reason",
        )
    )
        invalid();
    for (const key of ["total", "accepted", "pending", "blocked"])
        if (!Number.isSafeInteger(data[key]) || (data[key] as number) < 0)
            invalid();
    if (
        (data.accepted as number) +
            (data.pending as number) +
            (data.blocked as number) !==
            data.total ||
        typeof data.source_configured !== "boolean" ||
        data.minimum_remaining_seconds !== 45 ||
        data.maximum_per_request !== 100 ||
        data.migration_complete !== false ||
        (Object.hasOwn(data, "blocked_reason") &&
            !reasons.has(data.blocked_reason as string))
    )
        invalid();
    retainedImportKey(null, data.pending_request_key as string | null);
    if (
        result &&
        (data.pending_request_key !== null ||
            !["verified", "complete", "review_required"].includes(
                data.state as string,
            ) ||
            !Number.isSafeInteger(data.accepted_in_request) ||
            (data.accepted_in_request as number) < 0 ||
            (data.accepted_in_request as number) > 100 ||
            (data.accepted_in_request as number) > (data.accepted as number) ||
            typeof data.replayed !== "boolean")
    )
        invalid();
    // Closed metadata DTO only. Source text and unexpected properties never enter UI state.
    return { ...data } as unknown as
        ActivityImportProgress | ActivityImportResult;
}

/** Explicit clicks only. No timer, authentication call, background run or automatic retry. */
export function createActivityImportController(deps: Dependencies) {
    const state: ActivityImportView = {
        progress: null,
        busy: false,
        running: false,
        continuing: false,
        stopping: false,
        retained_request: false,
        message: "",
    };
    let key: string | null = null;
    let operation = 0;
    let loadRevision = 0;
    let flight = false;
    const publish = () =>
        deps.changed({
            ...state,
            retained_request: key !== null,
            progress: state.progress ? { ...state.progress } : null,
        });
    const windowValid = (generation: number, window: string | null) =>
        window !== null && deps.current(generation) && deps.window() === window;
    function clear() {
        operation++;
        loadRevision++;
        state.progress = null;
        state.message = "";
        state.busy = flight;
        state.running = false;
        state.continuing = false;
        state.stopping = false;
        // An ambiguous UUID survives grant clearing; only a settled acknowledgement clears it.
        publish();
    }
    async function load() {
        if (flight || !deps.current(deps.generation())) return;
        const generation = deps.generation();
        const window = deps.window();
        const started = operation;
        const revision = ++loadRevision;
        state.busy = true;
        publish();
        try {
            const progress = activityImportProgress(await deps.read());
            if (
                !windowValid(generation, window) ||
                started !== operation ||
                revision !== loadRevision
            )
                return;
            const retained = retainedImportKey(
                key,
                progress.pending_request_key,
            );
            key = retained.key;
            state.progress = progress;
            state.message = retained.restoredDifferent
                ? "The server restored a retained import request. Review the progress before continuing."
                : key !== null
                  ? "Status refreshed. A retained request must be reconciled before another page."
                  : "";
        } catch {
            if (
                windowValid(generation, window) &&
                started === operation &&
                revision === loadRevision
            ) {
                state.progress = null;
                state.message = "Protected activity import is unavailable.";
            }
        } finally {
            if (started === operation && revision === loadRevision) {
                state.busy = false;
                publish();
            }
        }
    }
    function cancel() {
        if (!flight || state.stopping) return;
        operation++;
        state.progress = null;
        state.continuing = false;
        state.stopping = true;
        state.message =
            "Stopping after the current request. It may still finish on the server.";
        publish();
    }
    async function run(continuous = false) {
        if (
            state.busy ||
            flight ||
            !state.progress?.source_configured ||
            (state.progress.pending < 1 && (key === null || continuous)) ||
            deps.remaining() <= 45 ||
            !deps.current(deps.generation())
        )
            return;
        const generation = deps.generation();
        const window = deps.window();
        const started = ++operation;
        loadRevision++;
        flight = true;
        state.busy = true;
        state.running = true;
        state.continuing = continuous;
        state.stopping = false;
        state.message = "";
        publish();
        try {
            do {
                if (
                    !windowValid(generation, window) ||
                    started !== operation ||
                    deps.remaining() <= 45 ||
                    !state.progress ||
                    (state.progress.pending < 1 && key === null)
                )
                    break;
                key ??= deps.newKey();
                retainedImportKey(key, null);
                const prior = state.progress;
                const result = activityImportProgress(
                    await deps.next(key),
                    true,
                ) as ActivityImportResult;
                if (!windowValid(generation, window) || started !== operation)
                    break;
                state.progress = result;
                // review_required is settled accounting, not an ambiguous transfer.
                key = null;
                if (result.accepted_in_request > 0) deps.imported();
                publish();
                if (result.state === "review_required") {
                    state.message =
                        "Some source events need operator review. Their originals were not imported.";
                    break;
                }
                if (result.state === "complete" || result.pending === 0) break;
                if (
                    !result.replayed &&
                    result.pending >= prior.pending &&
                    result.accepted <= prior.accepted &&
                    result.blocked <= prior.blocked
                ) {
                    state.message =
                        "The page finished. Review the status before continuing.";
                    break;
                }
            } while (continuous);
            if (windowValid(generation, window) && started === operation) {
                if (state.progress?.pending === 0 && key === null) {
                    state.message = state.progress.blocked
                        ? "Some source events need operator review. Their originals were not imported."
                        : "All approved source events have been retained.";
                }
                state.message ||=
                    deps.remaining() <= 45
                        ? "Not enough time remains in this Vault unlock to start another request."
                        : "Activity import paused. Review the status before continuing.";
            }
        } catch (error) {
            if (windowValid(generation, window) && started === operation)
                state.message = deps.failureLabel(error);
        } finally {
            flight = false;
            state.busy = false;
            state.running = false;
            state.continuing = false;
            if (windowValid(generation, window) && state.stopping)
                state.message =
                    "Stopped. Refresh the status to reconcile the retained request.";
            state.stopping = false;
            publish();
        }
    }
    return { clear, load, cancel, run };
}
