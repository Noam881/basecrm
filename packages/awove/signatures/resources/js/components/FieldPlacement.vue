<script setup lang="ts">
import { t } from "@/lib/i18n";
import { computed, nextTick, ref, watch } from "vue";
import {
    fieldLabels,
    localUrl,
    type DocumentPage,
    type FieldType,
    type Role,
    type SignatureField,
    type SourceOption,
} from "../types";
import { clamp, moveField, newField, placement } from "../fields";
const props = withDefaults(
    defineProps<{
        modelValue: SignatureField[];
        pages: DocumentPage[];
        roles: Role[];
        sourceOptions: SourceOption[];
        disabled?: boolean;
    }>(),
    { disabled: false },
);
const emit = defineEmits<{
    "update:modelValue": [SignatureField[]];
    "preview-ready": [boolean];
}>();
const selectedKey = ref<string | null>(null);
const labelControl = ref<HTMLInputElement | null>(null);
const placing = ref<FieldType | null>(null);
const failedPages = ref<number[]>([]);
const loadedPages = ref<number[]>([]);
watch(
    [loadedPages, failedPages],
    () =>
        emit(
            "preview-ready",
            props.pages.length > 0 &&
                !failedPages.value.length &&
                props.pages.every((page) =>
                    loadedPages.value.includes(page.page),
                ),
        ),
    { deep: true, immediate: true },
);
const selected = computed(
    () =>
        props.modelValue.find((field) => field.key === selectedKey.value) ??
        null,
);
const types = Object.keys(fieldLabels) as FieldType[];
let drag: {
    key: string;
    pointer: number;
    x: number;
    y: number;
    original: SignatureField;
    element: HTMLElement;
} | null = null;
function update(field: SignatureField) {
    emit(
        "update:modelValue",
        props.modelValue.map((current) =>
            current.key === selectedKey.value ? field : current,
        ),
    );
    selectedKey.value = field.key;
}
function patch(patch: Partial<SignatureField>) {
    if (selected.value && !props.disabled)
        update({ ...selected.value, ...patch });
}
function coordinate(key: "x" | "y" | "width" | "height", event: Event) {
    const value = Number((event.target as HTMLInputElement).value);
    if (selected.value && Number.isFinite(value))
        update(placement({ ...selected.value, [key]: value / 100 }));
}
function setType(event: Event) {
    if (!selected.value) return;
    const type = (event.target as HTMLSelectElement).value as FieldType;
    patch({
        type,
        ...(["signature", "initials"].includes(type)
            ? {
                  source: "recipient",
                  role: selected.value.role ?? props.roles[0]?.key ?? null,
              }
            : {}),
    });
}
function setSource(event: Event) {
    const source = (event.target as HTMLSelectElement).value;
    patch({
        source,
        role:
            source === "recipient"
                ? (selected.value?.role ?? props.roles[0]?.key ?? null)
                : null,
    });
}
function add(event: MouseEvent, page: DocumentPage) {
    if (
        props.disabled ||
        !placing.value ||
        failedPages.value.includes(page.page)
    )
        return;
    const bounds = (event.currentTarget as HTMLElement).getBoundingClientRect();
    if (bounds.width <= 0 || bounds.height <= 0) return;
    appendField(
        page,
        (event.clientX - bounds.left) / bounds.width,
        (event.clientY - bounds.top) / bounds.height,
    );
}
function appendField(page: DocumentPage, x: number, y: number) {
    if (
        !placing.value ||
        props.disabled ||
        !loadedPages.value.includes(page.page) ||
        failedPages.value.includes(page.page) ||
        props.modelValue.length >= 80
    )
        return;
    let index = 1;
    while (props.modelValue.some((field) => field.key === `field_${index}`))
        index++;
    const field = newField(
        placing.value,
        `field_${index}`,
        page.page,
        x,
        y,
        props.roles[0]?.key ?? null,
        t(fieldLabels[placing.value]),
    );
    emit("update:modelValue", [...props.modelValue, field]);
    selectedKey.value = field.key;
    placing.value = null;
    void nextTick(() => labelControl.value?.focus());
}
function remove() {
    if (selected.value && !props.disabled) {
        emit(
            "update:modelValue",
            props.modelValue.filter((field) => field.key !== selectedKey.value),
        );
        selectedKey.value = null;
    }
}
function start(event: PointerEvent, field: SignatureField) {
    selectedKey.value = field.key;
    if (props.disabled || event.button !== 0) return;
    const element = event.currentTarget as HTMLElement;
    const page = element.parentElement;
    if (!page) return;
    event.preventDefault();
    element.setPointerCapture(event.pointerId);
    drag = {
        key: field.key,
        pointer: event.pointerId,
        x: event.clientX,
        y: event.clientY,
        original: { ...field },
        element: page,
    };
}
function move(event: PointerEvent) {
    if (!drag || drag.pointer !== event.pointerId || props.disabled) return;
    const bounds = drag.element.getBoundingClientRect();
    if (bounds.width <= 0 || bounds.height <= 0) return;
    const field = moveField(
        drag.original,
        (event.clientX - drag.x) / bounds.width,
        (event.clientY - drag.y) / bounds.height,
    );
    emit(
        "update:modelValue",
        props.modelValue.map((current) =>
            current.key === drag?.key ? field : current,
        ),
    );
}
function stop(event: PointerEvent) {
    if (drag?.pointer === event.pointerId) drag = null;
}
function keyboard(event: KeyboardEvent, field: SignatureField) {
    selectedKey.value = field.key;
    if (["Enter", " "].includes(event.key)) event.preventDefault();
    if (props.disabled) return;
    const directions: Record<string, [number, number]> = {
        ArrowLeft: [-1, 0],
        ArrowRight: [1, 0],
        ArrowUp: [0, -1],
        ArrowDown: [0, 1],
    };
    const direction = directions[event.key];
    if (direction) {
        event.preventDefault();
        const step = event.shiftKey ? 0.02 : 0.005;
        update(moveField(field, direction[0] * step, direction[1] * step));
    }
    if (event.key === "Delete" || event.key === "Backspace") {
        event.preventDefault();
        remove();
    }
}
function display(field: SignatureField) {
    return {
        left: `${field.x * 100}%`,
        top: `${field.y * 100}%`,
        width: `${field.width * 100}%`,
        height: `${field.height * 100}%`,
    };
}
</script>
<template>
    <div class="signatures-editor crm-flow">
        <div class="crm-form-action" :aria-label="t('Add document field')">
            <button
                v-for="type in types"
                :key="type"
                type="button"
                :class="placing === type ? 'crm-button' : 'crm-secondary'"
                :aria-pressed="placing === type"
                :disabled="disabled || !pages.length || modelValue.length >= 80"
                @click="placing = placing === type ? null : type"
            >
                {{ t(fieldLabels[type]) }}
            </button>
        </div>
        <p class="crm-muted">
            {{
                t(
                    "Choose a field type, then select its position on a page. Drag fields to move them, or use arrow keys when a field is focused.",
                )
            }}
        </p>
        <p class="crm-muted">
            {{
                t(
                    "Recipient text, date and checkbox fields are confirmations assigned to that signer. Set shared commercial terms from the sender or CRM before sending.",
                )
            }}
        </p>
        <div class="signatures-editor-layout">
            <div class="signatures-editor-pages">
                <p v-if="!pages.length" class="crm-notice">
                    {{ t("Upload a supported PDF to place fields.") }}
                </p>
                <figure
                    v-for="page in pages"
                    :key="page.page"
                    class="signatures-editor-page-wrap"
                >
                    <figcaption class="crm-muted">
                        {{ t("Page {page}", { page: page.page }) }}
                    </figcaption>
                    <div v-if="placing" class="crm-form-action">
                        <button
                            type="button"
                            class="crm-secondary"
                            :disabled="
                                disabled ||
                                !loadedPages.includes(page.page) ||
                                failedPages.includes(page.page)
                            "
                            @click="appendField(page, 0.2, 0.2)"
                        >
                            {{
                                t("Place field on page {page}", {
                                    page: page.page,
                                })
                            }}
                        </button>
                    </div>
                    <div
                        class="signatures-editor-page"
                        dir="ltr"
                        :class="{
                            'signatures-editor-placing': placing && !disabled,
                        }"
                        :style="{
                            aspectRatio: `${page.width} / ${page.height}`,
                        }"
                        @click="add($event, page)"
                    >
                        <img
                            v-if="
                                localUrl(page.image_url) &&
                                !failedPages.includes(page.page)
                            "
                            :src="localUrl(page.image_url)"
                            :alt="
                                t('Document page {page}', { page: page.page })
                            "
                            draggable="false"
                            @error="failedPages.push(page.page)"
                            @load="loadedPages.push(page.page)"
                        />
                        <p v-else class="crm-alert" role="alert">
                            {{
                                t(
                                    "This page preview could not be loaded. Save no field changes until it is available.",
                                )
                            }}
                        </p>
                        <div
                            v-for="field in modelValue.filter(
                                (field) => field.page === page.page,
                            )"
                            :key="field.key"
                            class="signatures-field"
                            :class="{
                                'signatures-field-selected':
                                    selectedKey === field.key,
                            }"
                            :style="display(field)"
                            role="button"
                            tabindex="0"
                            :aria-label="
                                t('Select field {label}', {
                                    label: field.label,
                                })
                            "
                            :aria-pressed="selectedKey === field.key"
                            @click.stop="selectedKey = field.key"
                            @pointerdown.stop="start($event, field)"
                            @pointermove="move"
                            @pointerup="stop"
                            @pointercancel="stop"
                            @keydown="keyboard($event, field)"
                        >
                            <bdi dir="auto">{{
                                field.label || t(fieldLabels[field.type])
                            }}</bdi
                            ><span v-if="field.required" aria-hidden="true">
                                *</span
                            >
                        </div>
                    </div>
                </figure>
            </div>
            <aside
                class="crm-card crm-flow signatures-field-properties"
                :aria-label="t('Field properties')"
            >
                <h3>{{ t("Field properties") }}</h3>
                <template v-if="selected">
                    <label
                        ><span class="crm-field-label">{{
                            t("Field label")
                        }}</span
                        ><input
                            ref="labelControl"
                            :value="selected.label"
                            maxlength="120"
                            :disabled="disabled"
                            @input="
                                patch({
                                    label: ($event.target as HTMLInputElement)
                                        .value,
                                })
                            "
                    /></label>
                    <label
                        ><span class="crm-field-label">{{
                            t("Field key")
                        }}</span
                        ><input
                            :value="selected.key"
                            maxlength="60"
                            dir="ltr"
                            pattern="[a-z][a-z0-9_]*"
                            :disabled="disabled"
                            @input="
                                patch({
                                    key: ($event.target as HTMLInputElement)
                                        .value,
                                })
                            "
                    /></label>
                    <label
                        ><span class="crm-field-label">{{
                            t("Field type")
                        }}</span
                        ><select
                            :value="selected.type"
                            :disabled="disabled"
                            @change="setType"
                        >
                            <option
                                v-for="type in types"
                                :key="type"
                                :value="type"
                            >
                                {{ t(fieldLabels[type]) }}
                            </option>
                        </select></label
                    >
                    <label
                        ><span class="crm-field-label">{{
                            t("Completed from")
                        }}</span
                        ><select
                            :value="selected.source"
                            :disabled="disabled"
                            @change="setSource"
                        >
                            <option value="recipient">
                                {{ t("Recipient completes") }}
                            </option>
                            <template
                                v-if="
                                    !['signature', 'initials'].includes(
                                        selected.type,
                                    )
                                "
                                ><option value="sender">
                                    {{ t("Sender enters before sending") }}
                                </option>
                                <option
                                    v-for="option in sourceOptions.filter(
                                        (option) =>
                                            !['sender', 'recipient'].includes(
                                                option.key,
                                            ),
                                    )"
                                    :key="option.key"
                                    :value="option.key"
                                >
                                    {{ t(option.label) }}
                                </option></template
                            >
                        </select></label
                    >
                    <label v-if="selected.source === 'recipient'"
                        ><span class="crm-field-label">{{
                            t("Recipient role")
                        }}</span
                        ><select
                            :value="selected.role ?? ''"
                            :disabled="disabled"
                            @change="
                                patch({
                                    role:
                                        ($event.target as HTMLSelectElement)
                                            .value || null,
                                })
                            "
                        >
                            <option value="">{{ t("Choose a role") }}</option>
                            <option
                                v-for="role in roles"
                                :key="role.key"
                                :value="role.key"
                            >
                                {{ role.label }}
                            </option>
                        </select></label
                    >
                    <label class="crm-checkbox"
                        ><input
                            type="checkbox"
                            :checked="selected.required"
                            :disabled="disabled"
                            @change="
                                patch({
                                    required: (
                                        $event.target as HTMLInputElement
                                    ).checked,
                                })
                            "
                        />{{ t("Required field") }}</label
                    >
                    <div class="crm-form-grid">
                        <label
                            v-for="coordinateKey in [
                                'x',
                                'y',
                                'width',
                                'height',
                            ] as const"
                            :key="coordinateKey"
                            ><span class="crm-field-label">{{
                                t(
                                    {
                                        x: "Left (%)",
                                        y: "Top (%)",
                                        width: "Width (%)",
                                        height: "Height (%)",
                                    }[coordinateKey],
                                )
                            }}</span
                            ><input
                                type="number"
                                min="0"
                                max="100"
                                step="any"
                                :value="
                                    Number(
                                        (selected[coordinateKey] * 100).toFixed(
                                            2,
                                        ),
                                    )
                                "
                                :disabled="disabled"
                                @input="coordinate(coordinateKey, $event)"
                        /></label>
                        <label
                            ><span class="crm-field-label">{{
                                t("Font size (pt)")
                            }}</span
                            ><input
                                type="number"
                                min="8"
                                max="32"
                                step="1"
                                :value="selected.font_size"
                                :disabled="disabled"
                                @input="
                                    patch({
                                        font_size: Math.round(
                                            clamp(
                                                Number(
                                                    (
                                                        $event.target as HTMLInputElement
                                                    ).value,
                                                ),
                                                8,
                                                32,
                                            ),
                                        ),
                                    })
                                "
                        /></label>
                    </div>
                    <div class="crm-form-action">
                        <button
                            type="button"
                            class="crm-secondary"
                            :disabled="disabled"
                            @click="remove"
                        >
                            {{ t("Remove field") }}
                        </button>
                    </div>
                </template>
                <p v-else class="crm-muted">
                    {{
                        t(
                            "Select a placed field to adjust its label, assignment and size.",
                        )
                    }}
                </p>
            </aside>
        </div>
        <div v-if="modelValue.length" class="crm-flow">
            <h3>{{ t("Placed fields") }}</h3>
            <div class="crm-form-action">
                <button
                    v-for="field in modelValue"
                    :key="field.key"
                    type="button"
                    :class="
                        selectedKey === field.key
                            ? 'crm-button'
                            : 'crm-secondary'
                    "
                    @click="selectedKey = field.key"
                >
                    {{ field.label }} ·
                    {{ t("Page {page}", { page: field.page }) }}
                </button>
            </div>
        </div>
    </div>
