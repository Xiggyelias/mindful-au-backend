<?php

namespace App\Services;

use App\Models\LegalAcceptance;
use App\Models\LegalDeclination;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Single place that decides what a user still has to agree to, and records that they did.
 *
 * Both of the entry points the platform has — registration for a brand new user, and the
 * consent gate for someone who was already using the platform before a document existed or
 * before it changed — resolve through here, so the two can never drift apart.
 */
class LegalConsentService
{
    /** Guard for environments where the migration has not been applied yet. */
    public function isAvailable(): bool
    {
        return Schema::hasTable('legal_documents') && Schema::hasTable('legal_acceptances');
    }

    /**
     * The current version of each document, keyed by type, in presentation order.
     *
     * @return array<string, LegalDocument>
     */
    public function currentDocuments(): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $documents = LegalDocument::query()
            ->where('is_current', true)
            ->get()
            ->keyBy('type');

        $ordered = [];
        foreach (LegalDocument::TYPES as $type) {
            if ($documents->has($type)) {
                $ordered[$type] = $documents->get($type);
            }
        }

        // Include any type not in the canonical list rather than silently hiding it.
        foreach ($documents as $type => $document) {
            if (! array_key_exists($type, $ordered)) {
                $ordered[$type] = $document;
            }
        }

        return $ordered;
    }

    /** Current documents a holder of $role must accept. */
    public function requiredDocumentsForRole(?string $role): array
    {
        return array_filter(
            $this->currentDocuments(),
            fn (LegalDocument $document) => $document->appliesToRole($role)
        );
    }

    /**
     * Versions this user has already accepted, keyed by document type.
     *
     * @return array<string, string>
     */
    public function acceptedVersions(User $user): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        // Superseded rows are history, not standing consent. Filtering them here is what
        // makes withdrawal real: once a row is closed out the user counts as not having
        // agreed, and the gate blocks them again.
        return LegalAcceptance::query()
            ->where('user_id', $user->id)
            ->whereNull('superseded_at')
            ->orderBy('accepted_at')
            ->pluck('document_version', 'document_type')
            ->all();
    }

    /**
     * Documents this user still has to accept.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingDocuments(User $user, ?string $role = null): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $role ??= $this->primaryRole($user);
        $required = $this->requiredDocumentsForRole($role);
        if ($required === []) {
            return [];
        }

        $acceptedByType = LegalAcceptance::query()
            ->where('user_id', $user->id)
            ->whereNull('superseded_at')
            ->get()
            ->groupBy('document_type');

        $pending = [];

        foreach ($required as $type => $document) {
            $accepted = $acceptedByType->get($type);

            if ($accepted === null || $accepted->isEmpty()) {
                // Never agreed to anything of this type — covers both a new account and an
                // existing user who signed up before this document was introduced.
                $pending[] = $document->toSummaryArray() + ['reason' => 'never_accepted'];

                continue;
            }

            if ($accepted->contains('document_version', $document->version)) {
                continue;
            }

            // They accepted an older version. Only block them again when the newer version
            // is a material change; editorial fixes must not nag everyone.
            if ($document->requires_reconsent) {
                $pending[] = $document->toSummaryArray() + [
                    'reason' => 'version_changed',
                    'previously_accepted_version' => (string) $accepted->sortBy('accepted_at')->last()->document_version,
                ];
            }
        }

        return $pending;
    }

    /** Whether the age question still has to be asked. */
    public function needsAgeAttestation(User $user): bool
    {
        if (! Schema::hasColumn('users', 'age_attested_at')) {
            return false;
        }

        return $user->age_attested_at === null;
    }

    /**
     * Everything the client needs to render the consent gate, and the API needs to enforce it.
     */
    public function consentState(User $user, ?string $role = null): array
    {
        if (! $this->isAvailable()) {
            return [
                'enforced' => false,
                'required' => false,
                'pending_documents' => [],
                'accepted_versions' => [],
                'age_attestation_required' => false,
            ];
        }

        $pending = $this->pendingDocuments($user, $role);
        $ageRequired = $this->needsAgeAttestation($user);

        return [
            'enforced' => true,
            'required' => $pending !== [] || $ageRequired,
            'pending_documents' => array_values($pending),
            'accepted_versions' => $this->acceptedVersions($user),
            'age_attestation_required' => $ageRequired,
        ];
    }

    /**
     * Record acceptance of the current version of each given type.
     *
     * Returns the types that were actually recorded. Re-accepting a version already on file
     * is a no-op rather than an error, so a double-submitted form cannot fail.
     *
     * @param  array<int, string>  $types
     * @return array<int, string>
     */
    public function recordAcceptances(
        User $user,
        array $types,
        Request $request,
        string $context = LegalAcceptance::CONTEXT_CONSENT_GATE
    ): array {
        if (! $this->isAvailable()) {
            return [];
        }

        $current = $this->currentDocuments();
        $recorded = [];
        $now = now();
        $ip = $request->ip();
        $userAgent = substr((string) $request->userAgent(), 0, 512);

        DB::transaction(function () use ($types, $current, $user, $context, $now, $ip, $userAgent, &$recorded) {
            foreach (array_unique($types) as $type) {
                $document = $current[$type] ?? null;
                if (! $document instanceof LegalDocument) {
                    continue;
                }

                $existing = LegalAcceptance::query()
                    ->where('user_id', $user->id)
                    ->where('document_type', $type)
                    ->where('document_version', $document->version)
                    ->whereNull('superseded_at')
                    ->first();

                if ($existing) {
                    continue;
                }

                // Close out older acceptances of the same type so the audit chain reads
                // cleanly: exactly one live acceptance per document type.
                LegalAcceptance::query()
                    ->where('user_id', $user->id)
                    ->where('document_type', $type)
                    ->whereNull('superseded_at')
                    ->update(['superseded_at' => $now]);

                LegalAcceptance::query()->create([
                    'user_id' => $user->id,
                    'legal_document_id' => $document->id,
                    'document_type' => $type,
                    'document_version' => $document->version,
                    'document_title' => $document->title,
                    'context' => $context,
                    'accepted_at' => $now,
                    'ip_address' => $ip,
                    'user_agent' => $userAgent !== '' ? $userAgent : null,
                ]);

                $recorded[] = $type;
            }
        });

        if ($recorded !== []) {
            Log::info('[Legal] Consent recorded', [
                'user_id' => $user->id,
                'types' => $recorded,
                'context' => $context,
            ]);
        }

        return $recorded;
    }

    /** Persist the age / guardian attestation. */
    public function recordAgeAttestation(
        User $user,
        string $attestation,
        ?string $guardianName = null,
        ?string $guardianEmail = null
    ): void {
        if (! Schema::hasColumn('users', 'age_attested_at')) {
            return;
        }

        $isMinor = $attestation === 'minor_with_guardian_consent';

        $user->forceFill([
            'age_attestation' => $attestation,
            'age_attested_at' => now(),
            'guardian_name' => $isMinor ? $guardianName : null,
            'guardian_email' => $isMinor ? $guardianEmail : null,
            'guardian_consent_at' => $isMinor ? now() : null,
        ])->save();

        Log::info('[Legal] Age attestation recorded', [
            'user_id' => $user->id,
            'attestation' => $attestation,
            'guardian_consent' => $isMinor,
        ]);
    }

    /**
     * Record that the user was shown these documents and refused them.
     *
     * A refusal is kept for the same reason an agreement is: it evidences that the documents
     * were presented, at which version, and that the platform stopped there. Nothing about the
     * user's existing data changes — refusing is not a deletion request, and the Privacy
     * Notice tells them how to make one separately.
     *
     * @param  array<int, string>  $types  Document types the user was shown. Empty means
     *                                     "everything their role requires".
     * @return array<int, string>  The types actually recorded.
     */
    public function recordDeclination(
        User $user,
        array $types,
        Request $request,
        string $context = LegalDeclination::CONTEXT_CONSENT_GATE
    ): array {
        if (! $this->isAvailable() || ! Schema::hasTable('legal_declinations')) {
            return [];
        }

        $current = $this->currentDocuments();

        if ($types === []) {
            $types = array_keys($this->requiredDocumentsForRole($this->primaryRole($user)));
        }

        $recorded = [];
        $now = now();
        $ip = $request->ip();
        $userAgent = substr((string) $request->userAgent(), 0, 512);

        DB::transaction(function () use ($types, $current, $user, $context, $now, $ip, $userAgent, &$recorded) {
            foreach (array_unique($types) as $type) {
                $document = $current[$type] ?? null;

                LegalDeclination::query()->create([
                    'user_id' => $user->id,
                    'document_type' => $type,
                    'document_version' => $document?->version,
                    'document_title' => $document?->title,
                    'context' => $context,
                    'declined_at' => $now,
                    'ip_address' => $ip,
                    'user_agent' => $userAgent !== '' ? $userAgent : null,
                ]);

                $recorded[] = $type;
            }
        });

        if ($recorded !== []) {
            Log::info('[Legal] Consent declined', [
                'user_id' => $user->id,
                'types' => $recorded,
                'context' => $context,
            ]);
        }

        return $recorded;
    }

    /**
     * Withdraw consent the user had already given.
     *
     * Every live acceptance is closed out and the refusal is recorded, so the next time they
     * sign in the gate blocks them again exactly as it would a brand new user. This is the
     * mechanism behind the "withdraw consent at any time" right the Privacy Notice states;
     * without it that sentence would be a promise the software does not keep.
     *
     * @return array<int, string>  The types withdrawn.
     */
    public function withdrawConsent(User $user, Request $request): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $types = array_keys($this->acceptedVersions($user));

        DB::transaction(function () use ($user, $types) {
            LegalAcceptance::query()
                ->where('user_id', $user->id)
                ->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);

            // The age attestation is part of the same consent. Clearing it means the gate
            // asks again rather than silently relying on an answer they have taken back.
            if (Schema::hasColumn('users', 'age_attested_at')) {
                $user->forceFill([
                    'age_attested_at' => null,
                    'age_attestation' => null,
                    'guardian_name' => null,
                    'guardian_email' => null,
                    'guardian_consent_at' => null,
                ])->save();
            }
        });

        $this->recordDeclination($user, $types, $request, LegalDeclination::CONTEXT_WITHDRAWAL);

        return $types;
    }

    /** The role the consent rules should be evaluated against. */
    public function primaryRole(User $user): ?string
    {
        $user->loadMissing('roles');

        foreach (['admin', 'counselor', 'peer_counselor', 'student'] as $role) {
            foreach ($user->roles as $row) {
                if ((string) $row->role === $role && (bool) $row->approved) {
                    return $role;
                }
            }
        }

        return optional($user->roles->first())->role;
    }
}
