<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Laboratory extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ARCHIVED = 'archived';

    protected $guarded = [];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function staffMemberships(): HasMany
    {
        return $this->hasMany(LaboratoryStaffMembership::class);
    }

    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(
            LaboratoryStaff::class,
            'laboratory_staff_memberships',
            'laboratory_id',
            'laboratory_staff_id'
        )
            ->using(LaboratoryStaffMembership::class)
            ->withPivot([
                'id', 'status', 'is_primary', 'position_title',
                'employment_type', 'started_at', 'ended_at',
                'granted_by_user_id', 'accepted_at', 'source',
            ])
            ->withTimestamps();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(LaboratoryStaffInvitation::class);
    }
}
