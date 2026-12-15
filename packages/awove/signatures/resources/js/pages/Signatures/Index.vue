<script setup lang="ts">
import { locale, t } from "@/lib/i18n";
import { Head, Link, useForm } from "@inertiajs/vue3";
import { ref } from "vue";
import DataTable from "../../../../../crm-core/resources/js/components/table/DataTable.vue";
import type { TablePayload } from "../../../../../crm-core/resources/js/components/table/types";
import SignaturesNav from "../../components/SignaturesNav.vue";
import ReadinessNotice from "../../components/ReadinessNotice.vue";
import FormErrors from "../../components/FormErrors.vue";
import {
    allowed,
    type Capabilities,
    type Readiness,
    type Role,
} from "../../types";
const props = withDefaults(
    defineProps<{
        mode?: "requests" | "templates";
        table: TablePayload;
        can: Capabilities;
        readiness?: Readiness;
        defaults?: { retention_years?: number };
    }>(),
    { mode: "requests" },
);
const showCreate = ref(false);
const form = useForm({
    name: "",
    language: locale.value,
    file: null as File | null,
    roles: [{ key: "signer", label: t("Signer"), order: 1 }] as Role[],
    verification_policy: "sms",
    consent_text: "",
    consent_version: "1",
    document_type: "demo",
    retention_years: props.defaults?.retention_years ?? 1,
    requires_specialist: false,
    requires_timestamp: false,
});
function file(event: Event) {
    form.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}
function create() {
    form.post("/signatures/templates", { forceFormData: true });
}
</script>
<template>
    <Head :title="t('Signatures')" />
    <div class="crm-heading">
        <h1>{{ t("Signatures") }}</h1>
        <div class="crm-form-action">
            <Link
                v-if="allowed(can, 'prepare')"
                class="crm-button"
                href="/signatures/prepare"
                >{{ t("Prepare document") }}</Link
            ><button
                v-if="mode === 'templates' && allowed(can, 'templates')"
                class="crm-secondary"
                @click="showCreate = !showCreate"
            >
                {{ t(showCreate ? "Close form" : "Upload template") }}
            </button>
        </div>
    </div>
    <div class="crm-flow">
        <SignaturesNav :active="mode" :can="can" />
        <ReadinessNotice :readiness="readiness" />
        <section
            v-if="showCreate && allowed(can, 'templates')"
            class="crm-card crm-flow"
        >
            <h2>{{ t("New document template") }}</h2>
            <p class="crm-muted">
                {{
                    t(
                        "Upload a PDF, then place fields on its pages. Sent requests keep their original template version.",
                    )
                }}
            </p>
            <form class="crm-form-grid" @submit.prevent="create">
                <FormErrors :errors="form.errors" />
                <label
                    ><span class="crm-field-label">{{
                        t("Template name")
                    }}</span
                    ><input
                        v-model="form.name"
                        required
                        maxlength="160"
                        dir="auto"
                /></label>
                <label
                    ><span class="crm-field-label">{{ t("PDF document") }}</span
                    ><input
                        type="file"
                        accept="application/pdf,.pdf"
                        required
                        @change="file"
                /></label>
                <label
                    ><span class="crm-field-label">{{
                        t("Document language")
                    }}</span
                    ><select v-model="form.language">
                        <option value="he">{{ t("Hebrew") }}</option>
                        <option value="en">{{ t("English") }}</option>
                    </select></label
                >
                <label
                    ><span class="crm-field-label">{{
                        t("Document type")
                    }}</span
                    ><select v-model="form.document_type">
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
                        t("Recipient verification")
                    }}</span
                    ><select v-model="form.verification_policy">
                        <option value="sms">{{ t("SMS verification") }}</option>
                        <option value="email">
                            {{ t("Email verification — explicitly selected") }}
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
                /></label>
                <label
                    ><span class="crm-field-label">{{
                        t("Consent version")
                    }}</span
                    ><input
                        v-model="form.consent_version"
                        required
                        maxlength="80"
                /></label>
                <label
                    ><span class="crm-field-label">{{
                        t("Signing consent wording")
                    }}</span
                    ><textarea
                        v-model="form.consent_text"
                        required
                        rows="4"
                        maxlength="10000"
                        dir="auto"
                    />
                </label>
                <p class="crm-muted">
                    {{
                        t(
                            form.verification_policy === "email"
                                ? "Email verification confirms access to a mailbox; it is not independent identity proof."
                                : "SMS verification requires a configured SMS provider. An unavailable provider will block sending.",
                        )
                    }}
                </p>
                <p v-if="form.document_type === 'demo'" class="crm-notice">
                    {{
                        t(
                            "Use synthetic documents and demonstration consent text for testing.",
                        )
                    }}
                </p>
                <p v-else class="crm-muted">
                    {{
                        t(
                            "Use the template, verification method and retention policy reviewed for this document type.",
                        )
                    }}
                </p>
                <label class="crm-checkbox"
                    ><input
                        v-model="form.requires_specialist"
                        type="checkbox"
                    />{{ t("Requires specialist signing") }}</label
                >
                <label class="crm-checkbox"
                    ><input
                        v-model="form.requires_timestamp"
                        type="checkbox"
                    />{{
                        t("Requires an independent trusted timestamp")
                    }}</label
                >
                <div class="crm-form-action">
                    <button class="crm-button" :disabled="form.processing">
                        {{
                            t(
                                form.processing
                                    ? "Uploading…"
                                    : "Upload and place fields",
                            )
                        }}
                    </button>
                </div>
                <p v-if="form.progress" role="status">
                    {{
                        t("Upload progress: {percent}%", {
                            percent: form.progress.percentage ?? 0,
                        })
                    }}
                </p>
            </form>
        </section>
        <DataTable
            :payload="table"
            :endpoint="
                mode === 'templates' ? '/signatures/templates' : '/signatures'
            "
            :title="
                t(
                    mode === 'templates'
                        ? 'Document templates'
                        : 'Signing requests',
                )
            "
        />
    </div>
</template>
