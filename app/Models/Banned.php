<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Banned extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];
    protected $table = 'banned';

    protected $casts = [
        'from' => 'datetime',
        'to' => 'datetime',
    ];

    /** Only bans in force at this instant; SoftDeletes still excludes revoked rows. */
    public function scopeActive(Builder $query): Builder
    {
        $now = Carbon::now(config('app.timezone'))->toDateTimeString();

        return $query->where('from', '<=', $now)
            ->where(static function (Builder $period) use ($now): void {
                $period->whereNull('to')->orWhere('to', '>=', $now);
            });
    }

    public static function isActiveFor(int|string|null $userId): bool
    {
        return $userId !== null && static::query()->active()->where('user_id', $userId)->exists();
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(Rule::class, 'rule_id');
    }

    public function getFromFormattedAttribute(): string
    {
        return $this->from->format('d.m.Y H:i:s');
    }

    public function getToFormattedAttribute(): string
    {
        return $this->to?->format('d.m.Y H:i:s') ?? 'Бессрочно';
    }
}
