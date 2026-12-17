<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LegalDocument extends Model
{
    use HasFactory;

    public const TYPE_TERMS = 'terms';

    public const TYPE_PRIVACY = 'privacy';

    public const TYPE_COUNSELING_CONSENT = 'counseling_consent';

    public const TYPE_AI_PROCESSING = 'ai_processing';

    /** Every document type the platform knows about, in the order they should be presented. */
    public const TYPES = [
        self::TYPE_TERMS,
        self::TYPE_PRIVACY,
        self::TYPE_COUNSELING_CONSENT,
        self::TYPE_AI_PROCESSING,
    ];

    protected $fillable = [
        'type',
        'version',
        'title',
        'summary',
        'body',
        'effective_at',
        'is_current',
        'requires_acceptance',
        'applies_to_roles',
        'requires_reconsent',
    ];

    protected $casts = [
        'effective_at' => 'datetime',
        'is_current' => 'boolean',
        'requires_acceptance' => 'boolean',
        'requires_reconsent' => 'boolean',
        'applies_to_roles' => 'array',
    ];

    public function acceptances()
    {
        return $this->hasMany(LegalAcceptance::class);
    }

    /** Does this document have to be accepted by someone holding the given role? */
    public function appliesToRole(?string $role): bool
    {
        if (! $this->requires_acceptance) {
            return false;
        }

        $roles = $this->applies_to_roles;
        if (empty($roles) || ! is_array($roles)) {
            return true;
        }

        return $role !== null && in_array($role, $roles, true);
    }

    /** Metadata only — safe to list without shipping the whole body. */
    public function toSummaryArray(): array
    {
        return [
            'type' => $this->type,
            'version' => $this->version,
            'title' => $this->title,
            'summary' => $this->summary,
            'effective_at' => optional($this->effective_at)->toIso8601String(),
            'requires_acceptance' => $this->requires_acceptance,
            'applies_to_roles' => $this->applies_to_roles,
        ];
    }

    public function toFullArray(): array
    {
        return $this->toSummaryArray() + ['body' => $this->body];
    }
}
