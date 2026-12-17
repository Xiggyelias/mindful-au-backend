<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Publish the first version of each legal document.
 *
 * The bodies live in resources/legal/*.md so they can be reviewed as prose in a diff rather
 * than buried in a PHP string. Issuing a new version later means adding a row with a new
 * version string and flipping is_current — never editing a published row, because existing
 * acceptances point at the exact wording that was shown.
 */
return new class extends Migration
{
    private const VERSION = '2026-12-17.1';

    private const DOCUMENTS = [
        [
            'type' => 'terms',
            'file' => 'terms.md',
            'title' => 'Terms of Use',
            'summary' => 'The rules for using Mindful AU, who may use it, and what it is not — it is not an emergency service.',
            'applies_to_roles' => null,
        ],
        [
            'type' => 'privacy',
            'file' => 'privacy.md',
            'title' => 'Privacy Notice',
            'summary' => 'What personal and clinical information we hold, who can see it, how long we keep it, and your rights over it.',
            'applies_to_roles' => null,
        ],
        [
            'type' => 'counseling_consent',
            'file' => 'counseling_consent.md',
            'title' => 'Informed Consent to Counselling',
            'summary' => 'What counselling here involves, that peer counsellors are trained students rather than licensed professionals, and the limits of confidentiality.',
            // Clinical consent is given by the person receiving care.
            'applies_to_roles' => ['student'],
        ],
        [
            'type' => 'ai_processing',
            'file' => 'ai_processing.md',
            'title' => 'AI & Automated Processing Notice',
            'summary' => 'Every way automated analysis is used on your information — and the guarantee that no decision about your care is made by a machine alone.',
            'applies_to_roles' => null,
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('legal_documents')) {
            return;
        }

        $now = now();

        foreach (self::DOCUMENTS as $document) {
            $path = resource_path('legal/'.$document['file']);
            if (! is_file($path)) {
                continue;
            }

            $body = (string) file_get_contents($path);
            if (trim($body) === '') {
                continue;
            }

            $exists = DB::table('legal_documents')
                ->where('type', $document['type'])
                ->where('version', self::VERSION)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('legal_documents')->where('type', $document['type'])->update(['is_current' => false]);

            DB::table('legal_documents')->insert([
                'type' => $document['type'],
                'version' => self::VERSION,
                'title' => $document['title'],
                'summary' => $document['summary'],
                'body' => $body,
                'effective_at' => $now,
                'is_current' => true,
                'requires_acceptance' => true,
                'applies_to_roles' => $document['applies_to_roles'] === null
                    ? null
                    : json_encode($document['applies_to_roles']),
                'requires_reconsent' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('legal_documents')) {
            return;
        }

        DB::table('legal_documents')->where('version', self::VERSION)->delete();
    }
};
