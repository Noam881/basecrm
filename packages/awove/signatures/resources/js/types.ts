import { localeTag, t } from "@/lib/i18n";
export type Identifier = string | number;
export type FieldType =
    "text" | "multiline" | "date" | "checkbox" | "signature" | "initials";
export type FieldValue = string | boolean;
export interface Role {
    key: string;
    label: string;
    order: number;
}
export interface SignatureField {
    key: string;
    label: string;
    type: FieldType;
    page: number;
    role: string | null;
    required: boolean;
    source: string;
    x: number;
    y: number;
    width: number;
    height: number;
    font_size: number;
}
export interface DocumentPage {
    page: number;
    width: number;
    height: number;
    image_url: string;
}
export interface SourceOption {
    key: string;
    label: string;
}
export interface Readiness {
    can_send?: boolean;
    issues: string[];
    warnings?: string[];
}
export type Capabilities = Record<string, boolean>;
export interface TemplateVersion {
    id: Identifier;
    version: number;
    template_id?: Identifier;
    name?: string;
    language: "he" | "en";
    verification_policy: "sms" | "email";
    consent_text: string;
    consent_version: string;
    document_type: string;
    requires_specialist: boolean;
    requires_timestamp: boolean;
    retention_years: number;
    roles: Role[];
    fields: SignatureField[];
    pages: DocumentPage[];
    ready?: boolean;
    issues?: string[];
    prefill_values?: Record<string, FieldValue | null>;
}
export interface TemplateSummary {
    id: Identifier;
    name: string;
    archived_at?: string | null;
}
export interface IdentityOption {
    id: Identifier;
    name: string;
    email?: string | null;
    phone?: string | null;
    registration_number?: string | null;
    company_id?: Identifier | null;
}
export interface RecipientInput {
    role: string;
    name: string;
    email: string;
    phone: string;
    capacity: string;
}
export interface Recipient extends RecipientInput {
    id: Identifier;
    status: string;
    order?: number;
    verified_at?: string | null;
    signed_at?: string | null;
    verification_method?: string;
    decline_reason?: string | null;
    delivery_status?: string | null;
}
export interface Artifact {
    id: Identifier;
    kind: string;
    name?: string;
    url?: string | null;
    download_url?: string | null;
    created_at?: string;
}
export interface EvidenceEvent {
    id: Identifier;
    event: string;
    created_at: string;
    actor?: { name: string } | null;
    summary?: string;
    result?: string;
    result_label?: string;
}
export interface Delivery {
    id: Identifier;
    kind: string;
    status: string;
    recipient_name?: string;
    created_at: string;
    issue?: string | null;
}
export interface ExplanationRecord {
    performed_at: string;
    method: "in_person" | "phone" | "video" | "other";
    language: string;
    summary: string;
    actor?: { id?: Identifier; name: string };
    actor_name?: string;
    asserted_at?: string;
    asserted_by_id?: Identifier;
    asserted_by_name?: string;
    recorded_at?: string;
}
export interface SigningRequest {
    id: Identifier;
    title: string;
    status: string;
    version: number;
    created_at: string;
    sent_at?: string | null;
    expires_at: string;
    completed_at?: string | null;
    legal_hold?: boolean;
    retention_until?: string | null;
    client?: { name: string; url?: string } | null;
    template?: { name: string; version: number };
    language?: string;
    verification_policy?: string;
    consent_text?: string;
    explanation?: ExplanationRecord | null;
    consent_version?: string;
    recipients: Recipient[];
    artifacts: Artifact[];
    events: EvidenceEvent[];
    deliveries: Delivery[];
    readiness?: Readiness;
    issues?: string[];
    pages?: DocumentPage[];
    fields?: SignatureField[];
    values?: Record<string, FieldValue | null>;
    previous_request_url?: string | null;
    replacement_request_url?: string | null;
    export_url?: string | null;
}
export function allowed(can: Capabilities, key: string): boolean {
    return can[key] === true || can[`signatures.${key}`] === true;
}
export function localUrl(url?: string | null): string {
    return typeof url === "string" &&
        /^\/signatures(?:\/|\?|$)/.test(url) &&
        !/[\x00-\x20\\]/.test(url)
        ? url
        : "";
}
export function when(value?: string | null, zone?: string): string {
    if (!value) return "—";
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) return "—";
    try {
        return new Intl.DateTimeFormat(localeTag(), {
            dateStyle: "medium",
            timeStyle: "short",
            ...(zone ? { timeZone: zone } : {}),
        }).format(parsed);
    } catch {
        return "—";
    }
}
const statuses: Record<string, string> = {
    draft: "Draft",
    sent: "Sent",
    in_progress: "In progress",
    finalizing: "Finalizing",
    completed: "Completed",
    declined: "Declined",
    expired: "Expired",
    cancelled: "Cancelled",
    waiting: "Waiting for turn",
    waiting_for_turn: "Waiting for turn",
    invited: "Invited",
    verified: "Verified",
    signed: "Signed",
    queued: "Queued",
    pending: "Pending",
    retry: "Retry scheduled",
    sending: "Sending",
    suppressed: "Suppressed",
    complained: "Reported as spam",
    accepted: "Accepted by provider",
    provider_accepted: "Accepted by provider",
    delivered: "Delivered",
    bounced: "Bounced",
    failed: "Failed",
    accessed: "Link accessed",
};
export function statusLabel(value: string): string {
    return t(statuses[value] ?? "Unknown status");
}
export const fieldLabels: Record<FieldType, string> = {
    text: "Text",
    multiline: "Multiline text",
    date: "Date",
    checkbox: "Checkbox",
    signature: "Signature",
    initials: "Initials",
};
