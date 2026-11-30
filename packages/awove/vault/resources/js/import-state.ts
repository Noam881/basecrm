/** Import errors contain fixed metadata only; upstream text is never a display message. */
export interface SourceImportFailure {
    phase: "source_query" | "source_validation";
    category: string;
}
const queryFailures = new Set([
    "network_error",
    "http_error",
    "authentication_failed",
    "access_denied",
    "api_error",
    "version_mismatch",
    "invalid_response",
    "response_too_large",
]);
export function sourceImportFailure(
    status: number,
    value: unknown,
): SourceImportFailure | undefined {
    if (!value || typeof value !== "object" || Array.isArray(value)) return;
    const data = value as Record<string, unknown>;
    if (
        Object.keys(data).length !== 2 ||
        typeof data.category !== "string" ||
        !(
            (data.phase === "source_query" &&
                ((status === 502 && queryFailures.has(data.category)) ||
                    (status === 429 && data.category === "rate_limited"))) ||
            (data.phase === "source_validation" &&
                status === 422 &&
                ["source_mismatch", "prohibited_data"].includes(data.category))
        )
    )
        return;
    return {
        phase: data.phase as SourceImportFailure["phase"],
        category: data.category,
    };
}
export function importFailureLabel(
    failure?: SourceImportFailure,
    status = 0,
): string {
    if (failure?.category === "rate_limited" || status === 429)
        return "The source rate limit was reached. Wait before retrying the retained request.";
    if (
        failure &&
        ["authentication_failed", "access_denied"].includes(failure.category)
    )
        return "The source connection needs operator review. The retained request was kept.";
    if (failure?.phase === "source_validation")
        return "The source record needs operator review before retrying. The retained request was kept.";
    if (failure?.category === "version_mismatch")
        return "The source API version needs operator review. The retained request was kept.";
    return "The source import could not be completed. Retry the retained request after reviewing the issue.";
}

const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i;
export function retainedImportKey(
    current: string | null,
    pending: string | null,
): { key: string | null; restoredDifferent: boolean } {
    if (
        (current !== null && !uuid.test(current)) ||
        (pending !== null &&
            (typeof pending !== "string" || !uuid.test(pending)))
    )
        throw new Error("Invalid import progress.");
    return {
        key: pending ?? current,
        restoredDifferent:
            current !== null && pending !== null && current !== pending,
    };
}
