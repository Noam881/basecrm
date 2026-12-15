<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signature_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('language', 8)->default('he');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->unsignedBigInteger('current_version_id')->nullable();
            $t->unsignedInteger('version')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->index(['archived_at', 'name']);
        });
        Schema::create('signature_template_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('template_id')->constrained('signature_templates')->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->uuid('artifact_id');
            $t->jsonb('fields');
            $t->jsonb('roles');
            $t->jsonb('policy');
            $t->text('consent_text');
            $t->string('consent_version', 80);
            $t->string('document_type', 40)->default('demo');
            $t->string('language', 8)->default('he');
            $t->jsonb('readiness');
            $t->unsignedSmallInteger('retention_years')->default(0);
            $t->boolean('requires_specialist')->default(false);
            $t->boolean('requires_timestamp')->default(false);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['template_id', 'version']);
        });
        Schema::create('signature_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('template_version_id')->constrained('signature_template_versions')->restrictOnDelete();
            $t->foreignId('contact_id')->nullable()->constrained('crm_contacts')->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('crm_companies')->restrictOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained('crm_leads')->restrictOnDelete();
            $t->string('related_module', 60)->nullable();
            $t->string('related_type', 80)->nullable();
            $t->string('related_id', 100)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('title', 160);
            $t->string('language', 8)->default('he');
            $t->string('status', 20)->default('draft');
            $t->jsonb('frozen_config')->nullable();
            $t->longText('frozen_values')->nullable(); // Laravel encrypted:array; never a plaintext JSON column.
            $t->unsignedInteger('revision')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->char('source_sha256', 64)->nullable();
            $t->uuid('initial_artifact_id')->nullable();
            $t->uuid('current_artifact_id')->nullable();
            $t->uuid('replaces_request_id')->nullable();
            foreach (['sent_at', 'expires_at', 'completed_at', 'cancelled_at', 'declined_at', 'retention_until', 'last_error_at'] as $name) {
                $t->timestampTz($name)->nullable();
            }
            $t->boolean('legal_hold')->default(false);
            $t->string('last_error_code', 100)->nullable();
            $t->timestampsTz();
            $t->index(['created_by', 'status']);
            $t->index(['contact_id', 'created_at']);
            $t->index(['company_id', 'created_at']);
            $t->index(['lead_id', 'created_at']);
            $t->index(['status', 'expires_at']);
        });
        Schema::create('signature_recipients', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->string('role', 40);
            $t->string('name', 120);
            $t->string('email', 254);
            $t->string('phone', 40)->nullable();
            $t->string('asserted_capacity', 500)->nullable();
            $t->unsignedSmallInteger('signing_order');
            $t->string('verification_method', 16);
            $t->string('status', 20)->default('waiting');
            $t->boolean('is_business_countersigner')->default(false);
            $t->boolean('required')->default(true);
            foreach (['verified_at', 'signed_at', 'declined_at'] as $name) {
                $t->timestampTz($name)->nullable();
            }
            $t->timestampsTz();
            $t->unique(['request_id', 'signing_order']);
            $t->unique(['request_id', 'id']);
            $t->index(['request_id', 'status']);
        });
        Schema::create('signature_artifacts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('template_id')->nullable()->constrained('signature_templates')->restrictOnDelete();
            $t->foreignId('template_version_id')->nullable()->constrained('signature_template_versions')->restrictOnDelete();
            $t->foreignUuid('request_id')->nullable()->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->nullable()->constrained('signature_recipients')->restrictOnDelete();
            $t->string('kind', 40);
            $t->unsignedInteger('revision')->default(0);
            $t->string('disk', 60)->default('local');
            $t->string('path', 500)->unique();
            $t->char('sha256', 64);
            $t->unsignedBigInteger('size_bytes');
            $t->string('mime_type', 100);
            $t->jsonb('metadata')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['request_id', 'kind', 'revision']);
            $t->unique(['request_id', 'id']);
        });
        Schema::table('signature_template_versions', fn (Blueprint $t) => $t->foreign('artifact_id')->references('id')->on('signature_artifacts')->restrictOnDelete());
        Schema::table('signature_templates', fn (Blueprint $t) => $t->foreign('current_version_id')->references('id')->on('signature_template_versions')->restrictOnDelete());
        Schema::table('signature_requests', function (Blueprint $t) {
            $t->foreign('replaces_request_id')->references('id')->on('signature_requests')->restrictOnDelete();
            $t->foreign(['id', 'initial_artifact_id'])->references(['request_id', 'id'])->on('signature_artifacts')->restrictOnDelete();
            $t->foreign(['id', 'current_artifact_id'])->references(['request_id', 'id'])->on('signature_artifacts')->restrictOnDelete();
        });
        Schema::create('signature_invitations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->constrained('signature_recipients')->restrictOnDelete();
            $t->string('purpose', 16)->default('signing');
            $t->char('token_hash', 64)->unique();
            foreach (['expires_at', 'revoked_at', 'exchanged_at'] as $name) {
                $t->timestampTz($name)->nullable();
            }
            $t->timestampsTz();
            $t->index(['recipient_id', 'purpose', 'revoked_at']);
            $t->unique(['request_id', 'recipient_id', 'id']);
            $t->foreign(['request_id', 'recipient_id'])->references(['request_id', 'id'])->on('signature_recipients')->restrictOnDelete();
        });
        Schema::create('signature_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->constrained('signature_recipients')->restrictOnDelete();
            $t->foreignUuid('invitation_id')->nullable()->constrained('signature_invitations')->restrictOnDelete();
            $t->string('purpose', 16)->default('signing');
            $t->char('token_hash', 64)->unique();
            $t->char('document_sha256', 64)->nullable();
            $t->unsignedInteger('request_version');
            $t->timestampTz('expires_at');
            $t->timestampTz('verified_at')->nullable();
            $t->string('verification_method', 16)->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('last_seen_at')->nullable();
            $t->timestampsTz();
            $t->unique(['request_id', 'recipient_id', 'id']);
            $t->foreign(['request_id', 'recipient_id'])->references(['request_id', 'id'])->on('signature_recipients')->restrictOnDelete();
            $t->index(['recipient_id', 'purpose', 'expires_at']);
        });
        Schema::create('signature_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->constrained('signature_recipients')->restrictOnDelete();
            $t->foreignUuid('session_id')->constrained('signature_sessions')->restrictOnDelete();
            $t->string('method', 16);
            $t->char('destination_hash', 64);
            $t->char('code_hmac', 64);
            $t->char('binding_hash', 64);
            $t->string('key_id', 80)->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedSmallInteger('max_attempts')->default(5);
            $t->timestampTz('expires_at');
            $t->timestampTz('consumed_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('last_sent_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['request_id', 'recipient_id', 'session_id'])->references(['request_id', 'recipient_id', 'id'])->on('signature_sessions')->restrictOnDelete();
            $t->index(['session_id', 'expires_at']);
        });
        Schema::create('signature_acceptances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->unique()->constrained('signature_recipients')->restrictOnDelete();
            $t->foreignUuid('artifact_id')->constrained('signature_artifacts')->restrictOnDelete();
            $t->foreignUuid('session_id')->constrained('signature_sessions')->restrictOnDelete();
            $t->foreignUuid('challenge_id')->nullable()->constrained('signature_challenges')->restrictOnDelete();
            $t->char('document_sha256', 64);
            $t->longText('fields'); // encrypted:array; no raw signatures in operational logs.
            $t->text('consent_text');
            $t->string('consent_version', 80);
            $t->string('verification_method', 16);
            $t->timestampTz('accepted_at');
            $t->longText('receipt'); // encrypted:array, separately sealed by the integrity service.
            $t->text('seal');
            $t->string('key_id', 128);
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['request_id', 'recipient_id'])->references(['request_id', 'id'])->on('signature_recipients')->restrictOnDelete();
            $t->foreign(['request_id', 'artifact_id'])->references(['request_id', 'id'])->on('signature_artifacts')->restrictOnDelete();
        });
        Schema::create('signature_evidence_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->nullable()->constrained('signature_recipients')->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unsignedBigInteger('sequence');
            $t->string('event', 100);
            $t->string('result', 40);
            $t->jsonb('details')->nullable();
            $t->longText('technical_context')->nullable(); // encrypted:array, not ordinary activity JSON.
            $t->timestampTz('event_at');
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['request_id', 'sequence']);
            $t->index(['request_id', 'event_at']);
        });
        Schema::create('signature_deliveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('request_id')->constrained('signature_requests')->restrictOnDelete();
            $t->foreignUuid('recipient_id')->constrained('signature_recipients')->restrictOnDelete();
            $t->foreignUuid('invitation_id')->nullable()->constrained('signature_invitations')->restrictOnDelete();
            $t->string('kind', 24);
            $t->string('provider', 80)->nullable();
            $t->string('provider_message_id', 200)->nullable()->index();
            $t->string('status', 24)->default('pending');
            $t->char('idempotency_key', 64)->unique();
            $t->longText('secret_payload')->nullable(); // Raw tokens/codes only inside authenticated encryption.
            $t->jsonb('payload')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestampTz('next_attempt_at')->nullable();
            $t->string('lease_token', 64)->nullable();
            $t->timestampTz('lease_expires_at')->nullable();
            foreach (['accepted_at', 'delivered_at', 'bounced_at', 'failed_at'] as $name) {
                $t->timestampTz($name)->nullable();
            }
            $t->string('last_error_code', 100)->nullable();
            $t->timestampsTz();
            $t->foreign(['request_id', 'recipient_id'])->references(['request_id', 'id'])->on('signature_recipients')->restrictOnDelete();
            $t->index(['status', 'next_attempt_at']);
        });
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_request_status CHECK (status IN ('draft','sent','in_progress','finalizing','completed','declined','expired','cancelled'))");
        DB::statement('ALTER TABLE signature_requests ADD CONSTRAINT signature_sent_material CHECK (sent_at IS NULL OR (expires_at IS NOT NULL AND frozen_config IS NOT NULL AND frozen_values IS NOT NULL AND initial_artifact_id IS NOT NULL AND current_artifact_id IS NOT NULL AND source_sha256 IS NOT NULL))');
        DB::statement("ALTER TABLE signature_recipients ADD CONSTRAINT signature_recipient_status CHECK (status IN ('waiting','invited','verified','signed','declined','expired','cancelled')), ADD CONSTRAINT signature_recipient_method CHECK (verification_method IN ('sms','email')), ADD CONSTRAINT signature_recipient_order CHECK (signing_order BETWEEN 1 AND 100)");
        DB::statement("ALTER TABLE signature_sessions ADD CONSTRAINT signature_session_purpose CHECK (purpose IN ('signing','copy'))");
        DB::statement("ALTER TABLE signature_invitations ADD CONSTRAINT signature_invitation_purpose CHECK (purpose IN ('signing','copy'))");
        DB::statement("ALTER TABLE signature_challenges ADD CONSTRAINT signature_challenge_method CHECK (method IN ('sms','email')), ADD CONSTRAINT signature_challenge_attempts CHECK (attempts BETWEEN 0 AND 100 AND max_attempts BETWEEN 1 AND 100)");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION signature_reject_immutable_change() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Signature originals and evidence are retained and immutable.' USING ERRCODE = '55000';
