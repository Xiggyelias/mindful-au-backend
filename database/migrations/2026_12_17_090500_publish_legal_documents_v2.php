<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Publish version 2026-12-17.2 of the Terms of Use and the Privacy Notice.
 *
 * What changed, and why it is material rather than editorial:
 *  - the Terms now say who operates the platform, who supplied the software, and which of the
 *    two you are actually contracting with;
 *  - they add an "as is" statement, a dependency disclosure, a proper limitation of liability
 *    covering both the University and the Supplier, and the usual general clauses;
 *  - the Privacy Notice now distinguishes the controller from the developer and says when the
 *    developer may see data at all.
 *
 * Changes of that kind alter what a person is agreeing to, so requires_reconsent is true and
 * everyone who accepted .1 will be asked again. The Informed Consent to Counselling and the
 * AI notice are untouched and are deliberately not reissued: forcing a re-tick on documents
 * that did not change trains people to click through without reading.
 */
return new class extends Migration
{
    private const VERSION = '2026-12-17.2';

    private const DOCUMENTS = [
        [
            'type' => 'terms',
            'file' => 'terms.md',
            'title' => 'Terms of Use',
            'summary' => 'The rules for using Mindful AU, who may use it, who runs it, and what it is not — it is not an emergency service.',
            'applies_to_roles' => null,
        ],
        [
            'type' => 'privacy',
            'file' => 'privacy.md',
            'title' => 'Privacy Notice',
            'summary' => 'What personal and clinical information we hold, who can see it, how long we keep it, and your rights over it.',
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

        // Put the previous version back in charge rather than leaving no current row.
        foreach (self::DOCUMENTS as $document) {
            $previous = DB::table('legal_documents')
                ->where('type', $document['type'])
                ->orderByDesc('id')
                ->first();

            if ($previous) {
                DB::table('legal_documents')->where('id', $previous->id)->update(['is_current' => true]);
            }
        }
    }
};
