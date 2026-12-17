<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('legal_document_id')->nullable()->constrained('legal_documents')->nullOnDelete();
            // Denormalised on purpose: the audit record must survive the document row being
            // superseded, re-slugged or pruned.
            $table->string('document_type', 64);
            $table->string('document_version', 32);
            $table->string('document_title')->nullable();
            // registration | consent_gate | reconsent | intake | import
            $table->string('context', 32)->default('consent_gate');
            $table->timestamp('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            // Set when a later version supersedes this acceptance, for a clean audit chain.
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'document_type', 'document_version'], 'legal_acceptances_unique_version');
            $table->index(['user_id', 'document_type']);
            $table->index('accepted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_acceptances');
    }
};
