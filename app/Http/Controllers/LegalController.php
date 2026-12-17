<?php

namespace App\Http\Controllers;

use App\Models\LegalAcceptance;
use App\Models\LegalDeclination;
use App\Models\LegalDocument;
use App\Services\LegalConsentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LegalController extends Controller
{
    public function __construct(private readonly LegalConsentService $legal) {}

    /** Public: every current legal document, body included, so they can be read before signing up. */
    public function index(): JsonResponse
    {
        $documents = array_map(
            fn (LegalDocument $document) => $document->toFullArray(),
            array_values($this->legal->currentDocuments())
        );

        return response()->json([
            'documents' => $documents,
            'types' => LegalDocument::TYPES,
        ]);
    }

    /** Public: one document. `?version=` returns a specific historical version. */
    public function show(Request $request, string $type): JsonResponse
    {
        if (! $this->legal->isAvailable()) {
            return response()->json(['message' => 'Legal documents are not available.'], 503);
        }

        $query = LegalDocument::query()->where('type', $type);

        $version = $request->query('version');
        if (is_string($version) && $version !== '') {
            $query->where('version', $version);
        } else {
            $query->where('is_current', true);
        }

        $document = $query->first();

        if (! $document) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        return response()->json($document->toFullArray());
    }

    /** What the signed-in user still has to agree to. */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json($this->legal->consentState($user));
    }

    /**
     * Record the user's acceptance.
     *
     * The client sends the versions it displayed. We refuse anything that is not the current
     * version, so a stale tab cannot consent on behalf of wording that has since changed.
     */
    public function accept(Request $request): JsonResponse
    {
        if (! $this->legal->isAvailable()) {
            return response()->json(['message' => 'Legal documents are not available.'], 503);
        }

        // `documents` may legitimately be empty: a user who has accepted every document but
        // never answered the age question is still behind the gate, and the age answer alone
        // is what clears it. Requiring at least one document here left that user stuck on a
        // screen whose only button could never be enabled.
        $validated = $request->validate([
            'documents' => ['present', 'array'],
            'documents.*.type' => ['required', 'string', Rule::in(LegalDocument::TYPES)],
            'documents.*.version' => ['required', 'string', 'max:32'],
            'age_attestation' => ['nullable', Rule::in(['adult', 'minor_with_guardian_consent'])],
            'guardian_name' => ['nullable', 'string', 'max:255', 'required_if:age_attestation,minor_with_guardian_consent'],
            'guardian_email' => ['nullable', 'email:rfc', 'max:255', 'required_if:age_attestation,minor_with_guardian_consent'],
        ]);

        $user = $request->user();

        if ($validated['documents'] === [] && empty($validated['age_attestation'])) {
            return response()->json([
                'message' => 'Nothing was submitted to record.',
                'errors' => ['documents' => ['Select the agreements you accept.']],
            ], 422);
        }

        $current = $this->legal->currentDocuments();

        $stale = [];
        $types = [];
        foreach ($validated['documents'] as $submitted) {
            $document = $current[$submitted['type']] ?? null;
            if (! $document || $document->version !== $submitted['version']) {
                $stale[] = $submitted['type'];

                continue;
            }
            $types[] = $submitted['type'];
        }

        if ($stale !== []) {
            return response()->json([
                'message' => 'These documents have been updated since you opened them. Please review the new version.',
                'stale_documents' => $stale,
                'consent' => $this->legal->consentState($user),
            ], 409);
        }

        if (! empty($validated['age_attestation'])) {
            $this->legal->recordAgeAttestation(
                $user,
                $validated['age_attestation'],
                $validated['guardian_name'] ?? null,
                $validated['guardian_email'] ?? null
            );
        }

        $context = $this->legal->acceptedVersions($user) === []
            ? LegalAcceptance::CONTEXT_CONSENT_GATE
            : LegalAcceptance::CONTEXT_RECONSENT;

        $recorded = $this->legal->recordAcceptances($user, $types, $request, $context);

        $state = $this->legal->consentState($user->fresh(['roles']));

        if ($state['required']) {
            return response()->json([
                'message' => 'Some required agreements are still outstanding.',
                'recorded' => $recorded,
                'consent' => $state,
            ], 422);
        }

        return response()->json([
            'message' => 'Thank you — your agreement has been recorded.',
            'recorded' => $recorded,
            'consent' => $state,
        ]);
    }

    /**
     * The user says no.
     *
     * Refusing is a legitimate answer, so it is handled rather than ignored: the refusal is
     * recorded against the exact versions they were shown, and then every one of their tokens
     * is destroyed so they are signed out of this device and any other. Their account and
     * their data are untouched — refusing consent is not a deletion request, and conflating
     * the two would destroy clinical records the University is required to retain.
     *
     * They can sign in again at any time; the gate will simply ask again.
     */
    public function decline(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'documents' => ['sometimes', 'array'],
            'documents.*' => ['string', Rule::in(LegalDocument::TYPES)],
        ]);

        $pending = array_map(
            fn (array $row) => (string) $row['type'],
            $this->legal->pendingDocuments($user)
        );

        // Prefer what the client says it displayed; fall back to what the server believes is
        // outstanding, so a refusal is never recorded against nothing.
        $types = $validated['documents'] ?? $pending;
        if ($types === []) {
            $types = $pending;
        }

        $hadAccepted = $this->legal->acceptedVersions($user) !== [];

        $this->legal->recordDeclination(
            $user,
            $types,
            $request,
            $hadAccepted ? LegalDeclination::CONTEXT_RECONSENT : LegalDeclination::CONTEXT_CONSENT_GATE
        );

        // Sign them out everywhere, not just here. A refusal on one device should not leave a
        // working session open on another.
        $user->tokens()->delete();

        return response()->json([
            'message' => 'Your decision has been recorded and you have been signed out.',
            'signed_out' => true,
        ]);
    }

    /**
     * Withdraw consent that was previously given.
     *
     * Backs the "you may withdraw your consent at any time" right stated in the Privacy
     * Notice. Live acceptances are closed out, the age attestation is cleared, the withdrawal
     * is recorded, and the user is signed out; next time they sign in the gate meets them as
     * it would a new user.
     */
    public function withdraw(Request $request): JsonResponse
    {
        if (! $this->legal->isAvailable()) {
            return response()->json(['message' => 'Legal documents are not available.'], 503);
        }

        $user = $request->user();

        $withdrawn = $this->legal->withdrawConsent($user, $request);

        $user->tokens()->delete();

        return response()->json([
            'message' => 'Your consent has been withdrawn and you have been signed out.',
            'withdrawn' => $withdrawn,
            'signed_out' => true,
        ]);
    }

    /**
     * The user's own consent history.
     *
     * Part of the transparency the Privacy Notice promises: you can see exactly which version
     * of what you agreed to, and when.
     */
    public function myAcceptances(Request $request): JsonResponse
    {
        if (! $this->legal->isAvailable()) {
            return response()->json(['acceptances' => []]);
        }

        $acceptances = LegalAcceptance::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('accepted_at')
            ->get()
            ->map(fn (LegalAcceptance $row) => [
                'document_type' => $row->document_type,
                'document_version' => $row->document_version,
                'document_title' => $row->document_title,
                'context' => $row->context,
                'accepted_at' => optional($row->accepted_at)->toIso8601String(),
                'superseded_at' => optional($row->superseded_at)->toIso8601String(),
            ]);

        $user = $request->user();

        return response()->json([
            'acceptances' => $acceptances,
            'age_attestation' => $user->age_attestation ?? null,
            'age_attested_at' => optional($user->age_attested_at)->toIso8601String(),
            'guardian_consent_at' => optional($user->guardian_consent_at)->toIso8601String(),
        ]);
    }
}
