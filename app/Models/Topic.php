<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Topic extends Model implements \Spatie\MediaLibrary\HasMedia
{
    use HasFactory, \Spatie\MediaLibrary\InteractsWithMedia;

    protected $guarded = [];

    // nh-blog-spatie-cover-v1
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('blog_cover')
            ->useDisk('public')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

        // nh-blog-gallery-v1
        $this->addMediaCollection('blog_gallery')
            ->useDisk('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

        // nh-blog-inline-v1 — media referenced within the Markdown body
        $this->addMediaCollection('blog_inline')
            ->useDisk('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    public function topics_category(): BelongsTo {
        return $this->belongsTo(TopicsCategory::class);
    }

    public function hashtags(): HasMany {
        return $this->hasMany(TopicsHashtag::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TopicComment::class, 'topic_id');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(TopicRating::class, 'topic_id');
    }

    public function user(): BelongsTo {
        return $this->belongsTo(User::class);
    }

    public function photo(): string
    {
        if (!empty($this->photo)) {
            return asset('storage/topics/' . $this->photo);
        }

        return asset('assets/images/backgrounds/topic_placeholder.png');
    }

    public function webpPhoto(): string
    {
        if (!empty($this->photo)) {
            $pathInfo = pathinfo($this->photo);
            $webpPath = $pathInfo['filename'] . '.webp';

            return asset('storage/topics/' . $webpPath);
        }

        // Возвращаем путь к placeholder, если фото не задано
        return asset('assets/images/backgrounds/topic_placeholder.webp');
    }

    public function getContentAttribute($value) {
        $allowedTags = '<p><a><strong><em><ul><li><ol><blockquote><h1><h2><h3><h4><h5><h6><img><br><hr><pre>';

        return strip_tags($value, $allowedTags);
    }

    public function getDescriptionAttribute($value) {
        $allowedTags = '<p><a><strong><em><ul><li><ol><blockquote><h1><h2><h3><h4><h5><h6><img><br><hr><pre>';

        return Str::limit(strip_tags($value, $allowedTags), 155);
    }

    public function getCreatedAtAttribute($value) {
        return Carbon::parse($value)->format('d.m.Y H:i:s');
    }

    public function getUpdatedAtAttribute($value) {
        return Carbon::parse($value)->format('d.m.Y H:i:s');
    }

}
