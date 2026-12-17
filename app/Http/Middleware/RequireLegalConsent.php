<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\LegalConsentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side enforcement of outstanding legal agreements.
 *
 * The consent gate in the UI is what a user sees; this is what actually holds. Without it an
 * existing user — who, by definition, already has a working token from before the documents
 * existed — could simply keep calling the API and never agree to anything.
 *
 * Reads are deliberately left open so that someone who has not yet consented can still see
 * their crisis contacts and the documents themselves. Anything that creates, changes or sends
 * is blocked until they agree, with the exception of the endpoints needed to agree or to
 * leave.
 */
class RequireLegalConsent
{
    /**
     * Paths that must stay reachable while consent is outstanding, so the user is never
     * locked out of the very actions that resolve the block.
     */
    private const ALWAYS_ALLOWED = [
        'api/logout',
        'api/refresh',
        'api/me',
        'api/me/presence',
        'api/health',
        'api/ready',
        'api/legal/consent',
        'api/legal/status',
        'api/legal/acceptances',
    ];

    private const ALLOWED_PREFIXES = [
        'api/legal/',
        'api/auth/2fa',
        'api/auth/sessions',
    ];

    public function __construct(private readonly LegalConsentService $legal) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $this->legal->isAvailable()) {
            return $next($request);
        }

        if ($this->isAllowed($request)) {
            return $next($request);
        }

        // Only gate state-changing calls. A read-only request cannot create an obligation,
        // and blocking reads would hide the crisis contacts from a user mid-gate.
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $state = $this->legal->consentState($user);
        if (! $state['required']) {
            return $next($request);
        }

        return response()->json([
            'message' => 'Please review and accept the updated agreements before continuing.',
            'legal_consent_required' => true,
            'consent' => $state,
        ], 403);
    }

    private function isAllowed(Request $request): bool
    {
        $path = ltrim(trim($request->path()), '/');

        if (in_array($path, self::ALWAYS_ALLOWED, true)) {
            return true;
        }

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
