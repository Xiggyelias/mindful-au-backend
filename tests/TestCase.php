<?php

namespace Tests;

use App\Models\LegalAcceptance;
use App\Models\User;
use App\Services\LegalConsentService;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Authenticate as a user who has completed onboarding.
     *
     * Every real account on the platform has accepted the current legal documents — the API
     * refuses writes otherwise (see RequireLegalConsent). Recording that here keeps each test
     * focused on its own subject instead of re-stating the consent flow, and matches the state
     * a user is actually in by the time they reach any of these endpoints.
     *
     * Tests that are about the gate itself should use `actingAsWithoutLegalConsent()`.
     */
    public function actingAs(UserContract $user, $guard = null)
    {
        if ($user instanceof User) {
            $this->grantLegalConsent($user);
        }

        return parent::actingAs($user, $guard);
    }

    /** Authenticate without recording consent, so the gate can be asserted. */
    protected function actingAsWithoutLegalConsent(User $user, $guard = null): static
    {
        parent::actingAs($user, $guard);

        return $this;
    }

    /** Accept the current version of every document that applies to this user's role. */
    protected function grantLegalConsent(User $user): void
    {
        if (! Schema::hasTable('legal_documents') || ! Schema::hasTable('legal_acceptances')) {
            return;
        }

        $legal = app(LegalConsentService::class);
        $role = $legal->primaryRole($user);
        $types = array_keys($legal->requiredDocumentsForRole($role));

        if ($types !== []) {
            $legal->recordAcceptances(
                $user,
                $types,
                Request::create('/', 'POST'),
                LegalAcceptance::CONTEXT_REGISTRATION
            );
        }

        if ($legal->needsAgeAttestation($user)) {
            $legal->recordAgeAttestation($user, 'adult');
        }
    }

    /** Undo consent for a user, for tests that assert the gate blocks. */
    protected function revokeLegalConsent(User $user): void
    {
        if (! Schema::hasTable('legal_acceptances')) {
            return;
        }

        LegalAcceptance::query()->where('user_id', $user->id)->delete();

        if (Schema::hasColumn('users', 'age_attested_at')) {
            $user->forceFill([
                'age_attested_at' => null,
                'age_attestation' => null,
                'guardian_consent_at' => null,
            ])->save();
        }
    }
}
