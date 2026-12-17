<?php

namespace Tests\Feature;

use App\Models\CounselingSession;
use App\Models\User;
use App\Models\UserRole;
use App\Services\LiveKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The spatial lounge runs two transports at once: a LiveKit room for audio, and Supabase
 * Realtime presence/broadcast for avatar positions. Both must key a participant under the
 * SAME id.
 *
 * When they disagree, position updates arrive under an id that has no audio node attached, so
 * walking towards someone changes nothing — spatial awareness silently stops working — and the
 * same person shows up as two avatars. These tests pin the contract that prevents that.
 */
class SpatialLoungeIdentityTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $peer;

    private User $counselor;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.livekit.url', 'http://localhost:7880');
        Config::set('services.livekit.key', 'devkey');
        Config::set('services.livekit.secret', 'secretsecretsecretsecretsecretsecret32');

        $this->student = User::factory()->create(['email' => 'spatial-student@test.com']);
        $this->peer = User::factory()->create(['email' => 'spatial-peer@test.com']);
        $this->counselor = User::factory()->create(['email' => 'spatial-counselor@test.com']);

        UserRole::query()->create(['user_id' => $this->student->id, 'role' => 'student', 'approved' => true]);
        UserRole::query()->create(['user_id' => $this->peer->id, 'role' => 'peer_counselor', 'approved' => true]);
        UserRole::query()->create(['user_id' => $this->counselor->id, 'role' => 'counselor', 'approved' => true]);
    }

    private function makeSession(): CounselingSession
    {
        return CounselingSession::create([
            'student_id' => $this->student->id,
            'counselor_id' => $this->counselor->id,
            'peer_counselor_id' => $this->peer->id,
            'assigned_role' => 'peer_counselor',
            'status' => 'active',
            'session_type' => 'chat',
        ]);
    }

    #[Test]
    public function lounge_identity_is_deterministic_and_role_scoped(): void
    {
        $this->assertSame('peer_counselor-7', LiveKitService::loungeIdentity(7, 'peer_counselor'));
        $this->assertSame('student-7', LiveKitService::loungeIdentity(7, 'student'));

        // Same input, same id: both clients derive the partner's id independently.
        $this->assertSame(
            LiveKitService::loungeIdentity(42, 'student'),
            LiveKitService::loungeIdentity(42, 'student')
        );
    }

    #[Test]
    public function the_session_token_exposes_the_canonical_identity_for_both_participants(): void
    {
        $session = $this->makeSession();

        $peerResponse = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token");

        $peerResponse->assertOk();
        $peerResponse->assertJsonPath('user.identity', "peer_counselor-{$this->peer->id}");
        $peerResponse->assertJsonPath('assigned_partner.identity', "student-{$this->student->id}");

        $studentResponse = $this->actingAs($this->student->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token");

        $studentResponse->assertOk();
        $studentResponse->assertJsonPath('user.identity', "student-{$this->student->id}");
        $studentResponse->assertJsonPath('assigned_partner.identity', "peer_counselor-{$this->peer->id}");
    }

    #[Test]
    public function each_side_sees_the_other_under_exactly_the_id_the_other_claims(): void
    {
        $session = $this->makeSession();

        $peer = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token")->json();
        $student = $this->actingAs($this->student->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token")->json();

        // This is the invariant the whole proximity model rests on.
        $this->assertSame($peer['assigned_partner']['identity'], $student['user']['identity']);
        $this->assertSame($student['assigned_partner']['identity'], $peer['user']['identity']);
        $this->assertSame($peer['room'], $student['room']);
    }

    #[Test]
    public function the_livekit_token_identity_matches_the_identity_in_the_response(): void
    {
        $session = $this->makeSession();

        $response = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token");

        $response->assertOk();
        $token = $response->json('token');
        $this->assertNotEmpty($token, 'LiveKit must be configured for this assertion to mean anything.');

        [, $payload] = explode('.', $token);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        // The client keys its audio nodes on the room identity; the response's `identity` is
        // what it keys presence on. If these ever diverge, proximity audio breaks.
        $this->assertSame($response->json('user.identity'), $claims['sub']);
    }

    #[Test]
    public function participants_spawn_apart_so_proximity_starts_out_of_the_clear_zone(): void
    {
        $session = $this->makeSession();

        $response = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token");

        $me = $response->json('user');
        $partner = $response->json('assigned_partner');

        $distance = sqrt(
            (($partner['initial_x'] - $me['initial_x']) ** 2)
            + (($partner['initial_y'] - $me['initial_y']) ** 2)
        );

        // 200 units apart, against a 160-unit hearing radius: "walk closer to hear each other"
        // has to be a real instruction, not decoration.
        $this->assertGreaterThan(160, $distance);
    }

    #[Test]
    public function the_generic_peer_lounge_token_also_carries_an_identity(): void
    {
        $response = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson('/api/peer/spatial-lounge/token', ['avatar' => 'dino-green']);

        $response->assertOk();
        $response->assertJsonPath('user.identity', "peer_counselor-{$this->peer->id}");
    }

    #[Test]
    public function an_unrelated_user_cannot_mint_a_token_for_someone_elses_lounge(): void
    {
        $session = $this->makeSession();

        $outsider = User::factory()->create(['email' => 'spatial-outsider@test.com']);
        UserRole::query()->create(['user_id' => $outsider->id, 'role' => 'student', 'approved' => true]);

        $this->actingAs($outsider->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token")
            ->assertStatus(403);
    }

    #[Test]
    public function an_anonymous_student_keeps_their_alias_in_the_lounge(): void
    {
        $session = $this->makeSession();
        $session->update(['is_anonymous' => true]);

        $response = $this->actingAs($this->peer->fresh(['roles']))
            ->postJson("/api/sessions/{$session->id}/spatial-lounge/token");

        $response->assertOk();
        // Anonymous mode must survive into the spatial lounge, not just the chat view.
        $response->assertJsonPath('assigned_partner.name', 'Anonymous Student');
    }
}
