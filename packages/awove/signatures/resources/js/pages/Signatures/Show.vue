<script setup lang="ts">
import { t } from "@/lib/i18n";
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import Badge from "@/components/ui/badge/Badge.vue";
import SignaturesNav from "../../components/SignaturesNav.vue";
import DocumentPages from "../../components/DocumentPages.vue";
import ReadinessNotice from "../../components/ReadinessNotice.vue";
import FormErrors from "../../components/FormErrors.vue";
import {
    allowed,
    localUrl,
    statusLabel,
    when,
    type Capabilities,
    type Identifier,
    type SigningRequest,
} from "../../types";
const props = defineProps<{
    request: SigningRequest;
    can: Capabilities;
    issues?: string[];
}>();
const zone = (usePage().props.brand as { timezone?: string } | undefined)
    ?.timezone;
const action = useForm({
    version: props.request.version,
    reason: "",
    reviewed: false,
});
const hold = useForm({
    version: props.request.version,
    legal_hold: props.request.legal_hold ?? false,
});
watch(
    () => props.request.version,
    (version) => {
        action.version = version;
        hold.version = version;
        hold.legal_hold = props.request.legal_hold ?? false;
    },
);
const pendingAction = ref<"cancel" | "reissue" | null>(null);
const draft = computed(() => props.request.status === "draft");
const active = computed(() =>
    ["sent", "in_progress"].includes(props.request.status),
);
const readiness = computed(() => props.request.readiness);
const path = computed(
    () =>
        `/signatures/requests/${encodeURIComponent(String(props.request.id))}`,
);
const artifacts = computed(() =>
    props.request.artifacts.filter((artifact) =>
        localUrl(artifact.download_url ?? artifact.url),
    ),
);
function perform(kind: string, recipientId?: Identifier) {
    action
        .transform((data) =>
            kind === "copy"
                ? { version: data.version, recipient_id: recipientId }
                : data,
        )
        .post(`${path.value}/${kind}`, {
            preserveScroll: true,
            onSuccess: () => {
                pendingAction.value = null;
                action.reviewed = false;
            },
        });
}
function explanationMethod(value: string) {
    return t(
        (
            {
                in_person: "In person",
                phone: "Phone",
                video: "Video call",
                other: "Other",
            } as Record<string, string>
        )[value] ?? value,
    );
}
function artifactLabel(kind: string) {
    return t(
        (
            {
                original: "Original document",
                presented: "Presented document",
                final: "Final signed agreement",
            } as Record<string, string>
        )[kind] ?? "Document",
    );
}
function valueFor(key: string) {
    const value = props.request.values?.[key];
    return typeof value === "boolean"
        ? t(value ? "Yes" : "No")
        : value || t("Not recorded");
}
</script>
<template>
    <Head :title="request.title" />
    <div class="crm-heading">
        <h1 dir="auto">{{ request.title }}</h1>
        <div class="crm-form-action">
            <Badge variant="outline">{{ statusLabel(request.status) }}</Badge
            ><Link
                v-if="
                    draft &&
                    allowed(can, 'prepare') &&
                    allowed(can, 'view_documents')
                "
                class="crm-secondary"
                :href="`/signatures/prepare?draft_id=${request.id}`"
                >{{ t("Edit draft") }}</Link
            >
        </div>
    </div>
    <div class="crm-flow">
        <SignaturesNav active="requests" :can="can" />
        <FormErrors :errors="action.errors" />
        <FormErrors :errors="hold.errors" />
        <ReadinessNotice
            :readiness="readiness"
            :issues="[...(issues ?? []), ...(request.issues ?? [])]"
        />
        <section class="crm-card crm-flow">
            <h2>{{ t("Request details") }}</h2>
            <dl class="crm-detail-grid">
                <div v-if="request.client" class="crm-detail-item">
                    <dt>{{ t("Customer") }}</dt>
                    <dd dir="auto">{{ request.client.name }}</dd>
                </div>
                <div v-if="request.template" class="crm-detail-item">
                    <dt>{{ t("Document template") }}</dt>
                    <dd dir="auto">
                        {{ request.template.name }} ·
                        {{
                            t("Version {version}", {
                                version: request.template.version,
                            })
                        }}
                    </dd>
                </div>
                <div class="crm-detail-item">
                    <dt>{{ t("Created") }}</dt>
                    <dd>
                        <time :datetime="request.created_at">{{
                            when(request.created_at, zone)
                        }}</time>
                    </dd>
                </div>
                <div class="crm-detail-item">
                    <dt>{{ t("Sent") }}</dt>
                    <dd>{{ when(request.sent_at, zone) }}</dd>
                </div>
                <div class="crm-detail-item">
                    <dt>{{ t("Expires") }}</dt>
                    <dd>
                        <time :datetime="request.expires_at">{{
                            when(request.expires_at, zone)
                        }}</time>
                    </dd>
                </div>
                <div v-if="request.completed_at" class="crm-detail-item">
                    <dt>{{ t("Completed") }}</dt>
                    <dd>{{ when(request.completed_at, zone) }}</dd>
                </div>
            </dl>
            <p
                v-if="
                    ['cancelled', 'expired', 'declined'].includes(
                        request.status,
                    )
                "
                class="crm-muted"
            >
                {{
                    t(
                        "Further signing has stopped. Any earlier acceptances and their evidence are retained.",
                    )
                }}
            </p>
            <p v-if="request.status === 'finalizing'" class="crm-notice">
                {{
                    t(
                        "Signatures are retained while the final document is prepared. A processing problem does not require the signers to sign again.",
                    )
                }}
            </p>
            <p v-if="request.status === 'completed'" class="crm-notice">
                {{
                    t("The completed document and evidence are retained below.")
                }}
            </p>
            <div class="crm-form-action">
                <Link
                    v-if="localUrl(request.previous_request_url)"
                    class="crm-secondary"
                    :href="localUrl(request.previous_request_url)"
                    >{{ t("Previous request") }}</Link
                ><Link
                    v-if="localUrl(request.replacement_request_url)"
                    class="crm-secondary"
                    :href="localUrl(request.replacement_request_url)"
                    >{{ t("Replacement request") }}</Link
                >
            </div>
        </section>
        <section class="crm-card crm-flow">
            <h2>{{ t("Signer progress") }}</h2>
            <p
                v-if="
                    request.status === 'completed' &&
                    allowed(can, 'send') &&
                    allowed(can, 'view_documents')
                "
                class="crm-muted"
            >
                {{
                    t(
                        "A completed copy requires fresh verification and does not reopen signing. Recent copies may have a short resend cooldown.",
                    )
                }}
            </p>
            <article
                v-for="(recipient, index) in request.recipients"
                :key="recipient.id"
                class="crm-note crm-flow"
            >
                <div class="signatures-recipient-heading">
                    <strong
                        >{{ index + 1 }}.
                        <bdi>{{ recipient.name }}</bdi></strong
                    ><Badge variant="outline">{{
                        statusLabel(recipient.status)
                    }}</Badge>
                </div>
                <dl class="crm-detail-grid">
                    <div class="crm-detail-item">
                        <dt>{{ t("Email") }}</dt>
                        <dd dir="ltr">{{ recipient.email }}</dd>
                    </div>
                    <div v-if="recipient.phone" class="crm-detail-item">
                        <dt>{{ t("Verification phone") }}</dt>
                        <dd dir="ltr">{{ recipient.phone }}</dd>
                    </div>
                    <div class="crm-detail-item">
                        <dt>{{ t("Asserted signing capacity") }}</dt>
                        <dd dir="auto">{{ recipient.capacity }}</dd>
                    </div>
                    <div v-if="recipient.signed_at" class="crm-detail-item">
                        <dt>{{ t("Signed") }}</dt>
                        <dd>{{ when(recipient.signed_at, zone) }}</dd>
                    </div>
                </dl>
                <p v-if="recipient.decline_reason" dir="auto">
                    {{ t("Decline reason") }}: {{ recipient.decline_reason }}
                </p>
                <div
                    v-if="
                        request.status === 'completed' &&
                        recipient.status === 'signed' &&
                        allowed(can, 'send') &&
                        allowed(can, 'view_documents')
                    "
                    class="crm-form-action"
                >
                    <button
                        type="button"
                        class="crm-secondary"
                        :disabled="action.processing"
                        @click="perform('copy', recipient.id)"
                    >
                        {{ t("Resend completed copy") }}
                    </button>
                </div>
            </article>
        </section>
        <section v-if="request.fields?.length" class="crm-card crm-flow">
            <h2>{{ t("Document field review") }}</h2>
            <dl class="crm-detail-grid">
                <div
                    v-for="field in request.fields"
                    :key="field.key"
                    class="crm-detail-item"
                >
                    <dt>{{ field.label }}</dt>
                    <dd v-if="field.source === 'recipient'">
                        {{
                            t("Assigned to {role}", {
                                role:
                                    request.recipients.find(
                                        (recipient) =>
                                            recipient.role === field.role,
                                    )?.name ??
                                    field.role ??
                                    t("Recipient"),
                            })
                        }}
                    </dd>
                    <dd v-else dir="auto">{{ valueFor(field.key) }}</dd>
                </div>
            </dl>
        </section>
        <section v-if="request.pages?.length" class="crm-card crm-flow">
            <h2>{{ t("Document preview") }}</h2>
            <DocumentPages :pages="request.pages" />
        </section>
        <section v-if="request.consent_text" class="crm-card crm-flow">
            <h2>{{ t("Signing consent") }}</h2>
            <p class="signatures-preserved" dir="auto">
                {{ request.consent_text }}
            </p>
            <small
                >{{ t("Consent version") }}:
                {{ request.consent_version }}</small
            >
        </section>
        <section v-if="draft && allowed(can, 'send')" class="crm-card crm-flow">
            <h2>{{ t("Send signing invitations") }}</h2>
            <p>
                {{
                    t(
                        "Check the populated document, each named recipient and the verification method. Sending freezes this version and starts sequential invitations.",
                    )
                }}
            </p>
            <label class="crm-checkbox"
                ><input
                    v-model="action.reviewed"
                    type="checkbox"
                    :disabled="action.processing"
                />{{
                    t("I reviewed this document and the recipient details.")
                }}</label
            >
            <div class="crm-form-action">
                <button
                    class="crm-button"
                    :disabled="
                        action.processing ||
                        !action.reviewed ||
                        readiness?.can_send !== true
                    "
                    @click="perform('send')"
                >
                    {{
                        t(
                            action.processing
                                ? "Sending…"
                                : "Send signing invitations",
                        )
                    }}
                </button>
            </div>
        </section>
        <section
            v-if="active && allowed(can, 'remind')"
            class="crm-card crm-flow"
        >
            <h2>{{ t("Reminder") }}</h2>
            <p>
                {{
                    t(
                        "Sending a reminder replaces outstanding invitation links and revokes existing signing sessions. The outstanding signer must verify again. Signed recipients are unaffected.",
                    )
                }}
            </p>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    :disabled="action.processing"
                    @click="perform('remind')"
                >
                    {{ t("Send reminder") }}
                </button>
            </div>
        </section>
        <section
            v-if="allowed(can, 'cancel') || allowed(can, 'reissue')"
            class="crm-card crm-flow"
        >
            <h2>{{ t("Manage request") }}</h2>
            <div class="crm-form-action">
                <button
                    v-if="
                        allowed(can, 'cancel') &&
                        ['draft', 'sent', 'in_progress'].includes(
                            request.status,
                        )
                    "
                    class="crm-secondary"
                    :disabled="action.processing"
                    @click="pendingAction = 'cancel'"
                >
                    {{ t("Cancel request") }}</button
                ><button
                    v-if="allowed(can, 'reissue')"
                    class="crm-secondary"
                    :disabled="action.processing"
                    @click="pendingAction = 'reissue'"
                >
                    {{ t("Prepare corrected replacement") }}
                </button>
            </div>
            <div v-if="pendingAction" class="crm-flow">
                <p>
                    {{
                        t(
                            pendingAction === "cancel"
                                ? "Cancellation ends further signing and revokes outstanding access. Previously accepted signatures and evidence remain."
                                : "A linked replacement draft keeps the earlier request and its evidence. Review all recipients and terms before sending it.",
                        )
                    }}
                </p>
                <label
                    ><span class="crm-field-label">{{ t("Reason") }}</span
                    ><textarea
                        v-model="action.reason"
                        rows="3"
                        maxlength="2000"
                    />
                </label>
                <div class="crm-form-action">
                    <button
                        class="crm-button"
                        :disabled="action.processing || !action.reason.trim()"
                        @click="perform(pendingAction)"
                    >
                        {{
                            t(
                                pendingAction === "cancel"
                                    ? "Confirm cancellation"
                                    : "Create replacement draft",
                            )
                        }}</button
                    ><button
                        class="crm-secondary"
                        :disabled="action.processing"
                        @click="pendingAction = null"
                    >
                        {{ t("Keep request unchanged") }}
                    </button>
                </div>
            </div>
        </section>
        <section v-if="request.explanation" class="crm-card crm-flow">
            <h2>{{ t("Recorded explanation") }}</h2>
            <p class="crm-muted">
                {{
                    t(
                        "Staff assertion of an explanation actually performed; this does not independently prove understanding.",
                    )
                }}
            </p>
            <dl class="crm-detail-grid">
                <div class="crm-detail-item">
                    <dt>{{ t("Explanation date and time") }}</dt>
                    <dd>{{ when(request.explanation.performed_at, zone) }}</dd>
                </div>
                <div class="crm-detail-item">
                    <dt>{{ t("Explanation method") }}</dt>
                    <dd>{{ explanationMethod(request.explanation.method) }}</dd>
                </div>
                <div class="crm-detail-item">
                    <dt>{{ t("Explanation language") }}</dt>
                    <dd dir="auto">{{ request.explanation.language }}</dd>
                </div>
                <div
                    v-if="
                        request.explanation.actor?.name ||
                        request.explanation.actor_name ||
                        request.explanation.asserted_by_name
                    "
                    class="crm-detail-item"
                >
                    <dt>{{ t("Recorded by") }}</dt>
                    <dd dir="auto">
                        {{
                            request.explanation.actor?.name ??
                            request.explanation.actor_name ??
                            request.explanation.asserted_by_name
                        }}
                    </dd>
                </div>
            </dl>
            <p class="signatures-preserved" dir="auto">
                {{ request.explanation.summary }}
            </p>
        </section>
        <section class="crm-card crm-flow">
            <h2>{{ t("Documents and evidence") }}</h2>
            <p v-if="!artifacts.length" class="crm-muted">
                {{ t("No document artifacts are available yet.") }}
            </p>
            <div
                v-for="artifact in artifacts"
                :key="artifact.id"
                class="crm-field"
            >
                <a
                    :href="localUrl(artifact.download_url ?? artifact.url)"
                    class="crm-text"
                    download
                    >{{ artifact.name ?? artifactLabel(artifact.kind) }}</a
                ><small>{{ when(artifact.created_at, zone) }}</small>
            </div>
            <div
                v-if="allowed(can, 'evidence') && localUrl(request.export_url)"
                class="crm-form-action"
            >
                <a
                    class="crm-secondary"
                    :href="localUrl(request.export_url)"
                    download
                    >{{ t("Export agreement and evidence") }}</a
                >
            </div>
            <p class="crm-muted">
                {{
                    t(
                        "An application integrity seal records file integrity. It is not a signer-issued certificate or an independent trusted timestamp.",
                    )
                }}
            </p>
        </section>
        <section class="crm-card crm-flow">
            <h2>{{ t("Delivery history") }}</h2>
            <p v-if="!request.deliveries.length" class="crm-muted">
                {{ t("No delivery events recorded.") }}
            </p>
            <article
                v-for="delivery in request.deliveries"
                :key="delivery.id"
                class="crm-note"
            >
                <strong>{{ statusLabel(delivery.status) }}</strong>
                <p v-if="delivery.recipient_name" dir="auto">
                    {{ delivery.recipient_name }}
                </p>
                <p v-if="delivery.issue" class="crm-notice">
                    {{ t(delivery.issue) }}
                </p>
                <small>{{ when(delivery.created_at, zone) }}</small>
            </article>
        </section>
        <section class="crm-card crm-flow">
            <h2>{{ t("Request activity") }}</h2>
            <p v-if="!request.events.length" class="crm-muted">
                {{ t("No activity recorded.") }}
            </p>
            <article
                v-for="event in request.events"
                :key="event.id"
                class="crm-note"
            >
                <strong>{{
                    t(
                        event.summary ??
                            event.event
                                .replaceAll("_", " ")
                                .replaceAll(".", " "),
                    )
                }}</strong>
                <p v-if="event.result">
                    {{ event.result_label ?? t(event.result) }}
                </p>
                <small
                    >{{ event.actor?.name ?? t("System") }} ·
                    {{ when(event.created_at, zone) }}</small
                >
            </article>
        </section>
        <section
            v-if="
                allowed(can, 'send') &&
                ['in_progress', 'finalizing'].includes(request.status)
            "
            class="crm-card crm-flow"
        >
            <h2>{{ t("Document processing") }}</h2>
            <p>
                {{
                    t(
                        "Retry preparing the next document or final copy after a processing issue. Existing signatures are retained.",
                    )
                }}
            </p>
            <div class="crm-form-action">
                <button
                    class="crm-secondary"
                    :disabled="action.processing"
                    @click="perform('retry')"
                >
                    {{ t("Retry processing") }}
                </button>
            </div>
        </section>
        <section v-if="allowed(can, 'settings')" class="crm-card crm-flow">
            <h2>{{ t("Retention and legal hold") }}</h2>
            <p v-if="request.retention_until">
                {{ t("Retain until") }}:
                {{ when(request.retention_until, zone) }}
            </p>
            <p class="crm-muted">
                {{
                    t(
                        "A legal hold prevents scheduled removal of retained documents and evidence until it is released.",
                    )
                }}
            </p>
            <form
                class="crm-form"
                @submit.prevent="
                    hold.post(`${path}/legal-hold`, { preserveScroll: true })
                "
            >
                <label class="crm-checkbox"
                    ><input
                        v-model="hold.legal_hold"
                        type="checkbox"
                        :disabled="hold.processing"
                    />{{ t("Place legal hold") }}</label
                >
                <div class="crm-form-action">
                    <button
                        class="crm-secondary"
                        :disabled="
                            hold.processing ||
                            hold.legal_hold === (request.legal_hold ?? false)
                        "
                    >
                        {{ t("Save retention hold") }}
                    </button>
                </div>
            </form>
        </section>
    </div>
</template>
<style scoped>
.signatures-recipient-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--crm-space-3);
}
.signatures-preserved {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
