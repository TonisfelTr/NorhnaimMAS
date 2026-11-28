<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class MedicalOrganizationLicenseClinic extends Pivot
{
    protected $table = 'medical_organization_license_clinics';

    protected $guarded = [];

    public $incrementing = true;

    public $timestamps = true;

    protected $casts = [
        'activity_types' => 'array',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(MedicalOrganization::class, 'medical_organization_id');
    }

    public function license(): BelongsTo
    {
        return $this->belongsTo(
            MedicalOrganizationLicense::class,
            'medical_organization_license_id'
        );
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class, 'clinic_id');
    }
}