END;
$$;
SQL);
        foreach (['signature_template_versions', 'signature_artifacts', 'signature_acceptances', 'signature_evidence_events'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION signature_reject_immutable_change()");
        }
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION signature_freeze_sent_request() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.status IS DISTINCT FROM NEW.status AND NOT (
        (OLD.status = 'draft' AND NEW.status IN ('sent','cancelled','expired')) OR
        (OLD.status = 'sent' AND NEW.status IN ('in_progress','finalizing','cancelled','expired','declined')) OR
        (OLD.status = 'in_progress' AND NEW.status IN ('finalizing','cancelled','expired','declined')) OR
        (OLD.status = 'finalizing' AND NEW.status = 'completed')
    ) THEN
        RAISE EXCEPTION 'Invalid signature request state transition.' USING ERRCODE = '55000';
    END IF;
    IF OLD.status = 'completed' AND (
        OLD.current_artifact_id IS DISTINCT FROM NEW.current_artifact_id OR
        OLD.revision IS DISTINCT FROM NEW.revision OR OLD.completed_at IS DISTINCT FROM NEW.completed_at
    ) THEN
        RAISE EXCEPTION 'A completed signature document cannot be replaced.' USING ERRCODE = '55000';
    END IF;
    IF OLD.sent_at IS NOT NULL AND (
        OLD.template_version_id IS DISTINCT FROM NEW.template_version_id OR
        OLD.contact_id IS DISTINCT FROM NEW.contact_id OR OLD.company_id IS DISTINCT FROM NEW.company_id OR OLD.lead_id IS DISTINCT FROM NEW.lead_id OR
        OLD.related_module IS DISTINCT FROM NEW.related_module OR OLD.related_type IS DISTINCT FROM NEW.related_type OR OLD.related_id IS DISTINCT FROM NEW.related_id OR
        OLD.created_by IS DISTINCT FROM NEW.created_by OR OLD.created_at IS DISTINCT FROM NEW.created_at OR
        OLD.title IS DISTINCT FROM NEW.title OR OLD.language IS DISTINCT FROM NEW.language OR
        OLD.expires_at IS DISTINCT FROM NEW.expires_at OR OLD.replaces_request_id IS DISTINCT FROM NEW.replaces_request_id OR
        OLD.frozen_config IS DISTINCT FROM NEW.frozen_config OR OLD.frozen_values IS DISTINCT FROM NEW.frozen_values OR
        OLD.initial_artifact_id IS DISTINCT FROM NEW.initial_artifact_id OR OLD.source_sha256 IS DISTINCT FROM NEW.source_sha256 OR OLD.sent_at IS DISTINCT FROM NEW.sent_at
    ) THEN
        RAISE EXCEPTION 'Sent signature request material is frozen; cancel and reissue.' USING ERRCODE = '55000';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER signature_requests_frozen BEFORE UPDATE ON signature_requests FOR EACH ROW EXECUTE FUNCTION signature_freeze_sent_request();
CREATE TRIGGER signature_requests_retained BEFORE DELETE ON signature_requests FOR EACH ROW EXECUTE FUNCTION signature_reject_immutable_change();
CREATE OR REPLACE FUNCTION signature_freeze_recipient_identity() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE sent timestamptz;
BEGIN
    SELECT sent_at INTO sent FROM signature_requests WHERE id = OLD.request_id FOR SHARE;
    IF TG_OP = 'UPDATE' AND OLD.status IS DISTINCT FROM NEW.status AND NOT (
        (OLD.status = 'waiting' AND NEW.status IN ('invited','cancelled','expired')) OR
        (OLD.status = 'invited' AND NEW.status IN ('verified','declined','cancelled','expired')) OR
        (OLD.status = 'verified' AND NEW.status IN ('invited','signed','declined','cancelled','expired'))
    ) THEN
        RAISE EXCEPTION 'Invalid signature recipient state transition.' USING ERRCODE = '55000';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.status = 'signed' AND (
        OLD.signed_at IS DISTINCT FROM NEW.signed_at OR OLD.verified_at IS DISTINCT FROM NEW.verified_at
    ) THEN
        RAISE EXCEPTION 'Signed recipient dates cannot be changed.' USING ERRCODE = '55000';
    END IF;
    IF sent IS NOT NULL AND (TG_OP = 'DELETE' OR
       OLD.request_id IS DISTINCT FROM NEW.request_id OR OLD.role IS DISTINCT FROM NEW.role OR
       OLD.name IS DISTINCT FROM NEW.name OR OLD.email IS DISTINCT FROM NEW.email OR OLD.phone IS DISTINCT FROM NEW.phone OR
       OLD.asserted_capacity IS DISTINCT FROM NEW.asserted_capacity OR OLD.signing_order IS DISTINCT FROM NEW.signing_order OR
       OLD.verification_method IS DISTINCT FROM NEW.verification_method OR OLD.required IS DISTINCT FROM NEW.required OR
       OLD.is_business_countersigner IS DISTINCT FROM NEW.is_business_countersigner) THEN
        RAISE EXCEPTION 'Sent recipient identity is frozen; cancel and reissue.' USING ERRCODE = '55000';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END;
$$;
CREATE TRIGGER signature_recipients_frozen BEFORE UPDATE OR DELETE ON signature_recipients FOR EACH ROW EXECUTE FUNCTION signature_freeze_recipient_identity();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Signature records are retained. Disable the module; use authorized recovery/export instead of destructive rollback.');
    }
};
