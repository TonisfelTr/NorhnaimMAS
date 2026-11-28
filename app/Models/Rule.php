<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rule extends Model
{
    protected $fillable = [
        'point',
        'text',
    ];

    /** Include revoked (soft-deleted) bans: they are part of the history. */
    public function bans(): HasMany
    {
        return $this->hasMany(Banned::class, 'rule_id')->withTrashed();
    }
}
