<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Clinic extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    public const TYPE_OUTPATIENT = 'outpatient';
    public const TYPE_INPATIENT = 'inpatient';

    public const PRICELIST_MODE_COMMON = 'common';
    public const PRICELIST_MODE_INDIVIDUAL = 'individual';

    public const INPATIENT_MODE_DAY = 'day';
    public const INPATIENT_MODE_NIGHT = 'night';
    public const INPATIENT_MODE_ROUND_THE_CLOCK = 'round_the_clock';

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime:d.m.Y H:i:s',
        'inpatient_working_hours' => 'array',
        'inpatient_visiting_hours' => 'array',
        'phones' => 'array',
        'services' => 'array',
    ];

    // Форматированная дата создания
    public function getCreatedAtAttribute($value): string
    {
        return Carbon::parse($value)->format('d.m.Y H:i:s');
    }

    /**
     * Legacy relation through doctors.clinic_id.
     *
     * Keep it while old application code is being migrated.
     * New code must use doctors() or doctorLinks().
     */
    public function doctor(): HasMany
    {
        return $this->hasMany(Doctor::class);
    }

    /**
     * All doctors linked to this clinic, regardless of relationship status.
     */
    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(
            Doctor::class,
            'clinic_doctors',
            'clinic_id',
            'doctor_id'
        )
            ->using(ClinicDoctor::class)
            ->withPivot([
                'id',
                'status',
                'is_primary',
                'position_title',
                'employment_type',
                'ready_for_telemedicine',
                'started_at',
                'ended_at',
                'created_by_user_id',
                'accepted_at',
                'source',
            ])
            ->withTimestamps();
    }

    public function activeDoctors(): BelongsToMany
    {
        return $this->doctors()
            ->wherePivot('status', ClinicDoctor::STATUS_ACTIVE);
    }

    public function doctorLinks(): HasMany
    {
        return $this->hasMany(ClinicDoctor::class, 'clinic_id');
    }

    public function medicalOrganization(): BelongsTo
    {
        return $this->belongsTo(MedicalOrganization::class, 'medical_organization_id');
    }

    public function licenseAssignments(): HasMany
    {
        return $this->hasMany(MedicalOrganizationLicenseClinic::class, 'clinic_id');
    }

    public function userMemberships(): HasMany
    {
        return $this->hasMany(ClinicUserMembership::class, 'clinic_id');
    }

    public function doctorInvitations(): HasMany
    {
        return $this->hasMany(ClinicDoctorInvitation::class, 'clinic_id');
    }

    public function patientMemberships(): HasMany
    {
        return $this->hasMany(PatientClinic::class);
    }

    public function patients(): BelongsToMany
    {
        return $this->belongsToMany(
            Patient::class,
            'patient_clinics',
            'clinic_id',
            'patient_id'
        )
            ->withPivot([
                'doctor_id',
                'is_primary',
                'is_active',
                'attached_at',
                'detached_at',
            ])
            ->withTimestamps();
    }

    // Отношение к отзывам
    public function feedbacks(): HasMany
    {
        return $this->hasMany(ClinicFeedback::class);
    }

    public function workSchedules(): HasMany
    {
        return $this->hasMany(ClinicWorkShedule::class);
    }

    // Средний рейтинг клиники
    public function rating(): float
    {
        return round($this->feedbacks()->avg('mark') ?? 0, 2);
    }

    // Проверка, оставил ли текущий пользователь отзыв
    public function hasFeedback(): bool
    {
        return $this->feedbacks()
            ->where('user_id', auth()->id())
            ->exists();
    }

    // Отношение к услугам
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function pricelists(): HasMany
    {
        return $this->hasMany(ClinicPricelist::class);
    }

    // Основное изображение клиники (оригинал)
    public function coverPhoto(): string
    {
        $media = $this->getFirstMedia('photos');

        return $media
            ? $media->getUrl()
            : asset('assets/images/backgrounds/feedback_placeholder.png');
    }

    // Основное изображение клиники в формате WebP
    public function getCoverWebpPhoto(): string
    {
        $media = $this->getFirstMedia('photos');

        return $media
            ? $media->getUrl('webp')
            : asset('assets/images/backgrounds/feedback_placeholder.webp');
    }

    // Регистрация коллекций медиа
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos');

        $this->addMediaCollection('certificate_header')
            ->singleFile()
            ->acceptsMimeTypes([
                'image/png',
                'image/jpeg',
                'image/webp',
            ]);

    }

    public function registerMediaConversions(?\Spatie\MediaLibrary\MediaCollections\Models\Media $media = null): void
    {
        $this->addMediaConversion('webp')
            ->format('webp')
            ->width(1024)
            ->queued();
    }

}
