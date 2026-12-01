import { retainedImportKey } from "./import-state";

export type BoardImportPhase = "threads" | "assets";
export interface BoardImportProgress {
    threads_total: number;
    threads_accepted: number;
    asset_total: number;
    assets_accepted: number;
    pending_thread_request_key: string | null;
    pending_asset_request_key: string | null;
    reconciliation_required: boolean;
    source_configured: boolean;
    minimum_remaining_seconds: 85;
    migration_complete: false;
}
interface BoardImportResult extends BoardImportProgress {
    state: "verified" | "reconciliation-required";
    replayed: boolean;
}
export interface BoardImportView {
    progress: BoardImportProgress | null;
    busy: boolean;
    running: BoardImportPhase | null;
    continuing: boolean;
    stopping: boolean;
    retained_threads: boolean;
    retained_assets: boolean;
    message: string;
}
interface Dependencies {
    read: () => Promise<unknown>;
    next: (phase: BoardImportPhase, key: string) => Promise<unknown>;
    generation: () => number;
    current: (generation: number) => boolean;
    window: () => string | null;
    remaining: () => number;
    changed: (view: BoardImportView) => void;
    imported: () => void;
    failureLabel: (error: unknown) => string;
}
const fields = [
    "threads_total",
    "threads_accepted",
    "asset_total",
    "assets_accepted",
    "pending_thread_request_key",
    "pending_asset_request_key",
    "reconciliation_required",
    "source_configured",
    "minimum_remaining_seconds",
    "migration_complete",
];
function invalid(): never {
    throw new Error("Invalid board import progress.");
}
export function boardImportProgress(
    input: unknown,
    result = false,
): BoardImportProgress | BoardImportResult {
    if (!input || typeof input !== "object" || Array.isArray(input)) invalid();
    const data = input as Record<string, unknown>;
    const keys = result ? [...fields, "state", "replayed"] : fields;
    if (
        Object.keys(data).length !== keys.length ||
        keys.some((key) => !Object.hasOwn(data, key))
    )
        invalid();
    for (const key of [
        "threads_total",
        "threads_accepted",
        "asset_total",
        "assets_accepted",
    ])
        if (!Number.isSafeInteger(data[key]) || (data[key] as number) < 0)
            invalid();
    if (
        (data.threads_accepted as number) > (data.threads_total as number) ||
        (data.assets_accepted as number) > (data.asset_total as number) ||
        typeof data.reconciliation_required !== "boolean" ||
        typeof data.source_configured !== "boolean" ||
        data.minimum_remaining_seconds !== 85 ||
        data.migration_complete !== false
    )
        invalid();
    for (const key of [
        "pending_thread_request_key",
        "pending_asset_request_key",
    ])
        retainedImportKey(null, data[key] as string | null);
    if (
        ((data.threads_accepted as number) < (data.threads_total as number) &&
            data.pending_thread_request_key === null) ||
        ((data.assets_accepted as number) < (data.asset_total as number) &&
            data.pending_asset_request_key === null) ||
        (result &&
            (!["verified", "reconciliation-required"].includes(
                data.state as string,
            ) ||
                typeof data.replayed !== "boolean"))
    )
        invalid();
    return { ...data } as unknown as BoardImportProgress | BoardImportResult;
}
const pendingKey = (progress: BoardImportProgress, phase: BoardImportPhase) =>
    phase === "threads"
        ? progress.pending_thread_request_key
        : progress.pending_asset_request_key;
const accepted = (progress: BoardImportProgress, phase: BoardImportPhase) =>
    phase === "threads" ? progress.threads_accepted : progress.assets_accepted;

