import {
    clearSensitive,
    currentGeneration,
    isUnlocked,
    securityGeneration,
    VaultRequestError,
} from "./security";
import { csrf } from "./types";

/** Board-only binary reads share Vault lock semantics without changing the authentication layer. */
export function createBoardDownloader() {
    const controllers = new Set<AbortController>();
    function clear() {
        for (const controller of controllers) controller.abort();
        controllers.clear();
    }
    async function download(
        mappingId: number,
        transferId: string | null,
        valid: () => boolean,
    ): Promise<void> {
        if (!isUnlocked() || !valid())
            throw new VaultRequestError(
                "Protected board history is unavailable.",
                423,
            );
        if (
            !Number.isSafeInteger(mappingId) ||
            mappingId < 1 ||
            (transferId !== null &&
                !/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(
                    transferId,
                ))
        )
            throw new Error("Invalid protected board download.");
        const captured = securityGeneration();
        const controller = new AbortController();
        controllers.add(controller);
        let url: string | null = null;
        try {
            const response = await fetch(
                `/vault/api/board-history/${mappingId}/${transferId === null ? "export" : `assets/${encodeURIComponent(transferId)}/download`}`,
                {
                    method: "POST",
                    cache: "no-store",
                    credentials: "same-origin",
                    signal: controller.signal,
                    headers: {
                        "X-XSRF-TOKEN": csrf(),
                        Accept: "application/octet-stream",
                    },
                },
            );
            if ([401, 403, 404, 419, 423, 503].includes(response.status))
                clearSensitive(true);
            if (
                !response.ok ||
                !currentGeneration(captured) ||
                !valid() ||
                controller.signal.aborted
            )
                throw new VaultRequestError(
                    "Protected board history is unavailable.",
                    response.status,
                );
            const type = (response.headers.get("content-type") ?? "")
                .split(";")[0]
                .trim()
                .toLowerCase();
            const extensions: Record<string, string> = {
                "image/png": "png",
                "image/jpeg": "jpg",
                "image/gif": "gif",
                "image/webp": "webp",
            };
            if (
                transferId === null
                    ? type !== "text/plain"
                    : type !== "application/octet-stream" &&
                      !Object.hasOwn(extensions, type)
            )
                throw new Error("Invalid protected board download.");
            const blob = await response.blob();
            if (
                !currentGeneration(captured) ||
                !valid() ||
                controller.signal.aborted
            )
                throw new VaultRequestError(
                    "Protected board history is unavailable.",
                    423,
                );
            url = URL.createObjectURL(blob);
            const anchor = document.createElement("a");
            anchor.href = url;
            anchor.download =
                transferId === null
                    ? "protected-board-thread.txt"
                    : Object.hasOwn(extensions, type)
                      ? `protected-board-image.${extensions[type]}`
                      : "protected-board-image";
            anchor.click();
            anchor.remove();
        } finally {
            controllers.delete(controller);
            if (url) URL.revokeObjectURL(url);
        }
    }
    return { clear, download };
}
