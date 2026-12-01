<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { t } from "@/lib/i18n";
import {
    currentGeneration,
    downloadSourceEvent,
    request,
    securityGeneration,
    useVaultSecurity,
} from "../security";

interface Metadata {
    id: number;
    event_id: string;
    event: string;
    original_actor_id: string;
    original_time: string;
    retained_at: string;
}
interface Page {
    items: Metadata[];
    next_cursor: string | null;
}
interface Entry {
    originals: {
        metadata: Record<string, string>;
        data: string;
    };
}
const page = ref<Page | null>(null);
const selected = ref<Metadata | null>(null);
const entry = ref<Entry | null>(null);
const busy = ref(false);
const message = ref("");
let operation = 0;
function clear() {
    operation++;
    page.value = null;
    selected.value = null;
    entry.value = null;
    message.value = "";
    busy.value = false;
}
const security = useVaultSecurity(clear);
// Display the original as a JSON string so NUL, whitespace and escapes remain visible.
const original = computed(() =>
    entry.value ? JSON.stringify(entry.value.originals.data) : "",
);
async function load(cursor: string | null = null) {
    if (busy.value || !security.unlocked.value) return;
    const captured = securityGeneration();
    const started = ++operation;
    busy.value = true;
    selected.value = null;
    entry.value = null;
    message.value = "";
    try {
        const result = await request<Page>(
            `/vault/api/source-history${cursor ? `?cursor=${encodeURIComponent(cursor)}` : ""}`,
            "GET",
            undefined,
            true,
        );
        if (started === operation && currentGeneration(captured))
            page.value = result;
    } catch {
        if (started === operation && currentGeneration(captured)) {
            page.value = null;
            message.value = t("Protected source history is unavailable.");
        }
    } finally {
        if (started === operation) busy.value = false;
    }
}
async function show(item: Metadata) {
    if (busy.value) return;
    const captured = securityGeneration();
    const started = ++operation;
    busy.value = true;
    entry.value = null;
    selected.value = item;
    message.value = "";
    try {
        // Every explicit reveal makes a fresh server-authorized read.
        const result = await request<Entry>(
            `/vault/api/source-history/${item.id}/entry`,
            "POST",
            {},
            true,
        );
        if (started === operation && currentGeneration(captured))
            entry.value = result;
    } catch {
        if (started === operation && currentGeneration(captured))
            message.value = t("Protected source history is unavailable.");
    } finally {
        if (started === operation) busy.value = false;
    }
}
function hide() {
    operation++;
    entry.value = null;
    selected.value = null;
    busy.value = false;
}
async function download(item: Metadata) {
    if (busy.value) return;
    const captured = securityGeneration();
    const started = ++operation;
    busy.value = true;
    message.value = "";
    try {
        await downloadSourceEvent(
            item.id,
            () => started === operation && currentGeneration(captured),
        );
    } catch {
        if (started === operation && currentGeneration(captured))
            message.value = t("Protected source history is unavailable.");
    } finally {
        if (started === operation) busy.value = false;
    }
}
watch(
    security.unlocked,
    (unlocked) => {
        if (unlocked) void load();
    },
    { immediate: true },
);
onBeforeUnmount(clear);
</script>

<template>
    <section
        class="crm-card crm-flow"
        aria-labelledby="vault-source-history-title"
    >
        <h2 id="vault-source-history-title">
            {{ t("Protected source history") }}
        </h2>
        <p class="crm-muted">
            {{
                t(
                    "Retained source events are read-only originals, separate from CRM actions.",
                )
            }}
        </p>
        <p v-if="!security.unlocked.value" class="crm-muted">
            {{ t("Unlock the Vault to review protected source history.") }}
        </p>
        <template v-else>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    type="button"
                    :disabled="busy"
                    @click="load()"
                >
                    {{ t("Refresh") }}
                </button>
                <button
                    v-if="
                        page?.next_cursor !== null &&
                        page?.next_cursor !== undefined
                    "
                    class="crm-secondary"
                    type="button"
                    :disabled="busy"
                    @click="load(page.next_cursor)"
                >
                    {{ t("Next") }}
                </button>
            </div>
            <p v-if="page && page.items.length === 0" class="crm-muted">
                {{ t("No protected source events are available for review.") }}
            </p>
            <ul v-if="page?.items.length" class="crm-flow">
                <li v-for="item in page.items" :key="item.id" class="crm-flow">
                    <p>
                        {{ t("Source event") }}:
                        <bdi dir="ltr">{{ item.event }}</bdi> ·
                        {{ t("Event ID") }}:
                        <bdi dir="ltr">{{ item.event_id }}</bdi>
                    </p>
                    <p class="crm-muted">
                        {{ t("Original actor ID") }}:
                        <bdi dir="ltr">{{ item.original_actor_id }}</bdi> ·
                        {{ t("Original source time (raw)") }}:
                        <bdi dir="ltr">{{ item.original_time }}</bdi>
                    </p>
                    <div class="crm-form-action">
                        <button
                            class="crm-secondary"
                            type="button"
                            :disabled="busy"
                            @click="show(item)"
                        >
                            {{ t("Show original") }}
                        </button>
                        <button
                            class="crm-secondary"
                            type="button"
                            :disabled="busy"
                            @click="download(item)"
                        >
                            {{ t("Download original JSON") }}
                        </button>
                    </div>
                </li>
            </ul>
            <div v-if="entry && selected" class="crm-flow">
                <h3>
                    {{ t("Source event") }}:
                    <bdi dir="ltr">{{ selected.event_id }}</bdi>
                </h3>
                <p class="crm-muted">
                    {{
                        t(
                            "Lookup matches do not establish ownership of the complete original.",
                        )
                    }}
                </p>
                <label class="crm-field">
                    <span class="crm-field-label">{{
                        t("Original data (JSON string)")
                    }}</span>
                    <textarea
                        class="crm-input"
                        dir="ltr"
                        readonly
                        data-vault-sensitive
                        :value="original"
                        rows="8"
                        autocomplete="off"
                        spellcheck="false"
                    />
                </label>
                <div class="crm-form-action">
                    <button class="crm-secondary" type="button" @click="hide">
                        {{ t("Hide original") }}
                    </button>
                </div>
            </div>
        </template>
        <p v-if="message" class="crm-notice" role="status">{{ message }}</p>
        <p v-if="busy" role="status">{{ t("Working…") }}</p>
    </section>
</template>
