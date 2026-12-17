<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            // terms | privacy | counseling_consent | ai_processing
            $table->string('type', 64);
            // Monotonic, human-readable version, e.g. "2026-12-17.1". Acceptances are
            // recorded against this exact string so consent is always provably tied to the
            // wording the user actually saw.
            $table->string('version', 32);
            $table->string('title');
            $table->string('summary', 500)->nullable();
            $table->longText('body');
            $table->timestamp('effective_at');
            $table->boolean('is_current')->default(false);
            // Whether acceptance is mandatory before the portal may be used.
            $table->boolean('requires_acceptance')->default(true);
            // Null = applies to every role. Otherwise a JSON array of role names.
            $table->json('applies_to_roles')->nullable();
            // Set when a new version must be re-accepted even by users who accepted the
            // previous one (a material change). False = editorial change only.
            $table->boolean('requires_reconsent')->default(true);
            $table->timestamps();

            $table->unique(['type', 'version']);
            $table->index(['type', 'is_current']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
    }
};
