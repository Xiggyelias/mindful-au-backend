<?php

namespace Tests\Feature;

use App\Models\LegalAcceptance;
use App\Models\LegalDeclination;
use App\Models\User;
use App\Models\UserRole;
use App\Services\LegalConsentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Refusing is a real answer, and taking a yes back is a right the Privacy Notice states.
 *
 * Consent that cannot be refused is not consent, so these paths get the same treatment as the
 * happy one: recorded against the exact version shown, enforced server-side, and reversible
 * in the sense that the person may come back and agree later.
 */
class LegalDeclineAndWithdrawTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        UserRole::query()->create(['user_id' => $user->id, 'role' => $role, 'approved' => true]);

        return $user->fresh(['roles']);
    }

    #[Test]
    public function a_student_who_refuses_is_recorded_and_signed_out(): void
    {
        $user = $this->makeUser('student', 'refusing.student@africau.edu');
        $user->createToken('auth_token');
        $user->createToken('another_device');
        $this->assertSame(2, $user->tokens()->count());

        $this->actingAsWithoutLegalConsent($user);

        $response = $this->postJson('/api/legal/decline');

        $response->assertOk()->assertJsonPath('signed_out', true);

        // Every device, not just this one.
        $this->assertSame(0, $user->fresh()->tokens()->count());

        $declined = LegalDeclination::query()->where('user_id', $user->id)->get();
        $this->assertNotEmpty($declined, 'The refusal was not recorded.');

        // A student is shown all four documents, so all four refusals are on file.
        $this->assertEqualsCanonicalizing(
            ['terms', 'privacy', 'counseling_consent', 'ai_processing'],
            $declined->pluck('document_type')->all()
        );

        foreach ($declined as $row) {
            $this->assertNotEmpty($row->document_version, 'A refusal must name the version shown.');
            $this->assertNotNull($row->declined_at);
            $this->assertSame(LegalDeclination::CONTEXT_CONSENT_GATE, $row->context);
        }
    }

    #[Test]
    public function a_peer_counselor_who_refuses_is_recorded_and_signed_out(): void
    {
        // The counsellor side must behave identically; only the document set differs.
        $user = $this->makeUser('peer_counselor', 'refusing.peer@africau.edu');
        $user->createToken('auth_token');

        $this->actingAsWithoutLegalConsent($user);

        $this->postJson('/api/legal/decline')->assertOk();

        $this->assertSame(0, $user->fresh()->tokens()->count());

        $types = LegalDeclination::query()->where('user_id', $user->id)->pluck('document_type')->all();

        // Clinical consent is given by the person receiving care, so it is not put to staff.
        $this->assertEqualsCanonicalizing(['terms', 'privacy', 'ai_processing'], $types);
    }

    #[Test]
    public function refusing_does_not_delete_the_account_or_any_record(): void
    {
        $user = $this->makeUser('student', 'refuse.keeps.account@africau.edu');
        $this->actingAsWithoutLegalConsent($user);

        $this->postJson('/api/legal/decline')->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'refuse.keeps.account@africau.edu']);
    }

    #[Test]
    public function someone_who_refused_can_come_back_and_agree(): void
    {
        $user = $this->makeUser('student', 'changed.my.mind@africau.edu');
        $this->actingAsWithoutLegalConsent($user);
        $this->postJson('/api/legal/decline')->assertOk();

        // Signing in again puts them straight back at the gate.
        $legal = app(LegalConsentService::class);
        $this->assertTrue($legal->consentState($user->fresh(['roles']))['required']);

        $this->actingAsWithoutLegalConsent($user->fresh(['roles']));
        $documents = collect($legal->pendingDocuments($user->fresh(['roles'])))
            ->map(fn (array $d) => ['type' => $d['type'], 'version' => $d['version']])
            ->all();

        $this->postJson('/api/legal/consent', [
            'documents' => $documents,
            'age_attestation' => 'adult',
        ])->assertOk();

        $this->assertFalse($legal->consentState($user->fresh(['roles']))['required']);

        // The earlier refusal stays on file: it is history, not something to tidy away.
        $this->assertNotEmpty(LegalDeclination::query()->where('user_id', $user->id)->get());
    }

    #[Test]
    public function the_decline_endpoint_is_reachable_while_the_gate_is_blocking(): void
    {
        // If the gate blocked the very call that leaves it, a refuser would be trapped.
        $user = $this->makeUser('student', 'trapped@africau.edu');
        $this->actingAsWithoutLegalConsent($user);

        $this->postJson('/api/legal/decline')->assertOk();
    }

    #[Test]
    public function withdrawing_consent_puts_the_user_back_behind_the_gate(): void
    {
        $user = $this->makeUser('student', 'withdrawing@africau.edu');
        $legal = app(LegalConsentService::class);

        $this->actingAs($user);
        $this->assertFalse($legal->consentState($user->fresh(['roles']))['required']);

        $user->createToken('auth_token');

        $this->postJson('/api/legal/withdraw')->assertOk()->assertJsonPath('signed_out', true);

        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertTrue(
            $legal->consentState($user->fresh(['roles']))['required'],
            'Withdrawal must re-gate the user, otherwise the stated right does nothing.'
        );

        // The acceptances are closed out, not deleted — the audit chain stays readable.
        $this->assertNotEmpty(LegalAcceptance::query()->where('user_id', $user->id)->get());
        $this->assertSame(
            0,
            LegalAcceptance::query()->where('user_id', $user->id)->whereNull('superseded_at')->count()
        );

        $this->assertNotEmpty(
            LegalDeclination::query()
                ->where('user_id', $user->id)
                ->where('context', LegalDeclination::CONTEXT_WITHDRAWAL)
                ->get()
        );
    }

    #[Test]
    public function withdrawing_clears_the_age_attestation(): void
    {
        $user = $this->makeUser('student', 'withdraw.age@africau.edu');
        app(LegalConsentService::class)->recordAgeAttestation($user, 'adult');
        $this->assertNotNull($user->fresh()->age_attested_at);

        $this->actingAs($user);
        $this->postJson('/api/legal/withdraw')->assertOk();

        $this->assertNull(
            $user->fresh()->age_attested_at,
            'An age answer given alongside consent should not survive the consent being taken back.'
        );
    }

    #[Test]
    public function consent_can_be_given_again_after_being_withdrawn(): void
    {
        // Regression: the "already recorded" check used to match superseded rows, so a user
        // who withdrew could never get back in — their closed-out row blocked the new one.
        $user = $this->makeUser('student', 'rejoining@africau.edu');
        $legal = app(LegalConsentService::class);

        $this->actingAs($user);
        $this->postJson('/api/legal/withdraw')->assertOk();

        $fresh = $user->fresh(['roles']);
        $this->actingAsWithoutLegalConsent($fresh);

        $documents = collect($legal->pendingDocuments($fresh))
            ->map(fn (array $d) => ['type' => $d['type'], 'version' => $d['version']])
            ->all();

        $this->postJson('/api/legal/consent', [
            'documents' => $documents,
            'age_attestation' => 'adult',
        ])->assertOk();

        $this->assertFalse(
            $legal->consentState($user->fresh(['roles']))['required'],
            'A user who withdrew and then agreed again must be let back in.'
        );
    }

    #[Test]
    public function a_user_who_owes_only_the_age_answer_can_still_clear_the_gate(): void
    {
        // Deadlock guard: when every document is already accepted but the age question is
        // outstanding, the gate still blocks — so the age answer alone has to be accepted.
        // Otherwise the user is behind a screen with no button that can ever be pressed.
        $user = $this->makeUser('student', 'age.only@africau.edu');
        $legal = app(LegalConsentService::class);

        // Accept every document but deliberately leave the age question unanswered.
        $legal->recordAcceptances(
            $user,
            array_keys($legal->requiredDocumentsForRole($legal->primaryRole($user))),
            \Illuminate\Http\Request::create('/', 'POST')
        );

        $this->assertSame([], $legal->pendingDocuments($user->fresh(['roles'])));
        $this->assertTrue($legal->consentState($user->fresh(['roles']))['required']);

        $this->actingAsWithoutLegalConsent($user->fresh(['roles']));

        $this->postJson('/api/legal/consent', [
            'documents' => [],
            'age_attestation' => 'adult',
        ])->assertOk();

        $this->assertFalse($legal->consentState($user->fresh(['roles']))['required']);
    }
}
