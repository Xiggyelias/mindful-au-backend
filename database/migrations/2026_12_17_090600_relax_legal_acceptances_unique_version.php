<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the unique index on (user_id, document_type, document_version).
 *
 * It encoded an assumption that turned out to be wrong: that a person agrees to a given
 * version at most once, ever. They do not. Someone may agree, withdraw consent — a right the
 * Privacy Notice states — and then agree again to the same current version. That is a real,
 * distinct event and the audit trail should hold both, but the unique index made the second
 * insert fail outright.
 *
 * The invariant that actually matters, "at most one live acceptance per document type", is
 * enforced in LegalConsentService::recordAcceptances, which supersedes any open row before
 * writing a new one. An append-only audit table should not refuse to record something that
 * genuinely happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_acceptances')) {
            return;
        }

        Schema::table('legal_acceptances', function (Blueprint $table) {
            $table->dropUnique('legal_acceptances_unique_version');
        });

        Schema::table('legal_acceptances', function (Blueprint $table) {
            $table->index(
                ['user_id', 'document_type', 'document_version'],
                'legal_acceptances_version_idx'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('legal_acceptances')) {
            return;
        }

        Schema::table('legal_acceptances', function (Blueprint $table) {
            $table->dropIndex('legal_acceptances_version_idx');
        });

        // Only restore the unique index if the data still satisfies it.
        $duplicates = \Illuminate\Support\Facades\DB::table('legal_acceptances')
            ->selectRaw('user_id, document_type, document_version, COUNT(*) as total')
            ->groupBy('user_id', 'document_type', 'document_version')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if (! $duplicates) {
            Schema::table('legal_acceptances', function (Blueprint $table) {
                $table->unique(
                    ['user_id', 'document_type', 'document_version'],
                    'legal_acceptances_unique_version'
                );
            });
        }
    }
};
