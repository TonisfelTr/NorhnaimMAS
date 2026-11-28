<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class RegistrationRequest extends Model
{
    public const TYPE_CLINIC = 'clinic';
    public const TYPE_DOCTOR = 'doctor';
    public const TYPE_PATIENT = 'patient';
    public const TYPE_PRIVATE_DOCTOR = 'private_doctor';
    public const TYPE_LABORANT = 'laborant';
    public const TYPE_REGISTRAR = 'registrar';
    public const TYPE_CLINIC_MEMBERSHIP = 'clinic_membership';

    public const STATUS_PENDING = 'pending';
    public const STATUS_DRAFT = 'draft';
    public const STATUS_MANUAL_REVIEW = 'manual_review';
    public const STATUS_AWAITING_CLINIC = 'awaiting_clinic';
    public const STATUS_CLINIC_CONFIRMED = 'clinic_confirmed';
    public const STATUS_PROFESSIONAL_CONFIRMED = 'professional_confirmed';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
