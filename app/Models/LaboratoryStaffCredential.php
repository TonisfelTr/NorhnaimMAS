<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

final class LaboratoryStaffCredential extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $guarded = [];

    protected $casts = [
        'issued_at' => 'date',
        'valid_until' => 'date',
        'verification_requested_at' => 'datetime',
        'verified_at' => 'datetime',
        'verification_payload' => 'array',
    ];

    public function laboratoryStaff(): BelongsTo
    {
        return $this->belongsTo(LaboratoryStaff::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('document')->singleFile()->useDisk('local');
    }
}
