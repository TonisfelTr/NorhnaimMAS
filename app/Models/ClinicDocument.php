<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

final class ClinicDocument extends Model implements HasMedia
{
    use InteractsWithMedia;

    public const KIND_MEDICAL_LICENSE = 'medical_license';
    public const KIND_REGISTRY_EXTRACT = 'registry_extract';
    public const KIND_AUTHORITY_DOCUMENT = 'authority_document';
    public const KIND_OTHER = 'other';

    public const STATUS_PENDING = 'pending';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    protected $guarded = [];

    protected $casts = [
        'issued_at' => 'date',
        'valid_until' => 'date',
        'reviewed_at' => 'datetime',
    ];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('document')
            ->singleFile()
            ->useDisk('local');
    }
}
