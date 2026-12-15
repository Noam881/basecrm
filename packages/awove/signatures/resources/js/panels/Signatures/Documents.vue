<script setup lang="ts">
import { t } from "@/lib/i18n";
import { Link } from "@inertiajs/vue3";
import { onBeforeUnmount, ref, watch } from "vue";
import DataTable from "../../../../../crm-core/resources/js/components/table/DataTable.vue";
import { queryString } from "../../../../../crm-core/resources/js/components/table/queryString";
import type { TablePayload } from "../../../../../crm-core/resources/js/components/table/types";
import { localUrl } from "../../types";
const props = defineProps<{ endpoint: string }>();
const table = ref<TablePayload | null>(null);
const prepareUrl = ref("");
const canPrepare = ref(false);
const error = ref("");
const busy = ref(false);
let controller: AbortController | undefined;
async function load(query: Record<string, unknown> = {}) {
    const search = queryString(query);
    controller?.abort();
    const active = new AbortController();
    controller = active;
    busy.value = true;
    error.value = "";
    try {
        if (!localUrl(props.endpoint)) throw new Error();
        const url = `${props.endpoint}${search ? `${props.endpoint.includes("?") ? "&" : "?"}${search}` : ""}`;
        const response = await fetch(url, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
            cache: "no-store",
            signal: active.signal,
        });
        if (!response.ok) throw new Error();
        const result = (await response.json()) as {
            table: TablePayload;
            can_prepare: boolean;
            prepare_url: string;
        };
        if (
            !result.table ||
            !Array.isArray(result.table.columns) ||
            !Array.isArray(result.table.page?.data)
        )
            throw new Error();
        if (controller === active) {
            table.value = result.table;
            canPrepare.value = result.can_prepare === true;
            prepareUrl.value = localUrl(result.prepare_url);
        }
    } catch {
        if (!active.signal.aborted && controller === active) {
            table.value = null;
            error.value = t(
                "Signature requests could not be loaded. Please try again.",
            );
        }
    } finally {
        if (controller === active) {
            controller = undefined;
            busy.value = false;
        }
    }
}
watch(
    () => props.endpoint,
    () => {
        table.value = null;
        prepareUrl.value = "";
        canPrepare.value = false;
        void load();
    },
    { immediate: true },
);
onBeforeUnmount(() => controller?.abort());
</script>
<template>
    <div class="crm-flow">
        <div v-if="canPrepare && prepareUrl" class="crm-form-action">
            <Link :href="prepareUrl" class="crm-secondary">{{
                t("Prepare document")
            }}</Link>
        </div>
        <p v-if="busy" role="status">{{ t("Loading signature requests…") }}</p>
        <p v-if="error" class="crm-alert" role="alert">{{ error }}</p>
        <div v-if="error" class="crm-form-action">
            <button class="crm-secondary" :disabled="busy" @click="load()">
                {{ t("Try again") }}
            </button>
        </div>
        <DataTable
            v-if="table"
            :payload="table"
            :endpoint="endpoint"
            :title="t('Signature requests and completed agreements')"
            :load="load"
        />
    </div>
</template>
