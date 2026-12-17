<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LegalAcceptance extends Model
{
    use HasFactory;

    public const CONTEXT_REGISTRATION = 'registration';

    public const CONTEXT_CONSENT_GATE = 'consent_gate';

    public const CONTEXT_RECONSENT = 'reconsent';

    protected $fillable = [
        'user_id',
        'legal_document_id',
        'document_type',
        'document_version',
        'document_title',
        'context',
        'accepted_at',
        'ip_address',
        'user_agent',
        'superseded_at',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
        'superseded_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function document()
    {
        return $this->belongsTo(LegalDocument::class, 'legal_document_id');
    }
}
