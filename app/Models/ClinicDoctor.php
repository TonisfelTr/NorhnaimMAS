<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ClinicDoctor extends Pivot
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ENDED = 'ended';

    public const SOURCE_LEGACY = 'legacy';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_INVITATION = 'invitation';
    public const SOURCE_SELF_REQUEST = 'self_request';
    public const SOURCE_ADMIN_IMPORT = 'admin_import';

    protected $table = 'clinic_doctors';

    protected $guarded = [];

    public $incrementing = true;

    public $timestamps = true;

    protected $casts = [
        'is_primary' => 'boolean',
        'ready_for_telemedicine' => 'boolean',
        'started_at' => 'date',
        'ended_at' => 'date',
        'accepted_at' => 'datetime',
    ];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class, 'clinic_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopePrimary(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('is_primary', true);
    }
}
