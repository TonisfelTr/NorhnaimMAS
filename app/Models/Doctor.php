<?php

namespace App\Models;

use App\Traits\FullnameConverter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Doctor extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, FullnameConverter;

    protected $guarded = [];

    protected $casts = [
        'birth_at' => 'date:d.m.Y',
        'accreditation_valid_from' => 'date',
        'accreditation_valid_until' => 'date',
        'professional_verified_at' => 'datetime',
        'professional_verification_payload' => 'array',
        'telemedicine_sms_phone' => 'encrypted',
        'telemedicine_sms_enabled' => 'boolean',
    ];

    protected $appends = ['photo_url', 'experience'];

    protected static function booted(): void
    {
        static::updated(static function (self $doctor): void {
            app(\App\Services\DoctorProfileAuditService::class)
                ->recordDoctorChanges($doctor);
        });
    }

    /** Exclude public doctors whose legacy booking workflow is not enabled. */
    public function scopeLegacyDirectory($query)
    {
        return $query->whereNotExists(function ($sub): void {
            $sub->selectRaw('1')->from('registration_requests as rr')
                ->whereColumn('rr.user_id', 'doctors.user_id')->whereIn('rr.request_type',['doctor','private_doctor']);
        });
    }

    /**
     * Legacy relation through doctors.clinic_id.
     * Keep it during the compatibility period. New code uses clinics() or clinicLinks().
     */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * All clinic relationships, including ended relationships.
     */
    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(
            Clinic::class,
            'clinic_doctors',
            'doctor_id',
            'clinic_id'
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

    /**
     * Clinics where the doctor currently has an active relationship.
     */
    public function activeClinics(): BelongsToMany
    {
        return $this->clinics()
            ->wherePivot('status', ClinicDoctor::STATUS_ACTIVE);
    }

    /**
     * Full relationship records. Use this when status, employment dates,
     * position or clinic-specific telemedicine settings are needed.
     */
    public function clinicLinks(): HasMany
    {
        return $this->hasMany(ClinicDoctor::class, 'doctor_id');
    }

    public function activeClinicLinks(): HasMany
    {
        return $this->clinicLinks()
            ->where('status', ClinicDoctor::STATUS_ACTIVE);
    }

    public function primaryClinicLink(): HasOne
    {
        return $this->hasOne(ClinicDoctor::class, 'doctor_id')
            ->where('status', ClinicDoctor::STATUS_ACTIVE)
            ->where('is_primary', true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function feedbacks(): HasMany
    {
        return $this->hasMany(DoctorFeedback::class);
    }

    public function pricelists(): HasMany
    {
        return $this->hasMany(DoctorPricelist::class);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(DoctorCredential::class);
    }

    public function profileEvents(): HasMany
    {
        return $this->hasMany(DoctorProfileEvent::class);
    }

    public function militaryCommissionDocuments(): HasMany
    {
        return $this->hasMany(
            MilitaryCommissionDocument::class,
            'created_by_doctor_id'
        );
    }

    public function lowestPrice(): float
    {
        return $this->pricelists()->min('price') ?? 0;
    }

    public function highPrice(): float|null
    {
        return $this->pricelists()->max('price');
    }

    public function rating(): float
    {
        return round($this->feedbacks()->avg('mark'), 2);
    }

    public function priceList()
    {
        return $this->pricelists->groupBy('group');
    }

    public function hasFeedback(): bool
    {
        return $this->feedbacks()
            ->where('user_id', auth()->id())
            ->exists();
    }

    public function feedbackMarksCount(): array
    {
        $feedbacks = $this->feedbacks()
            ->select('mark', \DB::raw('COUNT(*) as count'))
            ->groupBy('mark')
            ->pluck('count', 'mark')
            ->toArray();

        $marksCount = array_fill(1, 5, 0) + $feedbacks;

        return $marksCount;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->surname}, {$this->name} {$this->patronym}";
    }

    public function shortFullName(): string
    {
        return sprintf('%s %s. %s.',
            $this->surname,
            mb_substr($this->name, 0, 1),
            mb_substr($this->patronym, 0, 1)
        );
    }

    public function getExperienceAttribute(): string
    {
        $years = $this->experience_years;
        $months = $this->experience_months;

        $format = fn($n, $f1, $f2, $f5) =>
        ($n % 10 == 1 && $n % 100 != 11) ? $f1 :
            (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20)) ? $f2 : $f5);

        $yearsText = $years ? "{$years} " . $format($years, 'год', 'года', 'лет') : '';
        $monthsText = $months ? "{$months} " . $format($months, 'месяц', 'месяца', 'месяцев') : '';

        return trim("$yearsText $monthsText") ?: 'Без опыта';
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos')->singleFile();
    }

    public function getPhotoUrlAttribute(): string
    {
        $media = $this->getFirstMedia('photos');
        return $media ? $media->getUrl() : asset('assets/images/backgrounds/feedback_placeholder.png');
    }

    public function getWebpPhoto(): string
    {
        $media = $this->getFirstMedia('photos');
        return $media ? $media->getUrl('webp') : asset('assets/images/backgrounds/feedback_placeholder.webp');
    }

    public function getInitialsAttribute(): string
    {
        $name = trim((string) $this->name);
        $surname = trim((string) $this->surname);

        $nameInitial = $name !== ''
            ? mb_strtoupper(mb_substr($name, 0, 1))
            : '';

        $surnameInitial = $surname !== ''
            ? mb_strtoupper(mb_substr($surname, 0, 1))
            : '';

        $initials = $nameInitial . $surnameInitial;

        return $initials !== ''
            ? $initials
            : 'ВР';
    }
}
