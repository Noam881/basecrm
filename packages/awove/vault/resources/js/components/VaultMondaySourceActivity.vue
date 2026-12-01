<script setup lang="ts">
import { shallowRef, watch } from "vue";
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
    createActivityImportController,
    type ActivityImportView,
} from "../activity-import-state";

const emit = defineEmits<{ imported: [] }>();
const view = shallowRef<ActivityImportView>({
    progress: null,
    busy: false,
    running: false,
    continuing: false,
    stopping: false,
    retained_request: false,
    message: "",
});
const security = useVaultSecurity(() => controller.clear());
const controller = createActivityImportController({
    read: () =>
        request("/vault/api/imports/monday/activity", "GET", undefined, true),
    next: (request_key) =>
        request(
            "/vault/api/imports/monday/activity/next",
            "POST",
            { request_key },
            true,
        ),
    generation: securityGeneration,
    current: currentGeneration,
    window: () => security.status.value?.expires_at ?? null,
    remaining: () => security.remaining.value,
    newKey: () => crypto.randomUUID(),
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
watch(
    security.unlocked,
    (unlocked) => {
        if (unlocked) void controller.load();
    },
    { immediate: true },
);
</script>

<template>
    <section
        class="crm-card crm-flow"
        aria-labelledby="vault-activity-import-title"
    >
        <h2 id="vault-activity-import-title">
            {{ t("Protected activity import") }}
        </h2>
        <p class="crm-muted">
            {{
                t(
                    "Import approved source events into protected, read-only history.",
                )
            }}
        </p>
        <p v-if="!security.unlocked.value" class="crm-muted">
            {{
                t("Unlock the Vault to continue the approved activity import.")
            }}
        </p>
        <template v-else>
            <p
                v-if="view.progress && !view.progress.source_configured"
                class="crm-notice"
            >
                {{ t("Import connection is not configured yet.") }}
            </p>
            <p v-if="view.progress" role="status" data-vault-sensitive>
                {{ t("Events retained") }}:
                <bdi dir="ltr"
                    >{{ view.progress.accepted }} /
                    {{ view.progress.total }}</bdi
                >
                · {{ t("Events pending") }}:
                <bdi dir="ltr">{{ view.progress.pending }}</bdi> ·
                {{ t("Events needing review") }}:
                <bdi dir="ltr">{{ view.progress.blocked }}</bdi>
            </p>
            <p class="crm-muted">
                {{
                    t(
                        "Each request handles up to 100 events within the current Vault unlock.",
                    )
                }}
                {{
                    t(
                        "Continue stops when time is short. No background import or automatic unlock runs.",
                    )
                }}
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
                    class="crm-secondary"
                    type="button"
                    :disabled="
                        view.busy ||
                        !view.progress?.source_configured ||
                        (!view.progress.pending && !view.retained_request) ||
                        security.remaining.value <= 45
                    "
                    @click="controller.run()"
                >
                    {{
                        view.retained_request
                            ? t("Reconcile retained request")
                            : t("Import next page")
                    }}
                </button>
                <button
                    class="crm-button"
                    type="button"
                    :disabled="
                        view.busy ||
                        !view.progress?.source_configured ||
                        !view.progress.pending ||
                        security.remaining.value <= 45
                    "
                    @click="controller.run(true)"
                >
                    {{
                        view.continuing
                            ? t("Working…")
                            : t("Continue while unlocked")
                    }}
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
