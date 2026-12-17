<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A record of every refusal, not only every agreement.
 *
 * If someone is shown the agreements and says no, that is a fact worth keeping: it proves the
 * documents were put in front of them, on a given date, at a given version, and that the
 * platform stopped rather than carried on without consent. Under the Data Protection Act a
 * withdrawal of consent has to be as easy as giving it, and has to be evidenced the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_declinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Denormalised on purpose: this row has to stay readable even if the document
            // itself is later superseded, retitled or removed.
            $table->string('document_type', 64);
            $table->string('document_version', 32)->nullable();
            $table->string('document_title')->nullable();

            // 'consent_gate' (first run), 'reconsent' (a version they had already accepted
            // once changed), or 'withdrawal' (they had agreed and later took it back).
            $table->string('context', 32)->default('consent_gate');

            $table->timestamp('declined_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'declined_at']);
            $table->index(['document_type', 'document_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_declinations');
    }
};
