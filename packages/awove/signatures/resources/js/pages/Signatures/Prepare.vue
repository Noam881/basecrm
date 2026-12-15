<script setup lang="ts">
import { t } from "@/lib/i18n";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import SignaturesNav from "../../components/SignaturesNav.vue";
import IdentitySelect from "../../components/IdentitySelect.vue";
import DocumentPages from "../../components/DocumentPages.vue";
import ReadinessNotice from "../../components/ReadinessNotice.vue";
import FormErrors from "../../components/FormErrors.vue";
import {
    allowed,
    when,
    type Capabilities,
    type FieldValue,
    type ExplanationRecord,
    type Identifier,
    type IdentityOption,
    type Readiness,
    type RecipientInput,
    type TemplateVersion,
} from "../../types";
interface Choice {
    id: Identifier;
    label?: string;
    name?: string;
    version?: number;
}
const props = defineProps<{
    versions: Choice[];
    selectedVersion?: TemplateVersion | null;
    draft?: {
        id: Identifier;
        version: number;
        title: string;
        expires_at: string;
        values: Record<string, FieldValue>;
        recipients: RecipientInput[];
        explanation?: ExplanationRecord | null;
    } | null;
    contact?: IdentityOption | null;
    company?: IdentityOption | null;
    contacts?: IdentityOption[];
    companies?: IdentityOption[];
    lead?: { id: Identifier; title: string } | null;
    can: Capabilities;
    readiness?: Readiness;
    defaults?: { invitation_days?: number };
}>();
const zone = (usePage().props.brand as { timezone?: string } | undefined)
    ?.timezone;
const deviceZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const withExplanation = ref(Boolean(props.draft?.explanation));
function deviceDateTime(value?: string) {
    if (!value) return "";
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? ""
        : new Date(date.getTime() - date.getTimezoneOffset() * 60000)
              .toISOString()
              .slice(0, 16);
}
const explanation = ref({
    performed_at: deviceDateTime(props.draft?.explanation?.performed_at),
    method: props.draft?.explanation?.method ?? "",
    language: props.draft?.explanation?.language ?? "",
    summary: props.draft?.explanation?.summary ?? "",
});
const basis = Date.now();
const durationDays = ref(
    props.draft
        ? Math.max(
              1,
              Math.min(
                  90,
                  Math.ceil(
                      (Date.parse(props.draft.expires_at) - basis) / 86400000,
                  ),
              ),
          )
        : (props.defaults?.invitation_days ?? 7),
);
const expiry = () =>
    new Date(basis + durationDays.value * 86400000)
        .toISOString()
        .replace(/\.\d{3}Z$/, "+00:00");
