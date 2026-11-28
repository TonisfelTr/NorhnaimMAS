<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements HasMedia, FilamentUser, HasAvatar
{
    use HasRoles, HasFactory, Notifiable, SoftDeletes, InteractsWithMedia;

    protected $guarded = [];

    protected $appends = ['name'];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function getLoginAttribute($value): string
    {
        if (!Cache::has("users.{$this->id}.login")) {
            Cache::set("users.{$this->id}.login", $value);
        }

        return Cache::get("users.{$this->id}.login");
    }

    public function setLoginAttribute($value)
    {
        Cache::set("users.{$this->id}.login", $value);
        $this->attributes['login'] = $value;
    }

    public function getBalanceAttribute($value): string
    {
        if (!Cache::has("users.{$this->id}.balance")) {
            Cache::set("users.{$this->id}.balance", $value);
        }

        return number_format(Cache::get("users.{$this->id}.balance"), 2, thousands_separator: ' ');
    }

    public function setBalanceAttribute($value): string
    {
        Cache::set("users.{$this->id}.balance", $value);
        $this->attributes['balance'] = $value;

        return $value;
    }

    public function getNameAttribute(): string
    {
        return $this->login ?? $this->email ?? 'Администратор';
    }

    /**
     * One user account belongs to one doctor profile.
     * A doctor profile may be linked to multiple clinics through clinic_doctors.
     */
    public function doctor(): HasOne
    {
        return $this->hasOne(Doctor::class);
    }

    public function organizationMemberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class, 'user_id');
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(
            MedicalOrganization::class,
            'organization_memberships',
            'user_id',
            'medical_organization_id'
        )
            ->withPivot([
                'id',
                'role',
                'status',
                'invited_by_user_id',
                'accepted_at',
            ])
            ->withTimestamps();
    }

    public function activeOrganizations(): BelongsToMany
    {
        return $this->organizations()
            ->wherePivot('status', OrganizationMembership::STATUS_ACTIVE);
    }

    public function clinicMemberships(): HasMany
    {
        return $this->hasMany(ClinicUserMembership::class, 'user_id');
    }

    /**
     * Clinics where this user has an administrative/operational membership.
     * This is not the same as a doctor's workplace relationship.
     */
    public function managedClinics(): BelongsToMany
    {
        return $this->belongsToMany(
            Clinic::class,
            'clinic_user_memberships',
            'user_id',
            'clinic_id'
        )
            ->withPivot([
                'id',
                'role',
                'status',
                'granted_by_user_id',
                'accepted_at',
            ])
            ->withTimestamps();
    }

    public function activeManagedClinics(): BelongsToMany
    {
        return $this->managedClinics()
            ->wherePivot('status', ClinicUserMembership::STATUS_ACTIVE);
    }

    public function patient(): HasOne
    {
        return $this->hasOne(Patient::class);
    }

    public function nurse(): HasOne
    {
        return $this->hasOne(Nurse::class);
    }
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar
            ? asset('storage/' . $this->avatar)
            : null;
    }

    protected function hasPublicRegistrationRequest(): bool
    {
        return RegistrationRequest::query()->where('user_id', $this->getKey())->exists();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() !== 'admin'
            || !\App\Support\DevelopmentAuthAccess::allowsAccount($this->email)
            || $this->hasPublicRegistrationRequest()
            || Banned::isActiveFor($this->getKey())) {
            return false; // Public applicants use their scoped workspaces, not the global panel.
        }
        return $this->hasRole('admins')
            || $this->checkPermissionTo('adminpanel_see');
    }
}
