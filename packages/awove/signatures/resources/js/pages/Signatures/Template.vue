<script setup lang="ts">
import { t } from "@/lib/i18n";
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import SignaturesNav from "../../components/SignaturesNav.vue";
import FieldPlacement from "../../components/FieldPlacement.vue";
import ReadinessNotice from "../../components/ReadinessNotice.vue";
import FormErrors from "../../components/FormErrors.vue";
import { fieldProblems } from "../../fields";
import {
    allowed,
    type Capabilities,
    type Identifier,
    type Role,
    type SourceOption,
    type TemplateSummary,
    type TemplateVersion,
} from "../../types";
const props = defineProps<{
    template: TemplateSummary;
    version: TemplateVersion;
    versions: { id: Identifier; version: number }[];
    can: Capabilities;
    sourceOptions: SourceOption[];
}>();
function editValues() {
    return {
        base_version_id: props.version.id,
        file: null as File | null,
        language: props.version.language,
        verification_policy: props.version.verification_policy,
        consent_text: props.version.consent_text,
        consent_version: props.version.consent_version ?? "1",
        document_type: props.version.document_type ?? "demo",
        retention_years: props.version.retention_years ?? 1,
        requires_specialist: props.version.requires_specialist ?? false,
        requires_timestamp: props.version.requires_timestamp ?? false,
        fields: props.version.fields.map((field) => ({ ...field })),
        roles: props.version.roles.map((role) => ({ ...role })),
    };
}
const form = useForm(editValues());
const action = useForm({
    version: props.version.version,
    archived: !props.template.archived_at,
});
watch(
    () => props.version.id,
    () => {
        form.defaults(editValues());
        form.reset();
        action.version = props.version.version;
        action.archived = !props.template.archived_at;
    },
);
const previewReady = ref(false);
const historical = computed(
    () =>
        props.version.version <
        Math.max(...props.versions.map((version) => version.version)),
);
const editable = computed(
    () =>
        allowed(props.can, "templates") &&
        !props.template.archived_at &&
        !historical.value,
);
const problems = computed(() =>
    fieldProblems(
        form.fields,
        form.roles.map((role) => role.key),
        props.version.pages.map((page) => page.page),
    ),
);
function addRole() {
    if (form.roles.length >= 8) return;
    let n = 1;
    while (form.roles.some((role) => role.key === `signer_${n}`)) n++;
    form.roles.push({
        key: `signer_${n}`,
        label: t("Signer {number}", { number: form.roles.length + 1 }),
        order: form.roles.length + 1,
    });
}
function removeRole(index: number) {
    form.roles.splice(index, 1);
    form.roles.forEach((role, i) => (role.order = i + 1));
}
function moveRole(index: number, direction: number) {
    const other = index + direction;
    if (other < 0 || other >= form.roles.length) return;
    [form.roles[index], form.roles[other]] = [
        form.roles[other],
        form.roles[index],
    ];
    form.roles.forEach((role, i) => (role.order = i + 1));
}
function save() {
    if (problems.value.length) return;
    form.post(`/signatures/templates/${props.template.id}/versions`, {
        forceFormData: true,
    });
}
function versionSelected(event: Event) {
    const id = (event.target as HTMLSelectElement).value;
    if (String(id) !== String(props.version.id))
        router.get(
            `/signatures/templates/${encodeURIComponent(String(props.template.id))}`,
            { version_id: id },
            { preserveState: false },
        );
}
function replaceFile(event: Event) {
    form.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}
