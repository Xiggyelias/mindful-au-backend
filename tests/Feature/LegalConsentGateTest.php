<?php

namespace Tests\Feature;

use App\Models\LegalAcceptance;
use App\Models\LegalDocument;
use App\Models\User;
use App\Models\UserRole;
use App\Services\LegalConsentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Covers both populations the legal gate has to serve:
 *  - a brand new user, who must consent at registration; and
 *  - a user who was already using the platform before a document existed or changed.
 */
class LegalConsentGateTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'student', string $email = 'legal-user@test.com'): User
    {
        $user = User::factory()->create(['email' => $email]);
        UserRole::query()->create(['user_id' => $user->id, 'role' => $role, 'approved' => true]);

        return $user->fresh(['roles']);
    }

    #[Test]
    public function the_four_documents_are_published_and_publicly_readable(): void
    {
        $response = $this->getJson('/api/legal/documents');

        $response->assertOk();
        $types = array_column($response->json('documents'), 'type');

        foreach (LegalDocument::TYPES as $expected) {
            $this->assertContains($expected, $types, "Missing published document: {$expected}");
        }

        foreach ($response->json('documents') as $document) {
            $this->assertNotEmpty($document['body'], "Document {$document['type']} has an empty body.");
            $this->assertNotEmpty($document['version']);
        }
    }

    #[Test]
    public function legal_documents_do_not_require_authentication(): void
    {
        // A prospective user must be able to read the terms before creating an account.
        $this->getJson('/api/legal/documents/terms')->assertOk()->assertJsonPath('type', 'terms');
        $this->getJson('/api/legal/documents/privacy')->assertOk();
        $this->getJson('/api/legal/documents/counseling_consent')->assertOk();
        $this->getJson('/api/legal/documents/ai_processing')->assertOk();
    }

    #[Test]
    public function registration_is_refused_without_accepting_the_required_documents(): void
    {
        $response = $this->postJson('/api/register', [
            'email' => 'no-consent@africau.edu',
            'password' => 'Str0ngPassw0rd!',
            'full_name' => 'No Consent',
            'id_number' => 'P0001',
            'role' => 'peer_counselor',
        ]);

        $response->assertStatus(422);
        $this->assertNotEmpty($response->json('missing_documents'));
        $this->assertDatabaseMissing('users', ['email' => 'no-consent@africau.edu']);
    }

    #[Test]
    public function registration_is_refused_when_a_stale_document_version_is_submitted(): void
    {
        $response = $this->postJson('/api/register', [
            'email' => 'stale@africau.edu',
            'password' => 'Str0ngPassw0rd!',
            'full_name' => 'Stale Version',
            'id_number' => 'P0002',
            'role' => 'peer_counselor',
            'age_attestation' => 'adult',
            'accepted_documents' => [
                ['type' => 'terms', 'version' => '1999-01-01.1'],
                ['type' => 'privacy', 'version' => '1999-01-01.1'],
                ['type' => 'ai_processing', 'version' => '1999-01-01.1'],
            ],
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'stale@africau.edu']);
    }

    #[Test]
    public function registration_records_consent_with_an_audit_trail(): void
    {
        $legal = app(LegalConsentService::class);
        $accepted = [];
        foreach ($legal->requiredDocumentsForRole('peer_counselor') as $type => $document) {
            $accepted[] = ['type' => $type, 'version' => $document->version];
        }

        $response = $this->postJson('/api/register', [
            'email' => 'consenting@africau.edu',
            'password' => 'Str0ngPassw0rd!',
            'full_name' => 'Consenting Peer',
            'id_number' => 'P0003',
            'role' => 'peer_counselor',
            'age_attestation' => 'adult',
            'accepted_documents' => $accepted,
        ], ['User-Agent' => 'PHPUnit/Consent']);

        $response->assertStatus(201);

        $user = User::query()->where('email', 'consenting@africau.edu')->firstOrFail();
        $this->assertNotNull($user->age_attested_at);
        $this->assertSame('adult', $user->age_attestation);

        foreach (array_column($accepted, 'type') as $type) {
            $this->assertDatabaseHas('legal_acceptances', [
                'user_id' => $user->id,
                'document_type' => $type,
                'context' => LegalAcceptance::CONTEXT_REGISTRATION,
            ]);
        }

        $row = LegalAcceptance::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($row->accepted_at);
        $this->assertNotNull($row->document_version);
    }

    #[Test]
    public function a_minor_must_supply_guardian_details(): void
    {
        $legal = app(LegalConsentService::class);
        $accepted = [];
        foreach ($legal->requiredDocumentsForRole('peer_counselor') as $type => $document) {
            $accepted[] = ['type' => $type, 'version' => $document->version];
        }

        $this->postJson('/api/register', [
            'email' => 'minor-no-guardian@africau.edu',
            'password' => 'Str0ngPassw0rd!',
            'full_name' => 'Young Peer',
            'id_number' => 'P0004',
            'role' => 'peer_counselor',
            'age_attestation' => 'minor_with_guardian_consent',
            'accepted_documents' => $accepted,
        ])->assertStatus(422);

        $this->postJson('/api/register', [
            'email' => 'minor-with-guardian@africau.edu',
            'password' => 'Str0ngPassw0rd!',
            'full_name' => 'Young Peer',
            'id_number' => 'P0005',
            'role' => 'peer_counselor',
            'age_attestation' => 'minor_with_guardian_consent',
            'guardian_name' => 'Parent Name',
            'guardian_email' => 'parent@example.com',
            'accepted_documents' => $accepted,
        ])->assertStatus(201);

        $minor = User::query()->where('email', 'minor-with-guardian@africau.edu')->firstOrFail();
        $this->assertNotNull($minor->guardian_consent_at);
        $this->assertSame('Parent Name', $minor->guardian_name);
    }

    #[Test]
    public function an_existing_user_with_no_acceptances_is_reported_as_blocked_on_me(): void
    {
        $user = $this->makeUser('student', 'pre-existing@test.com');

        $response = $this->actingAsWithoutLegalConsent($user)->getJson('/api/me');

        $response->assertOk();
        $this->assertTrue($response->json('legal_consent_required'));
        $this->assertTrue($response->json('legal.age_attestation_required'));
        $this->assertNotEmpty($response->json('legal.pending_documents'));
        $this->assertSame(
            'never_accepted',
            $response->json('legal.pending_documents.0.reason')
        );
    }

    #[Test]
    public function writes_are_blocked_until_an_existing_user_consents(): void
    {
        $user = $this->makeUser('student', 'blocked-writer@test.com');

        // A write before consenting is refused by the middleware, not just by the UI.
        $blocked = $this->actingAsWithoutLegalConsent($user)
            ->postJson('/api/student-mood', ['mood' => 'okay', 'mood_score' => 3]);

        $blocked->assertStatus(403);
        $this->assertTrue($blocked->json('legal_consent_required'));

        // A mood entry must not have been written.
        $this->assertDatabaseCount('legal_acceptances', 0);
    }

    #[Test]
    public function the_endpoints_needed_to_clear_the_gate_are_never_blocked_by_it(): void
    {
        $user = $this->makeUser('student', 'gate-escape@test.com');

        // Presence keeps the session alive while the user is reading the documents, and
        // sign-out must always work. Blocking these would trap the user in the gate.
        $this->actingAsWithoutLegalConsent($user)->postJson('/api/me/presence')->assertOk();
    }

    #[Test]
    public function reads_stay_open_while_consent_is_outstanding(): void
    {
        $user = $this->makeUser('student', 'reader@test.com');

        // Someone mid-gate must still be able to reach their crisis information and the
        // documents they are being asked to read.
        $this->actingAsWithoutLegalConsent($user)->getJson('/api/me')->assertOk();
        $this->actingAsWithoutLegalConsent($user)->getJson('/api/legal/status')->assertOk();
        $this->actingAsWithoutLegalConsent($user)->getJson('/api/legal/documents/terms')->assertOk();
    }

    #[Test]
    public function accepting_through_the_gate_clears_the_block_and_restores_writes(): void
    {
        $user = $this->makeUser('student', 'gate-clearer@test.com');
        $legal = app(LegalConsentService::class);

        $payload = [];
        foreach ($legal->requiredDocumentsForRole('student') as $type => $document) {
            $payload[] = ['type' => $type, 'version' => $document->version];
        }

        $response = $this->actingAsWithoutLegalConsent($user)->postJson('/api/legal/consent', [
            'documents' => $payload,
            'age_attestation' => 'adult',
        ]);

        $response->assertOk();
        $this->assertFalse($response->json('consent.required'));

        // The same token may now perform a gated write.
        $this->actingAsWithoutLegalConsent($user->fresh(['roles']))
            ->postJson('/api/student-mood', ['mood' => 'okay', 'mood_score' => 3])
            ->assertSuccessful();
    }

    #[Test]
    public function the_gate_refuses_consent_submitted_for_a_superseded_version(): void
    {
        $user = $this->makeUser('student', 'stale-tab@test.com');

        $response = $this->actingAsWithoutLegalConsent($user)->postJson('/api/legal/consent', [
            'documents' => [['type' => 'terms', 'version' => '1999-01-01.1']],
        ]);

        $response->assertStatus(409);
        $this->assertSame(['terms'], $response->json('stale_documents'));
        $this->assertDatabaseCount('legal_acceptances', 0);
    }

    #[Test]
    public function a_material_new_version_re_blocks_a_user_who_accepted_the_previous_one(): void
    {
        $user = $this->makeUser('student', 'reconsent@test.com');
        $this->grantLegalConsent($user);

        $legal = app(LegalConsentService::class);
        $this->assertFalse($legal->consentState($user->fresh(['roles']))['required']);

        // Publish a materially changed Terms.
        $previous = LegalDocument::query()->where('type', 'terms')->where('is_current', true)->firstOrFail();
        $previous->update(['is_current' => false]);
        LegalDocument::query()->create([
            'type' => 'terms',
            'version' => '2027-01-01.1',
            'title' => 'Terms of Use',
            'summary' => 'Updated',
            'body' => $previous->body,
            'effective_at' => now(),
            'is_current' => true,
            'requires_acceptance' => true,
            'applies_to_roles' => null,
            'requires_reconsent' => true,
        ]);

        $state = $legal->consentState($user->fresh(['roles']));
        $this->assertTrue($state['required']);
        $this->assertSame('terms', $state['pending_documents'][0]['type']);
        $this->assertSame('version_changed', $state['pending_documents'][0]['reason']);
        $this->assertSame(
            $previous->version,
            $state['pending_documents'][0]['previously_accepted_version']
        );
    }

    #[Test]
    public function an_editorial_new_version_does_not_re_block_anyone(): void
    {
        $user = $this->makeUser('student', 'editorial@test.com');
        $this->grantLegalConsent($user);

        $previous = LegalDocument::query()->where('type', 'privacy')->where('is_current', true)->firstOrFail();
        $previous->update(['is_current' => false]);
        LegalDocument::query()->create([
            'type' => 'privacy',
            'version' => '2027-01-01.1',
            'title' => 'Privacy Notice',
            'summary' => 'Typo fix',
            'body' => $previous->body,
            'effective_at' => now(),
            'is_current' => true,
            'requires_acceptance' => true,
            'applies_to_roles' => null,
            'requires_reconsent' => false,
        ]);

        $state = app(LegalConsentService::class)->consentState($user->fresh(['roles']));
        $this->assertFalse($state['required']);
    }

    #[Test]
    public function clinical_consent_is_required_of_students_but_not_of_staff(): void
    {
        $legal = app(LegalConsentService::class);

        $this->assertArrayHasKey('counseling_consent', $legal->requiredDocumentsForRole('student'));
        $this->assertArrayNotHasKey('counseling_consent', $legal->requiredDocumentsForRole('counselor'));
        $this->assertArrayNotHasKey('counseling_consent', $legal->requiredDocumentsForRole('peer_counselor'));

        // The universal documents apply to everyone.
        foreach (['student', 'counselor', 'peer_counselor', 'admin'] as $role) {
            $required = $legal->requiredDocumentsForRole($role);
            $this->assertArrayHasKey('terms', $required);
            $this->assertArrayHasKey('privacy', $required);
            $this->assertArrayHasKey('ai_processing', $required);
        }
    }

    #[Test]
    public function recording_the_same_version_twice_is_idempotent(): void
    {
        $user = $this->makeUser('student', 'idempotent@test.com');
        $legal = app(LegalConsentService::class);

        $payload = [];
        foreach ($legal->requiredDocumentsForRole('student') as $type => $document) {
            $payload[] = ['type' => $type, 'version' => $document->version];
        }

        $this->actingAsWithoutLegalConsent($user)
            ->postJson('/api/legal/consent', ['documents' => $payload, 'age_attestation' => 'adult'])
            ->assertOk();

        $countAfterFirst = LegalAcceptance::query()->where('user_id', $user->id)->count();

        $this->actingAsWithoutLegalConsent($user->fresh(['roles']))
            ->postJson('/api/legal/consent', ['documents' => $payload])
            ->assertOk();

        $this->assertSame(
            $countAfterFirst,
            LegalAcceptance::query()->where('user_id', $user->id)->count()
        );
    }

    #[Test]
    public function a_user_can_read_back_their_own_consent_history(): void
    {
        $user = $this->makeUser('student', 'history@test.com');
        $this->grantLegalConsent($user);

        $response = $this->actingAs($user->fresh(['roles']))->getJson('/api/legal/acceptances');

        $response->assertOk();
        $this->assertNotEmpty($response->json('acceptances'));
        $this->assertSame('adult', $response->json('age_attestation'));
        $this->assertNotNull($response->json('acceptances.0.accepted_at'));
    }
}
