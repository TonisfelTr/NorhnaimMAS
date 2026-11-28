<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LaboratoryStaff extends Model
{
    protected $table = 'laboratory_staff';
    protected $guarded = [];

    protected $casts = [
        'birth_at' => 'date',
        'registration_submitted_at' => 'datetime',
        'registration_reviewed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(LaboratoryStaffCredential::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(LaboratoryStaffMembership::class);
    }

    public function laboratories(): BelongsToMany
    {
        return $this->belongsToMany(
            Laboratory::class,
            'laboratory_staff_memberships',
            'laboratory_staff_id',
            'laboratory_id'
        )
            ->using(LaboratoryStaffMembership::class)
            ->withPivot([
                'id', 'status', 'is_primary', 'position_title',
                'employment_type', 'started_at', 'ended_at',
                'granted_by_user_id', 'accepted_at', 'source',
            ])
            ->withTimestamps();
    }

    public function activeLaboratories(): BelongsToMany
    {
        return $this->laboratories()
            ->wherePivot('status', LaboratoryStaffMembership::STATUS_ACTIVE);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(LaboratoryStaffInvitation::class);
    }
}
