<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One recorded refusal of one legal document.
 *
 * Kept separately from LegalAcceptance so neither table has to carry a "but actually no"
 * flag: an acceptance row always means yes, a declination row always means no.
 */
class LegalDeclination extends Model
{
    use HasFactory;

    /** Shown the agreements for the first time and said no. */
    public const CONTEXT_CONSENT_GATE = 'consent_gate';

    /** Had accepted an earlier version; said no to the new one. */
    public const CONTEXT_RECONSENT = 'reconsent';

    /** Had a live acceptance on file and took it back. */
    public const CONTEXT_WITHDRAWAL = 'withdrawal';

    protected $fillable = [
        'user_id',
        'document_type',
        'document_version',
        'document_title',
        'context',
        'declined_at',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'declined_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
