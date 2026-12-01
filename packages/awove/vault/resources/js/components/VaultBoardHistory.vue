<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from "vue";
import { t } from "@/lib/i18n";
import {
    currentGeneration,
    request,
    securityGeneration,
    useVaultSecurity,
} from "../security";
import {
    createBoardHistoryController,
    type BoardHistoryView,
} from "../board-history-state";
import { createBoardDownloader } from "../board-history-download";

const view = shallowRef<BoardHistoryView>({
    page: null,
    selected: null,
    entry: null,
    busy: false,
    message: "",
});
const downloader = createBoardDownloader();
const security = useVaultSecurity(() => controller.clear());
const controller = createBoardHistoryController({
    list: () => request("/vault/api/board-history", "GET", undefined, true),
    entry: (mappingId) =>
        request(
            `/vault/api/board-history/${mappingId}/entry`,
            "POST",
            {},
            true,
        ),
    download: downloader.download,
    cancelDownloads: downloader.clear,
    generation: securityGeneration,
    current: currentGeneration,
    window: () => security.status.value?.expires_at ?? null,
    changed: (next) => (view.value = next),
});
const original = computed(() =>
    view.value.entry ? JSON.stringify(view.value.entry.originals, null, 2) : "",
);
watch(
    security.unlocked,
    (unlocked) => {
        if (unlocked) void controller.load();
    },
    { immediate: true },
);
onBeforeUnmount(() => controller.dispose());
defineExpose({ refreshMetadata: controller.load });
</script>

<template>
    <section
        class="crm-card crm-flow"
        aria-labelledby="vault-board-history-title"
    >
        <h2 id="vault-board-history-title">
            {{ t("Protected board discussions") }}
        </h2>
        <p class="crm-muted">
            {{
                t(
                    "Original board posts and replies are read-only and kept separately from customer records.",
                )
            }}
        </p>
        <p v-if="!security.unlocked.value" class="crm-muted">
            {{ t("Unlock the Vault to review protected board discussions.") }}
        </p>
        <template v-else>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    type="button"
                    :disabled="view.busy"
                    @click="controller.load()"
                >
                    {{ t("Refresh") }}
                </button>
            </div>
            <p
                v-if="view.page && view.page.entries.length === 0"
                class="crm-muted"
            >
                {{
                    t(
                        "No protected board discussions are available for review.",
                    )
                }}
            </p>
            <ul v-if="view.page?.entries.length" class="crm-flow">
                <li
                    v-for="item in view.page.entries"
                    :key="item.mapping_id"
                    class="crm-flow"
                >
                    <p data-vault-sensitive>
                        {{ t("Source board ID") }}:
                        <bdi dir="ltr">{{ item.board_id }}</bdi> ·
                        {{ t("Source post ID") }}:
                        <bdi dir="ltr">{{ item.post_id }}</bdi>
                    </p>
                    <p class="crm-muted" data-vault-sensitive>
                        {{ t("Replies") }}:
                        <bdi dir="ltr">{{ item.reply_count }}</bdi> ·
                        {{ t("Images") }}:
                        <bdi dir="ltr">{{ item.asset_count }}</bdi>
                    </p>
                    <div class="crm-form-action">
                        <button
                            class="crm-secondary"
                            type="button"
                            :disabled="view.busy"
                            @click="controller.show(item)"
                        >
                            {{ t("Show original") }}
                        </button>
                        <button
                            class="crm-secondary"
                            type="button"
                            :disabled="view.busy"
                            @click="controller.download(item)"
                        >
                            {{ t("Download original TXT") }}
                        </button>
                    </div>
                </li>
            </ul>
            <div v-if="view.entry && view.selected" class="crm-flow">
                <h3 data-vault-sensitive>
                    {{ t("Source post ID") }}:
                    <bdi dir="ltr">{{ view.selected.post_id }}</bdi>
                </h3>
                <p class="crm-muted">
                    {{
                        t(
                            "The complete original preserves source text, authors, times, and reply relationships.",
                        )
                    }}
                </p>
                <label class="crm-field">
                    <span class="crm-field-label">{{
                        t("Original discussion (JSON)")
                    }}</span>
                    <textarea
                        class="crm-input"
                        dir="ltr"
                        readonly
                        data-vault-sensitive
                        :value="original"
                        rows="12"
                        autocomplete="off"
                        spellcheck="false"
                    />
                </label>
                <div class="crm-form-action">
                    <button
                        class="crm-secondary"
                        type="button"
                        @click="controller.hide()"
                    >
                        {{ t("Hide original") }}
                    </button>
                </div>
                <ul v-if="view.entry.assets.length" class="crm-flow">
                    <li
                        v-for="(asset, index) in view.entry.assets"
                        :key="asset.transfer_id"
                    >
                        <button
                            class="crm-secondary"
                            type="button"
                            :disabled="view.busy"
                            @click="
                                controller.download(
                                    view.selected!,
                                    asset.transfer_id,
                                )
                            "
                        >
                            {{ t("Download discussion image") }}
                            <bdi dir="ltr">{{ index + 1 }}</bdi>
                        </button>
                    </li>
                </ul>
            </div>
            <p v-if="view.message" class="crm-notice" role="status">
                {{ t(view.message) }}
            </p>
            <p v-if="view.busy" role="status">{{ t("Working…") }}</p>
        </template>
    </section>
</template>
