<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AccessPlan extends Model
{
    public const TYPE_PATIENT = 'patient';
    public const TYPE_PRIVATE_DOCTOR = 'private_doctor';
    public const TYPE_CLINIC = 'clinic';
    public const ACCOUNT_TYPES = [
        self::TYPE_PATIENT => 'Пациент',
        self::TYPE_PRIVATE_DOCTOR => 'Частный врач',
        self::TYPE_CLINIC => 'Клиника',
    ];
    public const FEATURE_STATUSES = [
        'included' => 'В составе тарифа',
        'planned' => 'В планах',
    ];

    protected $fillable = [
        'code', 'account_type', 'name', 'eyebrow', 'description', 'price_rub',
        'is_starting_price', 'is_featured', 'is_published', 'sort_order', 'features', 'note',
    ];

    protected $attributes = [
        'price_rub' => 0, 'is_starting_price' => false, 'is_featured' => false,
        'is_published' => false, 'sort_order' => 100, 'features' => '[]',
    ];

    protected $casts = [
        'price_rub' => 'integer', 'is_starting_price' => 'boolean',
        'is_featured' => 'boolean', 'is_published' => 'boolean',
        'sort_order' => 'integer', 'features' => 'array',
    ];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true)
            ->whereIn('account_type', array_keys(self::ACCOUNT_TYPES));
    }

    public function displayPrice(): string
    {
        return number_format($this->price_rub, 0, '.', ' ').' ₽';
    }

    public function getAudienceAttribute(): string
    {
        return $this->account_type === self::TYPE_PATIENT ? 'patient' : 'professional';
    }

    /** Fixed icons: content editors cannot inject classes or HTML. */
    public function icon(): string
    {
        return match ($this->account_type) {
            self::TYPE_PRIVATE_DOCTOR => 'bi-person-badge',
            self::TYPE_CLINIC => 'bi-hospital',
            default => $this->price_rub === 0 ? 'bi-person-check' : ($this->is_featured ? 'bi-heart-pulse' : 'bi-journal-medical'),
        };
    }
}
