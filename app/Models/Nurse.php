<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Nurse extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'birth_at' => 'date',
        'registration_submitted_at' => 'datetime',
        'registration_reviewed_at' => 'datetime',
    ];

    public function getFullNameAttribute(): string
    {
        return trim(
            $this->surname . ' '
            . $this->name . ' '
            . ($this->patronym ?? '')
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Legacy-связь через nurses.clinic_id.
     * Новый код должен использовать clinics() или clinicLinks().
     */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(
            Clinic::class,
            'clinic_nurses',
            'nurse_id',
            'clinic_id'
        )
            ->using(ClinicNurse::class)
            ->withPivot([
                'id', 'status', 'is_primary', 'position_title',
                'employment_type', 'started_at', 'ended_at',
                'created_by_user_id', 'accepted_at', 'source',
            ])
            ->withTimestamps();
    }

    public function activeClinics(): BelongsToMany
    {
        return $this->clinics()->wherePivot('status', ClinicNurse::STATUS_ACTIVE);
    }

    public function clinicLinks(): HasMany
    {
        return $this->hasMany(ClinicNurse::class, 'nurse_id');
    }

    public function activeClinicLinks(): HasMany
    {
        return $this->clinicLinks()->where('status', ClinicNurse::STATUS_ACTIVE);
    }

    public function primaryClinicLink(): HasOne
    {
        return $this->hasOne(ClinicNurse::class, 'nurse_id')
            ->where('status', ClinicNurse::STATUS_ACTIVE)
            ->where('is_primary', true);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(NurseCredential::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(ClinicNurseInvitation::class);
    }
}
