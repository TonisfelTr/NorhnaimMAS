<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class LaboratoryStaffMembership extends Pivot
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ENDED = 'ended';

    public const SOURCE_LEGACY = 'legacy';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_INVITATION = 'invitation';
    public const SOURCE_SELF_REQUEST = 'self_request';
    public const SOURCE_ADMIN_IMPORT = 'admin_import';

    protected $table = 'laboratory_staff_memberships';
    protected $guarded = [];
    public $incrementing = true;
    public $timestamps = true;

    protected $casts = [
        'is_primary' => 'boolean',
        'started_at' => 'date',
        'ended_at' => 'date',
        'accepted_at' => 'datetime',
    ];

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function laboratoryStaff(): BelongsTo
    {
        return $this->belongsTo(LaboratoryStaff::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }
}