</template>
<style scoped>
.signatures-editor-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.8fr) minmax(16rem, 1fr);
    align-items: start;
    gap: var(--crm-space-6);
}
.signatures-editor-pages {
    display: grid;
    min-width: 0;
    gap: var(--crm-space-6);
}
.signatures-editor-page-wrap {
    margin: 0;
    min-width: 0;
}
.signatures-editor-page-wrap figcaption {
    margin-block-end: var(--crm-space-2);
}
.signatures-editor-page {
    position: relative;
    width: 100%;
    overflow: hidden;
    border: 1px solid var(--md-sys-color-outline-variant);
    background: var(--md-sys-color-surface);
    touch-action: pan-y;
}
.signatures-editor-page img {
    display: block;
    width: 100%;
    height: auto;
    user-select: none;
}
.signatures-editor-page > p {
    padding: var(--crm-space-6);
}
.signatures-editor-placing {
    cursor: crosshair;
}
.signatures-field {
    position: absolute;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border: 1px dashed var(--md-sys-color-outline);
    color: var(--md-sys-color-on-surface);
    background: color-mix(
        in srgb,
        var(--md-sys-color-surface) 85%,
        transparent
    );
    font-size: 12px;
    line-height: 1.2;
    text-align: center;
    cursor: grab;
    touch-action: none;
    user-select: none;
}
.signatures-field-selected {
    border: 2px solid var(--crm-accent);
    outline: 1px solid var(--md-sys-color-on-surface);
    outline-offset: -3px;
}
.signatures-field-properties {
    position: sticky;
    top: var(--crm-space-4);
    min-width: 0;
}
@media (max-width: 60rem) {
    .signatures-editor-layout {
        grid-template-columns: minmax(0, 1fr);
    }
    .signatures-field-properties {
        position: static;
    }
}
</style>
