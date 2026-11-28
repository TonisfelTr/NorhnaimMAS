<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ClinicNurse extends Pivot
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ENDED = 'ended';

    public const SOURCE_LEGACY = 'legacy';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_INVITATION = 'invitation';
    public const SOURCE_SELF_REQUEST = 'self_request';
    public const SOURCE_ADMIN_IMPORT = 'admin_import';

    protected $table = 'clinic_nurses';
    protected $guarded = [];
    public $incrementing = true;
    public $timestamps = true;

    protected $casts = [
        'is_primary' => 'boolean',
        'started_at' => 'date',
        'ended_at' => 'date',
        'accepted_at' => 'datetime',
    ];

    public function nurse(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'nurse_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class, 'clinic_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
