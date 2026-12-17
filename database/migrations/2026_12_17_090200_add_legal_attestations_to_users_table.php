<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Age attestation. We deliberately store the attestation, not a date of birth:
            // the lawful basis needs proof that the question was asked and answered, and
            // holding a DOB for every student would be more personal data than that needs.
            if (! Schema::hasColumn('users', 'age_attested_at')) {
                $table->timestamp('age_attested_at')->nullable()->after('needs_assessment');
            }
            // adult | minor_with_guardian_consent
            if (! Schema::hasColumn('users', 'age_attestation')) {
                $table->string('age_attestation', 40)->nullable()->after('age_attested_at');
            }
            if (! Schema::hasColumn('users', 'guardian_name')) {
                $table->string('guardian_name')->nullable()->after('age_attestation');
            }
            if (! Schema::hasColumn('users', 'guardian_email')) {
                $table->string('guardian_email')->nullable()->after('guardian_name');
            }
            if (! Schema::hasColumn('users', 'guardian_consent_at')) {
                $table->timestamp('guardian_consent_at')->nullable()->after('guardian_email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach ([
                'age_attested_at',
                'age_attestation',
                'guardian_name',
                'guardian_email',
                'guardian_consent_at',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
