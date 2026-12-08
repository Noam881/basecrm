<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signature_maintenance_cursors', function (Blueprint $table) {
            $table->string('lane', 24)->primary();
            // Deliberately not a foreign key: a request may leave the eligible set without resetting progression.
            $table->uuid('last_request_id')->nullable();
            $table->timestampTz('cycle_started_at')->nullable();
        });
        Schema::table('signature_acceptances', fn (Blueprint $table) => $table->index('request_id', 'signature_acceptance_processing'));
        Schema::table('signature_deliveries', fn (Blueprint $table) => $table->index(['recipient_id', 'kind', 'created_at'], 'signature_delivery_recipient_due'));
    }

    public function down(): void
    {
        Schema::table('signature_deliveries', fn (Blueprint $table) => $table->dropIndex('signature_delivery_recipient_due'));
        Schema::table('signature_acceptances', fn (Blueprint $table) => $table->dropIndex('signature_acceptance_processing'));
        Schema::dropIfExists('signature_maintenance_cursors');
    }
};