const contact = ref<IdentityOption | null>(props.contact ?? null);
const company = ref<IdentityOption | null>(props.company ?? null);
const roles = computed(() =>
    [...(props.selectedVersion?.roles ?? [])].sort((a, b) => a.order - b.order),
);
const senderFields = computed(
    () =>
        props.selectedVersion?.fields.filter(
            (field) => field.source === "sender",
        ) ?? [],
);
const crmFields = computed(
    () =>
        props.selectedVersion?.fields.filter(
            (field) => !["sender", "recipient"].includes(field.source),
        ) ?? [],
);
const initialValues = Object.fromEntries(
    senderFields.value.map((field) => [
        field.key,
        props.draft?.values[field.key] ?? "",
    ]),
) as Record<string, FieldValue>;
const form = useForm({
    draft_id: props.draft?.id ?? (null as Identifier | null),
    version: props.draft?.version ?? (null as number | null),
    template_version_id:
        props.selectedVersion?.id ?? (null as Identifier | null),
    title: props.draft?.title ?? "",
    contact_id: contact.value?.id ?? (null as Identifier | null),
    company_id: company.value?.id ?? (null as Identifier | null),
    lead_id: props.lead?.id ?? (null as Identifier | null),
    expires_at: props.draft?.expires_at ?? expiry(),
    values: initialValues,
    recipients: roles.value.map((role) => ({
        role: role.key,
        name:
            props.draft?.recipients.find(
                (recipient) => recipient.role === role.key,
            )?.name ?? "",
        email:
            props.draft?.recipients.find(
                (recipient) => recipient.role === role.key,
            )?.email ?? "",
        phone:
            props.draft?.recipients.find(
                (recipient) => recipient.role === role.key,
            )?.phone ?? "",
        capacity:
            props.draft?.recipients.find(
                (recipient) => recipient.role === role.key,
            )?.capacity ?? "",
    })) as RecipientInput[],
});
watch(durationDays, () => {
    if (
        Number.isFinite(durationDays.value) &&
        durationDays.value >= 1 &&
        durationDays.value <= 90
    )
        form.expires_at = expiry();
});
const repeatedDestinations = computed(() => {
    const emails = form.recipients
        .map((recipient) => recipient.email.trim().toLowerCase())
        .filter(Boolean);
    const phones = form.recipients
        .map((recipient) => recipient.phone.trim())
        .filter(Boolean);
    return (
        new Set(emails).size !== emails.length ||
        (props.selectedVersion?.verification_policy === "sms" &&
            new Set(phones).size !== phones.length)
    );
});
function chooseVersion(event: Event) {
    const id = (event.target as HTMLSelectElement).value;
    if (!id) return;
    router.get(
        "/signatures/prepare",
        {
            template_version_id: id,
            ...(form.draft_id ? { draft_id: form.draft_id } : {}),
            ...(form.contact_id ? { contact_id: form.contact_id } : {}),
            ...(form.company_id ? { company_id: form.company_id } : {}),
            ...(form.lead_id ? { lead_id: form.lead_id } : {}),
        },
        { preserveState: false },
    );
}
function useContact(index: number) {
    if (contact.value)
        Object.assign(form.recipients[index], {
            name: contact.value.name,
            email: contact.value.email ?? "",
            phone: contact.value.phone ?? "",
        });
}
function mappedValue(source: string, key: string): string {
    const explicit = props.selectedVersion?.prefill_values?.[key];
    const [entity, property] = source.split(".");
    const identity =
        entity === "contact"
            ? contact.value
            : entity === "company"
              ? company.value
              : null;
    if (entity === "lead" && property === "title" && props.lead)
        return props.lead.title;
    if (
        identity &&
        ["name", "email", "phone", "registration_number"].includes(property)
    )
        return String(identity[property as keyof IdentityOption] ?? "");
    if (entity === "lead" && explicit != null) return String(explicit);
    return t("Resolved from CRM when the draft is created.");
}
function create() {
    form.transform(({ draft_id, version, ...data }) => {
        const payload = {
            ...data,
            ...(withExplanation.value
                ? {
                      explanation: {
                          ...explanation.value,
                          performed_at: new Date(
                              explanation.value.performed_at,
                          ).toISOString(),
                      },
                  }
                : {}),
        };
        return draft_id ? { ...payload, draft_id, version } : payload;
    }).post("/signatures/requests");
}
</script>
<template>
    <Head :title="t(draft ? 'Edit draft' : 'Prepare document')" />
    <div class="crm-heading">
        <h1>{{ t(draft ? "Edit draft" : "Prepare document") }}</h1>
    </div>
    <div class="crm-flow">
        <SignaturesNav active="prepare" :can="can" />
        <ReadinessNotice
            :readiness="readiness"
            :issues="selectedVersion?.issues"
        />
        <p v-if="!allowed(can, 'prepare')" class="crm-alert" role="alert">
            {{ t("You do not have permission to prepare signing requests.") }}
        </p>
        <form v-else class="crm-flow" @submit.prevent="create">
            <FormErrors :errors="form.errors" />
            <section class="crm-card crm-flow">
                <h2>{{ t("Choose the document and customer") }}</h2>
                <div class="crm-form-grid">
                    <label
                        ><span class="crm-field-label">{{
                            t("Template version")
                        }}</span
                        ><select
                            :value="selectedVersion?.id ?? ''"
                            required
                            :disabled="form.processing"
                            @change="chooseVersion"
                        >
                            <option value="">
                                {{ t("Choose a template version") }}
                            </option>
                            <option
                                v-for="version in versions"
                                :key="version.id"
                                :value="version.id"
                            >
                                {{
                                    version.label ??
                                    version.name ??
                                    t("Version {version}", {
                                        version: version.version ?? version.id,
                                    })
                                }}
                            </option>
                        </select></label
                    >
                    <label
                        ><span class="crm-field-label">{{
                            t("Request title (optional)")
                        }}</span
                        ><input
                            v-model="form.title"
                            maxlength="160"
                            dir="auto"
                            :disabled="form.processing"
                    /></label>
                    <IdentitySelect
                        v-model="form.contact_id"
                        type="contacts"
                        :initial="contact"
                        :disabled="form.processing"
                        @selected="contact = $event"
                    />
                    <IdentitySelect
                        v-model="form.company_id"
                        type="companies"
                        :initial="company"
                        :disabled="form.processing"
                        @selected="company = $event"
                    />
                    <label
                        ><span class="crm-field-label">{{
                            t("Invitation valid for (days)")
                        }}</span
                        ><input
                            v-model.number="durationDays"
                            type="number"
                            min="1"
                            max="90"
                            step="1"
                            required
                            :disabled="form.processing"
                        /><small>{{
                            t("Expires {date}", {
                                date: when(form.expires_at, zone),
                            })
                        }}</small></label
                    >
                </div>
                <p v-if="lead" class="crm-muted">
                    {{ t("Related lead") }}: <bdi>{{ lead.title }}</bdi>
                </p>
                <p v-if="!versions.length" class="crm-notice">
                    {{ t("No template versions are available.") }}
                    <Link
                        v-if="allowed(can, 'templates')"
                        href="/signatures/templates"
                        >{{ t("Upload template") }}</Link
                    >
                </p>
            </section>
            <template v-if="selectedVersion">
                <section v-if="crmFields.length" class="crm-card crm-flow">
                    <h2>{{ t("CRM field mapping") }}</h2>
                    <p class="crm-muted">
                        {{
                            t(
                                "These fields use the selected CRM records. Review the resolved document before sending.",
                            )
                        }}
                    </p>
                    <dl class="crm-detail-grid">
                        <div
                            v-for="field in crmFields"
                            :key="field.key"
                            class="crm-detail-item"
                        >
                            <dt>{{ field.label }}</dt>
                            <dd dir="auto">
                                {{
                                    mappedValue(field.source, field.key) ||
                                    t("Not recorded")
                                }}
                            </dd>
                        </div>
                    </dl>
                </section>
                <section v-if="senderFields.length" class="crm-card crm-flow">
                    <h2>{{ t("Complete document details") }}</h2>
                    <p class="crm-muted">
                        {{
                            t(
                                "Set shared document details before sending. Later signers cannot change these terms.",
                            )
                        }}
                    </p>
                    <div class="crm-form-grid">
                        <label v-for="field in senderFields" :key="field.key"
                            ><span class="crm-field-label"
                                >{{ field.label
                                }}{{ field.required ? " *" : "" }}</span
                            ><textarea
                                v-if="field.type === 'multiline'"
                                v-model="form.values[field.key] as string"
                                :required="field.required"
                                maxlength="2000"
                                rows="3"
                                :disabled="form.processing"
                                dir="auto" /><select
                                v-else-if="field.type === 'checkbox'"
                                v-model="form.values[field.key]"
                                :required="field.required"
                                :disabled="form.processing"
                            >
                                <option value="">
                                    {{ t("Not recorded") }}
                                </option>
                                <option :value="true">{{ t("Yes") }}</option>
                                <option v-if="!field.required" :value="false">
                                    {{ t("No") }}
                                </option></select
                            ><input
                                v-else
                                v-model="form.values[field.key] as string"
                                :type="field.type === 'date' ? 'date' : 'text'"
                                :required="field.required"
                                maxlength="240"
                                :disabled="form.processing"
                                dir="auto"
                        /></label>
                    </div>
                </section>
                <section class="crm-card crm-flow">
                    <h2>{{ t("Assign named signers") }}</h2>
                    <p class="crm-muted">
                        {{
                            t(
                                "Each person verifies and signs independently, in the order shown.",
                            )
                        }}
                    </p>
                    <p class="crm-notice">
                        {{
                            t(
                                selectedVersion.verification_policy === "sms"
                                    ? "This template requires SMS verification for every signer."
                                    : "This template explicitly uses email verification for every signer.",
                            )
                        }}
                    </p>
                    <p v-if="repeatedDestinations" class="crm-notice">
                        {{
                            t(
                                "Shared destinations need a supported independent verification arrangement. Review each signer carefully; the server will reject unsupported combinations.",
                            )
                        }}
                    </p>
                    <section
                        v-for="(recipient, index) in form.recipients"
                        :key="recipient.role"
                        class="crm-flow signatures-recipient"
                    >
                        <h3>
                            {{ index + 1 }}.
                            <bdi>{{
                                roles.find(
                                    (role) => role.key === recipient.role,
                                )?.label ?? recipient.role
                            }}</bdi>
                        </h3>
                        <div class="crm-form-grid">
                            <label
                                ><span class="crm-field-label">{{
                                    t("Full name")
                                }}</span
                                ><input
                                    v-model="recipient.name"
                                    required
                                    maxlength="120"
                                    :disabled="form.processing"
                                    dir="auto"
                            /></label>
                            <label
                                ><span class="crm-field-label">{{
                                    t("Email")
                                }}</span
                                ><input
                                    v-model="recipient.email"
                                    type="email"
                                    dir="ltr"
                                    required
                                    maxlength="254"
                                    :disabled="form.processing"
                            /></label>
                            <label
                                ><span class="crm-field-label">{{
                                    t("Verification phone")
                                }}</span
                                ><input
                                    v-model="recipient.phone"
                                    type="tel"
                                    dir="ltr"
                                    :required="
                                        selectedVersion.verification_policy ===
                                        'sms'
                                    "
                                    maxlength="16"
                                    :disabled="form.processing"
                                /><small>{{
                                    t("Include the international country code.")
                                }}</small></label
                            >
                            <label
                                ><span class="crm-field-label">{{
                                    t("Asserted signing capacity")
                                }}</span
                                ><input
                                    v-model="recipient.capacity"
                                    required
                                    maxlength="160"
                                    :disabled="form.processing"
                                    dir="auto"
                                /><small>{{
                                    t(
                                        "Record the stated capacity. This does not independently verify authority to sign.",
                                    )
                                }}</small></label
                            >
                        </div>
                        <div v-if="contact" class="crm-form-action">
                            <button
                                type="button"
                                class="crm-secondary"
                                :disabled="form.processing"
                                @click="useContact(index)"
                            >
                                {{ t("Use selected contact details") }}
                            </button>
                        </div>
                    </section>
                </section>
                <details class="crm-card crm-form-disclosure">
                    <summary>{{ t("Explanation record (optional)") }}</summary>
                    <div class="crm-flow">
                        <p class="crm-muted">
                            {{
                                t(
                                    "Staff assertion of an explanation actually performed; this does not independently prove understanding.",
                                )
                            }}
                        </p>
                        <p
                            v-if="
                                ['brokerage', 'exclusivity'].includes(
                                    selectedVersion.document_type,
                                )
                            "
                            class="crm-muted"
                        >
                            {{
                                t(
                                    "For brokerage and exclusivity, record any explanation actually given and use a template reviewed for the applicable requirements.",
                                )
                            }}
                        </p>
                        <label class="crm-checkbox"
                            ><input
                                v-model="withExplanation"
                                type="checkbox"
                                :disabled="form.processing"
                            />{{
                                t("Record an explanation already performed")
                            }}</label
                        >
                        <div v-if="withExplanation" class="crm-form-grid">
                            <label
                                ><span class="crm-field-label">{{
                                    t("Explanation date and time")
                                }}</span
                                ><input
                                    v-model="explanation.performed_at"
                                    type="datetime-local"
                                    required
                                    :disabled="form.processing"
                                /><small>{{
                                    t(
                                        "Your device time zone: {zone}. The stored record includes its UTC instant.",
                                        { zone: deviceZone },
                                    )
                                }}</small></label
                            ><label
                                ><span class="crm-field-label">{{
                                    t("Explanation method")
                                }}</span
                                ><select
                                    v-model="explanation.method"
                                    required
                                    :disabled="form.processing"
                                >
                                    <option value="">
                                        {{ t("Choose a method") }}
                                    </option>
                                    <option value="in_person">
                                        {{ t("In person") }}
                                    </option>
                                    <option value="phone">
                                        {{ t("Phone") }}
                                    </option>
                                    <option value="video">
                                        {{ t("Video call") }}
                                    </option>
                                    <option value="other">
                                        {{ t("Other") }}
                                    </option>
                                </select></label
                            ><label
                                ><span class="crm-field-label">{{
                                    t("Explanation language")
                                }}</span
                                ><input
                                    v-model="explanation.language"
                                    required
                                    maxlength="40"
                                    :disabled="form.processing"
                                    dir="auto" /></label
                            ><label
                                ><span class="crm-field-label">{{
                                    t("Explanation summary")
                                }}</span
                                ><textarea
                                    v-model="explanation.summary"
                                    required
                                    maxlength="1000"
                                    rows="3"
                                    :disabled="form.processing"
                                    dir="auto"
                                />
                            </label>
                        </div>
                    </div>
                </details>
                <section class="crm-card crm-flow">
                    <h2>{{ t("Signing consent") }}</h2>
                    <p class="signatures-preserved" dir="auto">
                        {{ selectedVersion.consent_text }}
                    </p>
                    <small
                        >{{ t("Consent version") }}:
                        {{ selectedVersion.consent_version }}</small
                    >
                </section>
                <details class="crm-card crm-form-disclosure">
                    <summary>{{ t("Template preview") }}</summary>
                    <DocumentPages :pages="selectedVersion.pages" />
                </details>
                <section class="crm-card crm-flow">
                    <h2>{{ t("Review before sending") }}</h2>
                    <p>
                        {{
                            t(
                                "Create a draft to review the populated document and recipient details. Invitations are sent only after the separate Send action.",
                            )
                        }}
                    </p>
                    <div class="crm-form-action">
                        <button
                            class="crm-button"
                            :disabled="
                                form.processing ||
                                !form.recipients.length ||
                                (!form.contact_id && !form.company_id)
                            "
                        >
                            {{
                                t(
                                    form.processing
                                        ? "Preparing…"
                                        : draft
                                          ? "Save draft and review"
                                          : "Create draft and review",
                                )
                            }}
                        </button>
                    </div>
                </section>
            </template>
        </form>
    </div>
</template>
<style scoped>
.signatures-recipient {
    border-block-end: 1px solid var(--md-sys-color-outline-variant);
    padding-block-end: var(--crm-space-6);
}
.signatures-preserved {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