</script>
<template>
    <Head :title="template.name" />
    <div class="crm-heading">
        <h1 dir="auto">{{ template.name }}</h1>
        <div class="crm-form-action">
            <Link
                v-if="allowed(can, 'prepare') && !template.archived_at"
                class="crm-button"
                :href="`/signatures/prepare?template_version_id=${version.id}`"
                >{{ t("Prepare document") }}</Link
            ><button
                v-if="allowed(can, 'templates')"
                type="button"
                class="crm-secondary"
                :disabled="action.processing"
                @click="
                    action.post(
                        `/signatures/templates/${template.id}/duplicate`,
                    )
                "
            >
                {{ t("Duplicate template") }}
            </button>
        </div>
    </div>
    <div class="crm-flow">
        <SignaturesNav active="templates" :can="can" />
        <p v-if="template.archived_at" class="crm-notice">
            {{
                t(
                    "Archived template. Existing requests and their evidence are retained.",
                )
            }}
        </p>
        <ReadinessNotice :issues="version.issues" />
        <p v-if="historical" class="crm-notice">
            {{
                t(
                    "Historical template versions are read-only. Select the latest version to make changes.",
                )
            }}
        </p>
        <FormErrors :errors="action.errors" />
        <div class="crm-card crm-flow">
            <div class="crm-form-grid">
                <label
                    ><span class="crm-field-label">{{
                        t("Template version")
                    }}</span
                    ><select :value="version.id" @change="versionSelected">
                        <option
                            v-for="item in versions"
                            :key="item.id"
                            :value="item.id"
                        >
                            {{
                                t("Version {version}", {
                                    version: item.version,
                                })
                            }}
                        </option>
                    </select></label
                >
                <p class="crm-muted">
                    {{
                        t(
                            "Saving creates a new immutable version. Existing signing requests are unchanged.",
                        )
                    }}
                </p>
            </div>
        </div>
        <form class="crm-flow" @submit.prevent="save">
            <FormErrors :errors="form.errors" />
            <section class="crm-card crm-flow">
                <h2>{{ t("Document settings") }}</h2>
                <div class="crm-form-grid">
                    <label
                        ><span class="crm-field-label">{{
                            t("Document language")
                        }}</span
                        ><select
                            v-model="form.language"
                            :disabled="!editable || form.processing"
                        >
                            <option value="he">{{ t("Hebrew") }}</option>
                            <option value="en">{{ t("English") }}</option>
                        </select></label
                    >
                    <label
                        ><span class="crm-field-label">{{
                            t("Recipient verification")
                        }}</span
                        ><select
                            v-model="form.verification_policy"
                            :disabled="!editable || form.processing"
                        >
                            <option value="sms">
                                {{ t("SMS verification") }}
                            </option>
                            <option value="email">
                                {{
                                    t(
                                        "Email verification — explicitly selected",
                                    )
                                }}
                            </option>
                        </select></label
                    >
                    <label
                        ><span class="crm-field-label">{{
                            t("Document type")
                        }}</span
                        ><select
                            v-model="form.document_type"
                            :disabled="!editable || form.processing"
                        >
                            <option value="demo">
                                {{ t("Synthetic demonstration") }}
                            </option>
                            <option value="general">
                                {{ t("General agreement") }}
                            </option>
                            <option value="brokerage">
                                {{ t("Brokerage agreement") }}
                            </option>
                            <option value="exclusivity">
                                {{ t("Exclusivity agreement") }}
                            </option>
                        </select></label
                    >
                    <label
                        ><span class="crm-field-label">{{
                            t("Retention (years)")
                        }}</span
                        ><input
                            v-model.number="form.retention_years"
                            type="number"
                            min="1"
                            max="100"
                            step="1"
                            required
                            :disabled="!editable || form.processing"
                    /></label>
                    <label
                        ><span class="crm-field-label">{{
                            t("Consent version")
                        }}</span
                        ><input
                            v-model="form.consent_version"
                            maxlength="80"
                            required
                            :disabled="!editable || form.processing"
                    /></label>
                    <label
                        ><span class="crm-field-label">{{
                            t("Signing consent wording")
                        }}</span
                        ><textarea
                            v-model="form.consent_text"
                            required
                            maxlength="10000"
                            rows="4"
                            dir="auto"
                            :disabled="!editable || form.processing"
                        />
                    </label>
                    <label class="crm-checkbox"
                        ><input
                            v-model="form.requires_specialist"
                            type="checkbox"
                            :disabled="!editable || form.processing"
                        />{{ t("Requires specialist signing") }}</label
                    >
                    <label class="crm-checkbox"
                        ><input
                            v-model="form.requires_timestamp"
                            type="checkbox"
                            :disabled="!editable || form.processing"
                        />{{
                            t("Requires an independent trusted timestamp")
                        }}</label
                    >
                </div>
                <p class="crm-muted">
                    {{
                        t(
                            "Requests cannot be sent while a required verification or signing provider is unavailable.",
                        )
                    }}
                </p>
                <details v-if="editable" class="crm-form-disclosure">
                    <summary>
                        {{ t("Replace the PDF for this new version") }}
                    </summary>
                    <label
                        ><span class="crm-field-label">{{
                            t("Replacement PDF")
                        }}</span
                        ><input
                            type="file"
                            accept="application/pdf,.pdf"
                            :disabled="form.processing"
                            @change="replaceFile"
                    /></label>
                    <p class="crm-muted">
                        {{
                            t(
                                "After replacing the PDF, review every field against the new pages before sending any request.",
                            )
                        }}
                    </p>
                </details>
            </section>
            <section class="crm-card crm-flow">
                <h2>{{ t("Recipient roles and signing order") }}</h2>
                <p class="crm-muted">
                    {{
                        t(
                            "Each role is assigned to one named person during preparation. Recipients sign in this order.",
                        )
                    }}
                </p>
                <div
                    v-for="(role, index) in form.roles"
                    :key="role.key"
                    class="signatures-role crm-flow"
                >
                    <label
                        ><span class="crm-field-label">{{
                            t("Role {number}", { number: index + 1 })
                        }}</span
                        ><input
                            v-model="role.label"
                            maxlength="80"
                            required
                            :disabled="!editable || form.processing"
                            dir="auto"
                    /></label>
                    <div v-if="editable" class="crm-form-action">
                        <button
                            type="button"
                            class="crm-secondary"
                            :disabled="index === 0 || form.processing"
                            @click="moveRole(index, -1)"
                        >
                            {{ t("Move earlier") }}</button
                        ><button
                            type="button"
                            class="crm-secondary"
                            :disabled="
                                index === form.roles.length - 1 ||
                                form.processing
                            "
                            @click="moveRole(index, 1)"
                        >
                            {{ t("Move later") }}</button
                        ><button
                            type="button"
                            class="crm-secondary"
                            :disabled="
                                form.roles.length === 1 || form.processing
                            "
                            @click="removeRole(index)"
                        >
                            {{ t("Remove role") }}
                        </button>
                    </div>
                </div>
                <div v-if="editable" class="crm-form-action">
                    <button
                        type="button"
                        class="crm-secondary"
                        :disabled="form.processing || form.roles.length >= 8"
                        @click="addRole"
                    >
                        {{ t("Add recipient role") }}
                    </button>
                </div>
            </section>
            <section class="crm-card crm-flow">
                <h2>{{ t("Place document fields") }}</h2>
                <FieldPlacement
                    :key="version.id"
                    @preview-ready="previewReady = $event"
                    v-model="form.fields"
                    :pages="version.pages"
                    :roles="form.roles as Role[]"
                    :source-options="sourceOptions"
                    :disabled="
                        !editable || form.processing || form.file !== null
                    "
                />
                <p v-if="form.file" class="crm-notice">
                    {{
                        t(
                            "Save the replacement PDF first, then adjust fields on its new preview.",
                        )
                    }}
                </p>
                <ul v-if="problems.length" class="crm-alert" role="alert">
                    <li v-for="problem in problems" :key="problem">
                        {{ t(problem) }}
                    </li>
                </ul>
                <div v-if="editable" class="crm-form-action">
                    <button
                        class="crm-button"
                        :disabled="
                            form.processing ||
                            problems.length > 0 ||
                            !previewReady
                        "
                    >
                        {{
                            t(
                                form.processing
                                    ? "Saving…"
                                    : "Save new template version",
                            )
                        }}
                    </button>
                </div>
            </section>
        </form>
        <section
            v-if="allowed(can, 'templates') && !template.archived_at"
            class="crm-card crm-flow"
        >
            <h2>{{ t("Archive template") }}</h2>
            <p class="crm-muted">
                {{
                    t(
                        "Archiving stops preparation of new requests from this template and retains existing documents.",
                    )
                }}
            </p>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    :disabled="action.processing"
                    @click="
                        action.post(
                            `/signatures/templates/${template.id}/archive`,
                        )
                    "
                >
                    {{ t("Archive template") }}
                </button>
            </div>
        </section>
    </div>
</template>
<style scoped>
.signatures-role {
    border-block-end: 1px solid var(--md-sys-color-outline-variant);
    padding-block-end: var(--crm-space-6);
}
</style>
