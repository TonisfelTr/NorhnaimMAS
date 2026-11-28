<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class MedicalOrganizationLicense extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_EXPIRED = 'expired';

    public const MEDIA_COLLECTION_LICENSE_DOCUMENT = 'license_document';

    protected $table = 'medical_organization_licenses';

    protected $guarded = [];

    protected $casts = [
        'issued_at' => 'date',
        'valid_until' => 'date',
        'verification_payload' => 'array',
        'verified_at' => 'datetime',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::MEDIA_COLLECTION_LICENSE_DOCUMENT)
            ->useDisk('local')
            ->singleFile()
            ->acceptsMimeTypes([
                'application/pdf',
                'image/jpeg',
                'image/png',
            ]);
    }

    public function licenseDocument(): ?Media
    {
        return $this->getFirstMedia(self::MEDIA_COLLECTION_LICENSE_DOCUMENT);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(MedicalOrganization::class, 'medical_organization_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    public function clinicAssignments(): HasMany
    {
        return $this->hasMany(
            MedicalOrganizationLicenseClinic::class,
            'medical_organization_license_id'
        );
    }

    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(
            Clinic::class,
            'medical_organization_license_clinics',
            'medical_organization_license_id',
            'clinic_id'
        )
            ->using(MedicalOrganizationLicenseClinic::class)
            ->withPivot([
                'id',
                'medical_organization_id',
                'activity_address',
                'activity_types',
            ])
            ->withTimestamps();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}
