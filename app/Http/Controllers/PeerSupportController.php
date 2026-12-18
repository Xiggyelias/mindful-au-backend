<?php

namespace App\Http\Controllers;

use App\Models\CounselingSession;
use App\Models\Escalation;
use App\Models\Message;
use App\Models\PeerAssignment;
use App\Models\Profile;
use App\Services\LiveKitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PeerSupportController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $profile = Profile::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['peer_available' => true]
        );

        $activeChats = CounselingSession::query()
            ->where('peer_counselor_id', $user->id)
            ->where('assigned_role', 'peer_counselor')
            ->where('session_type', 'chat')
            ->whereIn('status', ['pending', 'active'])
            ->count();

        $assignedSessionIds = PeerAssignment::query()
            ->where('peer_counselor_id', $user->id)
            ->pluck('session_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $directSessionIds = CounselingSession::query()
            ->where('peer_counselor_id', $user->id)
            ->where('session_type', 'chat')
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $chatHistoryCount = count(array_unique(array_filter(array_merge($assignedSessionIds, $directSessionIds))));

        $escalatedCases = Escalation::query()
            ->where('escalated_by', $user->id)
            ->count();

        $urgentFlags = Escalation::query()
            ->where('escalated_by', $user->id)
            ->whereIn('escalation_type', ['urgent_flag', 'panic'])
            ->count();

        $activeSpatialLounge = null;
        $recentSessions = CounselingSession::query()
            ->where('peer_counselor_id', $user->id)
            ->where('assigned_role', 'peer_counselor')
            ->where('session_type', 'chat')
            ->whereIn('status', ['pending', 'active'])
            ->with(['student.profile'])
            ->latest('updated_at')
            ->limit(8)
            ->get()
            ->map(function (CounselingSession $session) use (&$activeSpatialLounge) {
                $displayName = $this->resolveStudentLabelForPeer($session);
                $loungeState = Cache::get("spatial_lounge_session_{$session->id}");
                $isLoungeActive = ! empty($loungeState['active']);

                if ($isLoungeActive && $activeSpatialLounge === null) {
                    $activeSpatialLounge = [
                        'session_id' => (int) $session->id,
                        'student_name' => $displayName,
                        'requested_at' => $loungeState['requested_at'] ?? null,
                    ];
                }

                return [
                    'id' => $session->id,
                    'student_label' => $displayName,
                    'status' => $session->status,
                    'session_type' => $session->session_type,
                    'spatial_lounge_active' => $isLoungeActive,
                    'updated_at' => $session->updated_at,
                ];
            });

        if ($activeSpatialLounge === null) {
            $otherSessions = CounselingSession::query()
                ->where('peer_counselor_id', $user->id)
                ->where('assigned_role', 'peer_counselor')
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->with(['student.profile'])
                ->get();
            foreach ($otherSessions as $other) {
                $lState = Cache::get("spatial_lounge_session_{$other->id}");
                if (! empty($lState['active'])) {
                    $activeSpatialLounge = [
                        'session_id' => (int) $other->id,
                        'student_name' => $this->resolveStudentLabelForPeer($other),
                        'requested_at' => $lState['requested_at'] ?? null,
                    ];
                    break;
                }
            }
        }

        return response()->json([
            'availability' => (bool) $profile->peer_available,
            'stats' => [
                'active_chats' => $activeChats,
                'chat_history_count' => $chatHistoryCount,
                'escalated_cases' => $escalatedCases,
                'urgent_flags' => $urgentFlags,
            ],
            'recent_sessions' => $recentSessions,
            'active_spatial_lounge' => $activeSpatialLounge,
        ]);
    }

    public function escalations(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $rows = Escalation::query()
            ->where('escalated_by', $user->id)
            ->with(['session.student.profile', 'escalatedToUser.profile'])
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(function (Escalation $escalation) {
                $session = $escalation->session;
                $studentLabel = $session
                    ? $this->resolveStudentLabelForPeer($session)
                    : 'Anonymous User';

                return [
                    'id' => $escalation->id,
                    'session_id' => $escalation->session_id,
                    'student_label' => $studentLabel,
                    'escalation_type' => $escalation->escalation_type,
                    'severity' => $escalation->severity,
                    'reason' => $escalation->reason,
                    'escalated_to' => $escalation->escalatedToUser?->profile?->full_name
                        ?: $escalation->escalatedToUser?->email,
                    'created_at' => $escalation->created_at,
                ];
            });

        return response()->json($rows);
    }

    private function resolveStudentLabelForPeer(CounselingSession $session): string
    {
        $studentProfile = $session->student?->profile;
        $liveProfileAnon = $studentProfile !== null ? (bool) $studentProfile->anonymous_mode : null;
        $isAnonymous = $liveProfileAnon !== null ? $liveProfileAnon : (bool) $session->is_anonymous;

        if ($isAnonymous && $session->identity_revealed_at === null) {
            return 'Anonymous User';
        }

        return $studentProfile?->full_name
            ?: ($session->student?->email ?: "Student_#{$session->student_id}");
    }

    public function setAvailability(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'available' => 'required|boolean',
        ]);

        $profile = Profile::query()->firstOrCreate(['user_id' => $user->id]);
        $profile->peer_available = (bool) $validated['available'];
        $profile->save();

        return response()->json([
            'message' => 'Availability updated',
            'available' => (bool) $profile->peer_available,
        ]);
    }

    public function allEscalations(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('admin') && ! $user->hasRole('counselor')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $query = Escalation::query()
            ->with(['session.student.profile', 'escalatedByUser.profile', 'escalatedToUser.profile'])
            ->latest('id');

        if (! $user->hasRole('admin')) {
            $query->where(function ($q) use ($user) {
                $q->where('escalated_to', $user->id)
                    ->orWhere('escalated_by', $user->id);
            });
        }

        $rows = $query->limit(200)->get()->map(function (Escalation $escalation) {
            $session = $escalation->session;
            $student = $session?->student;
            $studentName = $student?->profile?->full_name ?: ($student?->email ?: "Student #{$session?->student_id}");

            $escalatedByName = $escalation->escalatedByUser?->profile?->full_name
                ?: ($escalation->escalatedByUser?->email ?: 'Peer Counselor');

            $metadata = is_array($escalation->metadata) ? $escalation->metadata : [];
            $resolvedAt = $metadata['resolved_at'] ?? null;

            return [
                'id' => $escalation->id,
                'session_id' => $escalation->session_id,
                'student_id' => $session?->student_id,
                'student_name' => $studentName,
                'escalated_by_id' => $escalation->escalated_by,
                'escalated_by_name' => $escalatedByName,
                'escalated_to' => $escalation->escalatedToUser?->profile?->full_name ?: $escalation->escalatedToUser?->email,
                'escalation_type' => $escalation->escalation_type,
                'severity' => $escalation->severity,
                'reason' => $escalation->reason,
                'resolved' => ! empty($resolvedAt),
                'resolved_at' => $resolvedAt,
                'created_at' => $escalation->created_at,
            ];
        });

        return response()->json($rows);
    }

    public function resolveEscalation(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('admin') && ! $user->hasRole('counselor')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $escalation = Escalation::findOrFail($id);
        $metadata = is_array($escalation->metadata) ? $escalation->metadata : [];
        $metadata['resolved_at'] = now()->toISOString();
        $metadata['resolved_by'] = $user->id;
        $escalation->metadata = $metadata;
        $escalation->save();

        return response()->json([
            'message' => 'Escalation marked as resolved.',
            'escalation' => $escalation,
        ]);
    }

    /**
     * Mint a token for the Peer Spatial Audio Heart-to-Heart Lounge.
     */
    public function spatialLoungeToken(Request $request, LiveKitService $livekit): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized. Access restricted to peer counselors only.'], 403);
        }

        $validated = $request->validate([
            'room' => 'sometimes|string|max:100',
            'name' => 'sometimes|string|max:100',
            'avatar' => 'sometimes|string|max:50',
        ]);

        $roomName = $validated['room'] ?? 'peer-spatial-lounge';
        $alias = $validated['name'] ?? ($user->profile?->full_name ?: ($user->email ? explode('@', $user->email)[0] : 'Peer '.$user->id));
        $role = 'peer_counselor';

        if (! $livekit->isConfigured()) {
            return response()->json([
                'success' => true,
                'mode' => 'simulated',
                'url' => null,
                'token' => null,
                'room' => $roomName,
                'user' => [
                    'id' => (int) $user->id,
                    'identity' => LiveKitService::loungeIdentity((int) $user->id, $role),
                    'name' => $alias,
                    'role' => $role,
                    'avatar' => $validated['avatar'] ?? 'dino-green',
                ],
            ]);
        }

        $token = $livekit->mintLoungeToken(
            $roomName,
            (int) $user->id,
            $alias,
            $role,
            7200
        );

        return response()->json([
            'success' => true,
            'mode' => 'livekit',
            'url' => $livekit->url(),
            'token' => $token,
            'room' => $roomName,
            'user' => [
                'id' => (int) $user->id,
                'identity' => LiveKitService::loungeIdentity((int) $user->id, $role),
                'name' => $alias,
                'role' => $role,
                'avatar' => $validated['avatar'] ?? 'dino-green',
            ],
        ]);
    }

    /**
     * Peer Counselor requests a private 1-on-1 Spatial Lounge session with their assigned student.
     */
    public function requestSessionSpatialLounge(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $session = CounselingSession::with(['student.profile', 'peerCounselor.profile'])->findOrFail($id);

        if ((int) $session->peer_counselor_id !== (int) $user->id || $session->assigned_role !== 'peer_counselor') {
            return response()->json(['message' => 'Unauthorized. Only the assigned peer counselor can request the spatial lounge.'], 403);
        }

        if (in_array((string) $session->status, ['completed', 'cancelled'], true)) {
            return response()->json(['message' => 'Cannot request spatial lounge for closed sessions.'], 422);
        }

        // Cache the active spatial lounge request for this session
        Cache::put("spatial_lounge_session_{$session->id}", [
            'active' => true,
            'session_id' => (int) $session->id,
            'requested_by' => (int) $user->id,
            'requested_at' => now()->toIso8601String(),
        ], now()->addHours(6));

        // A fresh invitation supersedes any earlier decline, so the counselor's waiting
        // panel stops reporting "declined" the moment they ask again.
        Cache::forget("spatial_lounge_declined_{$session->id}");

        // Only post a new in-chat invitation if one wasn't already sent recently,
        // avoiding duplicate stacked invite bubbles when reopening or re-linking.
        $recentInvite = Message::query()
            ->where('session_id', $session->id)
            ->where('sender_id', $user->id)
            ->where('content', 'like', '%Heart-to-Heart Spatial Lounge opened%')
            ->where('created_at', '>=', now()->subMinutes(5))
            ->exists();

        if (! $recentInvite) {
            $inviteText = 'Heart-to-Heart Spatial Lounge opened. Click "Enter Spatial Lounge" to talk in our private 2D audio meadow.';
            Message::create([
                'session_id' => $session->id,
                'case_id' => $session->id,
                'sender_id' => $user->id,
                'sender_role' => 'peer_counselor',
                'content' => $inviteText,
            ]);
        }

        return response()->json([
            'success' => true,
            'active' => true,
            'session_id' => (int) $session->id,
            'room' => "spatial-session-{$session->id}",
            'message' => 'Spatial lounge requested successfully.',
        ]);
    }

    /**
     * Get Spatial Lounge active status for a specific assigned session.
     */
    public function sessionSpatialLoungeStatus(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $session = CounselingSession::findOrFail($id);

        $isPeer = (int) $session->peer_counselor_id === (int) $user->id && $session->assigned_role === 'peer_counselor';
        $isStudent = (int) $session->student_id === (int) $user->id;

        if (! $isPeer && ! $isStudent) {
            return response()->json(['message' => 'Unauthorized for this session.'], 403);
        }

        $loungeState = Cache::get("spatial_lounge_session_{$session->id}");
        $declined = Cache::get("spatial_lounge_declined_{$session->id}");

        return response()->json([
            'session_id' => (int) $session->id,
            'active' => ! empty($loungeState['active']),
            'requested_at' => $loungeState['requested_at'] ?? null,
            'declined_at' => $declined['declined_at'] ?? null,
            'is_peer_assigned' => $session->assigned_role === 'peer_counselor' && (int) $session->peer_counselor_id > 0,
            'can_request' => $isPeer && ! in_array((string) $session->status, ['completed', 'cancelled'], true),
        ]);
    }

    /**
     * Cancel or close an active Spatial Lounge invitation for a session.
     */
    public function cancelSessionSpatialLounge(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $session = CounselingSession::findOrFail($id);

        $isPeer = (int) $session->peer_counselor_id === (int) $user->id && $session->assigned_role === 'peer_counselor';
        $isStudent = (int) $session->student_id === (int) $user->id;

        if (! $isPeer && ! $isStudent && ! $user->hasRole('admin')) {
            return response()->json(['message' => 'Unauthorized for this session.'], 403);
        }

        Cache::forget("spatial_lounge_session_{$session->id}");

        // The same endpoint serves two very different intents, and the counselor needs to
        // be able to tell them apart: when the student clears the invitation they have
        // declined it, so record that for the counselor's waiting panel. The counselor
        // withdrawing their own invitation wipes the record instead.
        if ($isStudent && ! $isPeer) {
            Cache::put("spatial_lounge_declined_{$session->id}", [
                'declined_at' => now()->toIso8601String(),
                'declined_by' => (int) $user->id,
            ], now()->addMinutes(30));
        } else {
            Cache::forget("spatial_lounge_declined_{$session->id}");
        }

        return response()->json([
            'success' => true,
            'active' => false,
            'declined' => $isStudent && ! $isPeer,
            'session_id' => (int) $session->id,
            'message' => 'Spatial lounge invitation cancelled successfully.',
        ]);
    }

    /**
     * Cancel all active Spatial Lounge invitations initiated by the peer counselor.
     */
    public function cancelAllPeerSpatialLounges(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $sessions = CounselingSession::query()
            ->where('peer_counselor_id', $user->id)
            ->where('assigned_role', 'peer_counselor')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->get();

        $cleared = 0;
        foreach ($sessions as $session) {
            if (Cache::has("spatial_lounge_session_{$session->id}")) {
                Cache::forget("spatial_lounge_session_{$session->id}");
                $cleared++;
            }
        }

        return response()->json([
            'success' => true,
            'active' => false,
            'cleared_count' => $cleared,
            'message' => 'All active spatial lounge invitations cancelled.',
        ]);
    }

    /**
     * Mint a token for the private 1-on-1 Spatial Lounge between the assigned peer counselor and student.
     */
    public function sessionSpatialLoungeToken(Request $request, string $id, LiveKitService $livekit): JsonResponse
    {
        $user = $request->user();
        $session = CounselingSession::with(['student.profile', 'peerCounselor.profile'])->findOrFail($id);

        $isPeer = (int) $session->peer_counselor_id === (int) $user->id && $session->assigned_role === 'peer_counselor';
        $isStudent = (int) $session->student_id === (int) $user->id;

        if (! $isPeer && ! $isStudent) {
            return response()->json(['message' => 'Unauthorized. This spatial lounge is exclusively for the assigned peer counselor and student.'], 403);
        }

        // The meadow is the counselor's room to open. Until they have invited this
        // student there is nothing for the student to join, and minting them a token
        // anyway would let anyone who kept the URL walk into a counselor's private
        // space uninvited. The UI gate alone is cosmetic; this is the real one.
        if ($isStudent) {
            $loungeState = Cache::get("spatial_lounge_session_{$session->id}");
            if (empty($loungeState['active'])) {
                return response()->json([
                    'message' => 'This meadow is not open. Your peer counselor has not invited you in yet.',
                    'code' => 'lounge_not_open',
                ], 409);
            }
        }

        $validated = $request->validate([
            'avatar' => 'sometimes|string|in:dino-green,dino-blue,dino-red,fox-amber,owl-violet,panda-emerald',
            'explicit_avatar' => 'sometimes|boolean',
        ]);

        $roomName = "spatial-session-{$session->id}";
        $role = $isPeer ? 'peer_counselor' : 'student';

        $peerUser = $session->peerCounselor;
        $studentUser = $session->student;

        $peerName = $peerUser?->profile?->full_name ?: ($peerUser?->email ? explode('@', $peerUser->email)[0] : 'Peer Counselor');
        $studentName = $session->is_anonymous
            ? 'Anonymous Student'
            : ($studentUser?->profile?->full_name ?: ($studentUser?->email ? explode('@', $studentUser->email)[0] : 'Student'));

        $myName = $isPeer ? $peerName : $studentName;
        $partnerName = $isPeer ? $studentName : $peerName;
        $partnerId = $isPeer ? (int) $session->student_id : (int) $session->peer_counselor_id;
        $partnerRole = $isPeer ? 'student' : 'peer_counselor';

        $avatarsCacheKey = "spatial_lounge_avatars_{$session->id}";
        $cachedAvatars = Cache::get($avatarsCacheKey, []);
        if (! is_array($cachedAvatars)) {
            $cachedAvatars = [];
        }
        $myAvatarDefault = $isPeer ? 'dino-blue' : 'dino-green';
        $partnerAvatarDefault = $isPeer ? 'dino-green' : 'dino-blue';

        if (! empty($validated['avatar']) && ! empty($validated['explicit_avatar'])) {
            $cachedAvatars[(int) $user->id] = $validated['avatar'];
            Cache::put($avatarsCacheKey, $cachedAvatars, now()->addHours(6));
        }

        $myAvatar = (string) ($cachedAvatars[(int) $user->id] ?? $myAvatarDefault);
        $partnerAvatar = (string) ($cachedAvatars[$partnerId] ?? $partnerAvatarDefault);

        $token = null;
        if ($livekit->isConfigured()) {
            $token = $livekit->mintLoungeToken($roomName, (int) $user->id, $myName, $role, 7200);
        }

        return response()->json([
            'success' => true,
            'mode' => $livekit->isConfigured() ? 'livekit' : 'simulated',
            'url' => $livekit->isConfigured() ? $livekit->url() : null,
            'token' => $token,
            'room' => $roomName,
            'session_id' => (int) $session->id,
            'user' => [
                'id' => (int) $user->id,
                // Canonical lounge identity — matches the LiveKit room identity so the
                // client keys presence, data-channel moves and audio nodes under one id.
                'identity' => LiveKitService::loungeIdentity((int) $user->id, $role),
                'name' => $myName,
                'role' => $role,
                'avatar' => $myAvatar,
                'initial_x' => $isPeer ? 400 : 600,
                'initial_y' => 320,
            ],
            'assigned_partner' => [
                'id' => $partnerId,
                'identity' => LiveKitService::loungeIdentity($partnerId, $partnerRole),
                'name' => $partnerName,
                'role' => $partnerRole,
                'avatar' => $partnerAvatar,
                'initial_x' => $isPeer ? 600 : 400,
                'initial_y' => 320,
            ],
        ]);
    }

    /**
     * List all students assigned to this peer counselor with active/pending status and spatial lounge state.
     */
    public function assignedStudents(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('peer_counselor')) {
            return response()->json(['message' => 'Unauthorized. Access restricted to peer counselors.'], 403);
        }

        $sessions = CounselingSession::query()
            ->where('peer_counselor_id', $user->id)
            ->where('assigned_role', 'peer_counselor')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->with(['student.profile'])
            ->latest('updated_at')
            ->get()
            ->map(function (CounselingSession $session) {
                $displayName = $this->resolveStudentLabelForPeer($session);
                $loungeState = Cache::get("spatial_lounge_session_{$session->id}");
                $studentProfile = $session->student?->profile;

                return [
                    'session_id' => (int) $session->id,
                    'student_id' => (int) $session->student_id,
                    'student_name' => $displayName,
                    'is_anonymous' => (bool) $session->is_anonymous,
                    'status' => $session->status,
                    'spatial_lounge_active' => ! empty($loungeState['active']),
                    'requested_at' => $loungeState['requested_at'] ?? null,
                    'updated_at' => $session->updated_at?->toIso8601String(),
                    'last_seen_at' => $studentProfile?->last_seen_at?->toIso8601String(),
                ];
            });

        return response()->json($sessions);
    }

    /**
     * Check if any peer counselor has an active spatial lounge invitation for this student.
     */
    public function studentActiveSpatialLounge(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $sessions = CounselingSession::query()
            ->where('student_id', $user->id)
            ->where('assigned_role', 'peer_counselor')
            ->whereNotNull('peer_counselor_id')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->with(['peerCounselor.profile'])
            ->latest('updated_at')
            ->get();

        foreach ($sessions as $session) {
            $loungeState = Cache::get("spatial_lounge_session_{$session->id}");
            if (! empty($loungeState['active'])) {
                $peer = $session->peerCounselor;
                $peerName = $peer?->profile?->full_name ?: ($peer?->email ? explode('@', $peer->email)[0] : 'Peer Counselor');

                return response()->json([
                    'active' => true,
                    'session_id' => (int) $session->id,
                    'peer_name' => $peerName,
                    'peer_avatar' => 'dino-blue',
                    'requested_at' => $loungeState['requested_at'] ?? null,
                ]);
            }
        }

        return response()->json([
            'active' => false,
            'session_id' => null,
            'peer_name' => null,
        ]);
    }
}
