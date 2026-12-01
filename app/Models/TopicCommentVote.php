<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TopicCommentVote extends Model
{
    protected $fillable = ['topic_comment_id', 'user_id', 'value'];

    protected $casts = ['value' => 'integer'];

    public function comment(): BelongsTo
    {
        return $this->belongsTo(TopicComment::class, 'topic_comment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