/** Server-issued keys only. A lost acknowledgement must be reconciled explicitly. */
export function createBoardImportController(deps: Dependencies) {
    const state: BoardImportView = {
        progress: null,
        busy: false,
        running: null,
        continuing: false,
        stopping: false,
        retained_threads: false,
        retained_assets: false,
        message: "",
    };
    const retained: Record<BoardImportPhase, string | null> = {
        threads: null,
        assets: null,
    };
    let operation = 0;
    let revision = 0;
    let flight = false;
    let disposed = false;
    const publish = () => {
        if (!disposed)
            deps.changed({
                ...state,
                progress: state.progress ? { ...state.progress } : null,
                retained_threads: retained.threads !== null,
                retained_assets: retained.assets !== null,
            });
    };
    const valid = (generation: number, window: string | null) =>
        !disposed &&
        window !== null &&
        deps.current(generation) &&
        deps.window() === window;
    function clear() {
        operation++;
        revision++;
        state.progress = null;
        state.message = "";
        state.busy = flight;
        state.running = null;
        state.continuing = false;
        state.stopping = false;
        // Only UUIDs survive a lock, for explicit reconciliation after a new unlock.
        publish();
    }
    function dispose() {
        clear();
        disposed = true;
    }
    async function load() {
        if (flight || disposed || !deps.current(deps.generation())) return;
        const generation = deps.generation();
        const window = deps.window();
        const started = operation;
        const loading = ++revision;
        state.busy = true;
        publish();
        try {
            const progress = boardImportProgress(await deps.read());
            if (
                !valid(generation, window) ||
                started !== operation ||
                loading !== revision
            )
                return;
            state.progress = progress;
            state.message =
                retained.threads !== null || retained.assets !== null
                    ? "Refresh completed. Reconcile the retained board request before continuing."
                    : progress.reconciliation_required
                      ? "A board import request needs operator reconciliation."
                      : "";
        } catch {
            if (
                valid(generation, window) &&
                started === operation &&
                loading === revision
            ) {
                state.progress = null;
                state.message = "Protected board import is unavailable.";
            }
        } finally {
            if (started === operation && loading === revision) {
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
    async function run(phase: BoardImportPhase, continuous = false) {
        if (
            disposed ||
            flight ||
            state.busy ||
            !state.progress?.source_configured ||
            deps.remaining() <= 85 ||
            !deps.current(deps.generation()) ||
            (retained[phase] === null &&
                pendingKey(state.progress, phase) === null) ||
            (continuous &&
                (retained.threads !== null ||
                    retained.assets !== null ||
                    state.progress.reconciliation_required)) ||
            (phase === "threads" && retained.assets !== null) ||
            (phase === "assets" && retained.threads !== null)
        )
            return;
        const generation = deps.generation();
        const window = deps.window();
        const started = ++operation;
        revision++;
        flight = true;
        state.busy = true;
        state.running = phase;
        state.continuing = continuous;
        state.stopping = false;
        state.message = "";
        publish();
        try {
            do {
                if (
                    !valid(generation, window) ||
                    started !== operation ||
                    deps.remaining() <= 85 ||
                    !state.progress
                )
                    break;
                const key =
                    retained[phase] ?? pendingKey(state.progress, phase);
                if (key === null) break;
                retained[phase] = key;
                const prior = state.progress;
                const result = boardImportProgress(
                    await deps.next(phase, key),
                    true,
                ) as BoardImportResult;
                if (!valid(generation, window) || started !== operation) break;
                if (
                    result.threads_total !== prior.threads_total ||
                    result.asset_total !== prior.asset_total ||
                    result.threads_accepted < prior.threads_accepted ||
                    result.assets_accepted < prior.assets_accepted
                )
                    invalid();
                state.progress = result;
                if (result.state === "reconciliation-required") {
                    state.message =
                        "A board import request needs operator reconciliation.";
                    break;
                }
                retained[phase] = null;
                if (accepted(result, phase) > accepted(prior, phase))
                    deps.imported();
                publish();
                if (result.reconciliation_required) {
                    state.message =
                        "A board import request needs operator reconciliation.";
                    break;
                }
                if (pendingKey(result, phase) === null) break;
                if (
                    pendingKey(result, phase) === key ||
                    (!result.replayed &&
                        accepted(result, phase) <= accepted(prior, phase))
                ) {
                    state.message =
                        "The request finished. Review board import status before continuing.";
                    break;
                }
            } while (continuous);
            if (valid(generation, window) && started === operation)
                state.message ||=
                    deps.remaining() <= 85
                        ? "Not enough time remains in this Vault unlock to start another request."
                        : state.progress &&
                            pendingKey(state.progress, phase) === null &&
                            retained[phase] === null
                          ? phase === "threads"
                              ? "All approved board discussions have been retained."
                              : "All approved discussion images have been retained."
                          : "Board import paused. Review the status before continuing.";
        } catch (error) {
            if (valid(generation, window) && started === operation)
                state.message = deps.failureLabel(error);
        } finally {
            flight = false;
            state.busy = false;
            state.running = null;
            state.continuing = false;
            if (valid(generation, window) && state.stopping)
                state.message =
                    "Stopped. Refresh the status to reconcile the retained request.";
            state.stopping = false;
            publish();
        }
    }
    return { clear, dispose, load, cancel, run };
}
