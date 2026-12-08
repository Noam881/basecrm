<script setup lang="ts">
import { t } from "@/lib/i18n";
import { computed, onBeforeUnmount, ref, useId, watch } from "vue";
import type { Identifier, IdentityOption } from "../types";
const props = defineProps<{
    type: "contacts" | "companies";
    modelValue: Identifier | null;
    initial?: IdentityOption | null;
    disabled?: boolean;
}>();
const emit = defineEmits<{
    "update:modelValue": [Identifier | null];
    selected: [IdentityOption | null];
}>();
const id = useId();
const search = ref("");
const options = ref<IdentityOption[]>([]);
const retained = ref<IdentityOption | null>(props.initial ?? null);
const busy = ref(false);
const error = ref("");
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
const choices = computed(() =>
    retained.value &&
    !options.value.some((o) => String(o.id) === String(retained.value?.id))
        ? [retained.value, ...options.value]
        : options.value,
);
const selected = computed({
    get: () => (props.modelValue == null ? "" : String(props.modelValue)),
    set: (value: string) => {
        const option =
            choices.value.find((o) => String(o.id) === value) ?? null;
        retained.value = option;
        emit("update:modelValue", option?.id ?? null);
        emit("selected", option);
    },
});
function validOption(value: unknown): value is IdentityOption {
    if (!value || typeof value !== "object") return false;
    const o = value as IdentityOption;
    return (
        ((typeof o.id === "number" && Number.isSafeInteger(o.id) && o.id > 0) ||
            (typeof o.id === "string" && /^[1-9]\d*$/.test(o.id))) &&
        typeof o.name === "string" &&
        o.name.length <= 500
    );
}
async function load() {
    controller?.abort();
    const active = new AbortController();
    controller = active;
    busy.value = true;
    error.value = "";
    try {
        const query = new URLSearchParams({
            type: props.type,
            q: search.value.trim(),
        });
        const response = await fetch(`/signatures/identities?${query}`, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
            cache: "no-store",
            signal: active.signal,
        });
        if (!response.ok) throw new Error();
        const result = (await response.json()) as { options?: unknown };
        if (
            !Array.isArray(result.options) ||
            !result.options.every(validOption)
        )
            throw new Error();
        if (controller === active) options.value = result.options;
    } catch {
        if (!active.signal.aborted && controller === active)
            error.value = t(
                "Customer options could not be loaded. Please try again.",
            );
    } finally {
        if (controller === active) {
            controller = undefined;
            busy.value = false;
        }
    }
}
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(load, 250);
});
watch(
    () => props.type,
    () => {
        search.value = "";
        options.value = [];
        retained.value = props.initial ?? null;
        void load();
    },
    { immediate: true },
);
watch(
    () => props.initial,
    (option) => {
        if (option) retained.value = option;
    },
);
onBeforeUnmount(() => {
    controller?.abort();
    clearTimeout(timer);
});
</script>
<template>
    <div class="crm-flow">
        <label :for="`${id}-search`"
            ><span class="crm-field-label">{{
                t(type === "contacts" ? "Search contacts" : "Search companies")
            }}</span
            ><input
                :id="`${id}-search`"
                v-model="search"
                type="search"
                maxlength="100"
                :disabled="disabled"
                :aria-describedby="`${id}-status`"
        /></label>
        <label :for="`${id}-select`"
            ><span class="crm-field-label">{{
                t(type === "contacts" ? "Contact" : "Company")
            }}</span
            ><select
                :id="`${id}-select`"
                v-model="selected"
                :disabled="disabled"
            >
                <option value="">
                    {{
                        t(
                            type === "contacts"
                                ? "No contact selected"
                                : "No company selected",
                        )
                    }}
                </option>
                <option
                    v-for="option in choices"
                    :key="option.id"
                    :value="String(option.id)"
                    dir="auto"
                >
                    {{ option.name }}
                </option>
            </select></label
        >
        <small :id="`${id}-status`" role="status">{{
            busy
                ? t("Loading…")
                : t("Search by name to find an existing customer.")
        }}</small>
        <p v-if="error" class="crm-alert" role="alert">{{ error }}</p>
        <div v-if="error" class="crm-form-action">
            <button
                type="button"
                class="crm-secondary"
                :disabled="busy"
                @click="load"
            >
                {{ t("Try again") }}
            </button>
        </div>
    </div>
</template>
