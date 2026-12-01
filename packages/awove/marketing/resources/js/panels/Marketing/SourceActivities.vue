<script setup lang="ts">
import { t } from "@/lib/i18n";
import { onBeforeUnmount, ref, watch } from "vue";

const props = defineProps<{ endpoint: string }>();
type Entry = {
    id: number;
    event_code: string;
    entity_code: string;
    source_timestamp_ticks: string;
    source_author_id: string;
    source_id: string;
    board_id: string;
    download_url: string;
};
const entries = ref<Entry[]>([]);
const next = ref<number | null>(null);
const busy = ref(false);
const error = ref("");
let request: AbortController | undefined;
async function load(before?: number) {
    request?.abort();
    request = new AbortController();
    const signal = request.signal;
    busy.value = true;
    error.value = "";
    try {
        const response = await fetch(
            props.endpoint + (before ? `?before=${before}` : ""),
            {
                headers: { Accept: "application/json" },
                cache: "no-store",
                signal,
            },
        );
        if (!response.ok) throw new Error();
        const value = await response.json();
        const token = (s: unknown) =>
            typeof s === "string" && /^[A-Za-z0-9_-]{1,255}$/.test(s);
        if (
            !Array.isArray(value.entries) ||
            value.entries.length > 10 ||
            !value.entries.every(
                (e: Entry) =>
                    Number.isSafeInteger(e.id) &&
                    e.id > 0 &&
                    token(e.event_code) &&
                    token(e.entity_code) &&
                    token(e.source_author_id) &&
                    token(e.source_id) &&
                    token(e.board_id) &&
                    typeof e.source_timestamp_ticks === "string" &&
                    /^[0-9]{17}$/.test(e.source_timestamp_ticks) &&
                    e.download_url === `${props.endpoint}/${e.id}/download`,
            ) ||
            (value.next_before !== null &&
                (!Number.isSafeInteger(value.next_before) ||
                    value.next_before <= 0))
        )
            throw new Error();
        if (!signal.aborted) {
            entries.value = before
                ? [...entries.value, ...value.entries]
                : value.entries;
            next.value = value.next_before;
        }
    } catch {
        if (!signal.aborted)
            error.value = t("Marketing source activities could not be loaded.");
    } finally {
        if (!signal.aborted) busy.value = false;
    }
}
watch(
    () => props.endpoint,
    () => {
        entries.value = [];
        next.value = null;
        void load();
    },
    { immediate: true },
);
onBeforeUnmount(() => request?.abort());
</script>

<template>
    <div class="crm-flow">
        <p class="crm-notice-panel">
            {{ t("Source activity originals require import review.") }}
        </p>
        <p v-if="error" role="alert" class="crm-alert">{{ error }}</p>
        <p v-if="!busy && entries.length === 0">
            {{ t("No Marketing source activity originals yet.") }}
        </p>
        <article
            v-for="entry in entries"
            :key="entry.id"
            class="crm-card crm-flow"
        >
            <p>{{ entry.event_code }} · {{ entry.entity_code }}</p>
            <p class="crm-muted">
                {{ t("Source board") }}: {{ entry.board_id }} ·
                {{ t("Source activity ID") }}: {{ entry.source_id }}
            </p>
            <p class="crm-muted">
                {{ t("Original source timestamp") }}:
                {{ entry.source_timestamp_ticks }}
            </p>
            <a class="crm-secondary" :href="entry.download_url">{{
                t("Download exact source activity")
            }}</a>
        </article>
        <button
            v-if="next"
            class="crm-secondary"
            type="button"
            :disabled="busy"
            @click="load(next)"
        >
            {{ t("Load earlier originals") }}
        </button>
        <p v-if="busy" role="status">{{ t("Loading original data…") }}</p>
    </div>
</template>
