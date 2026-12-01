<script setup lang="ts">
import { onBeforeUnmount, shallowRef, watch } from "vue";
import { t } from "@/lib/i18n";
import {
    currentGeneration,
    request,
    securityGeneration,
    useVaultSecurity,
    VaultRequestError,
} from "../security";
import { importFailureLabel } from "../import-state";
import {
    createBoardImportController,
    type BoardImportPhase,
    type BoardImportView,
} from "../board-import-state";

const emit = defineEmits<{ imported: [] }>();
const view = shallowRef<BoardImportView>({
    progress: null,
    busy: false,
    running: null,
    continuing: false,
    stopping: false,
    retained_threads: false,
    retained_assets: false,
    message: "",
});
const security = useVaultSecurity(() => controller.clear());
const controller = createBoardImportController({
    read: () =>
        request("/vault/api/imports/monday/boards", "GET", undefined, true),
    next: (phase, request_key) =>
        request(
            `/vault/api/imports/monday/boards/${phase}/next`,
            "POST",
            { request_key },
            true,
        ),
    generation: securityGeneration,
    current: currentGeneration,
    window: () => security.status.value?.expires_at ?? null,
    remaining: () => security.remaining.value,
    changed: (next) => (view.value = next),
    imported: () => emit("imported"),
    failureLabel: (error) =>
        importFailureLabel(
            error instanceof VaultRequestError
                ? error.importFailure
                : undefined,
            error instanceof VaultRequestError ? error.code : 0,
        ),
});
const phases: {
    phase: BoardImportPhase;
    caption: string;
    one: string;
    continuous: string;
}[] = [
    {
        phase: "threads",
        caption: "Board discussions retained",
        one: "Import one discussion",
        continuous: "Continue discussions while unlocked",
    },
    {
        phase: "assets",
        caption: "Discussion images retained",
        one: "Import one image",
        continuous: "Continue images while unlocked",
    },
];
function retained(phase: BoardImportPhase) {
    return phase === "threads"
        ? view.value.retained_threads
        : view.value.retained_assets;
}
function available(phase: BoardImportPhase, continuous = false) {
    const progress = view.value.progress;
    if (
        !progress ||
        view.value.busy ||
        !progress.source_configured ||
        security.remaining.value <= 85
    )
        return false;
    if (phase === "threads" && view.value.retained_assets) return false;
    if (phase === "assets" && view.value.retained_threads) return false;
    if (
        continuous &&
        (view.value.retained_threads ||
            view.value.retained_assets ||
            progress.reconciliation_required)
    )
        return false;
    return (
        retained(phase) ||
        (phase === "threads"
            ? progress.pending_thread_request_key !== null
            : progress.pending_asset_request_key !== null)
    );
}
watch(
    security.unlocked,
    (unlocked) => {
        if (unlocked) void controller.load();
    },
    { immediate: true },
);
onBeforeUnmount(() => controller.dispose());
</script>

<template>
    <section
        class="crm-card crm-flow"
        aria-labelledby="vault-board-import-title"
    >
        <h2 id="vault-board-import-title">{{ t("Protected board import") }}</h2>
        <p class="crm-muted">
            {{
                t(
                    "Retain approved board discussions and their images as protected, read-only originals.",
                )
            }}
        </p>
        <p v-if="!security.unlocked.value" class="crm-muted">
            {{ t("Unlock the Vault to continue the approved board import.") }}
        </p>
        <template v-else>
            <p
                v-if="view.progress && !view.progress.source_configured"
                class="crm-notice"
            >
                {{ t("Import connection is not configured yet.") }}
            </p>
            <p class="crm-muted">
                {{
                    t(
                        "Each request retains one discussion or image within the current Vault unlock.",
                    )
                }}
                {{ t("Continue pauses when the unlock is close to expiring.") }}
            </p>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    type="button"
                    :disabled="view.busy"
                    @click="controller.load()"
                >
                    {{ t("Refresh status") }}
                </button>
                <button
                    v-if="view.running && !view.stopping"
                    class="crm-secondary"
                    type="button"
                    @click="controller.cancel()"
                >
                    {{ t("Stop after current request") }}
                </button>
            </div>
            <div v-for="entry in phases" :key="entry.phase" class="crm-flow">
                <p v-if="view.progress" role="status" data-vault-sensitive>
                    {{ t(entry.caption) }}:
                    <bdi dir="ltr"
                        >{{
                            entry.phase === "threads"
                                ? view.progress.threads_accepted
                                : view.progress.assets_accepted
                        }}
                        /
                        {{
                            entry.phase === "threads"
                                ? view.progress.threads_total
                                : view.progress.asset_total
                        }}</bdi
                    >
                </p>
                <div class="crm-form-action">
                    <button
                        class="crm-secondary"
                        type="button"
                        :disabled="!available(entry.phase)"
                        @click="controller.run(entry.phase)"
                    >
                        {{
                            retained(entry.phase)
                                ? t("Reconcile retained request")
                                : t(entry.one)
                        }}
                    </button>
                    <button
                        class="crm-button"
                        type="button"
                        :disabled="!available(entry.phase, true)"
                        @click="controller.run(entry.phase, true)"
                    >
                        {{
                            view.running === entry.phase && view.continuing
                                ? t("Working…")
                                : t(entry.continuous)
                        }}
                    </button>
                </div>
            </div>
            <p
                v-if="view.message"
                class="crm-notice"
                role="status"
                data-vault-sensitive
            >
                {{ t(view.message) }}
            </p>
        </template>
    </section>
</template>
