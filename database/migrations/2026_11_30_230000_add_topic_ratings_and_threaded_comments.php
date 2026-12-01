<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('topic_comments', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('topic_comments')->nullOnDelete();
            $table->foreignId('reply_to_id')->nullable()->constrained('topic_comments')->nullOnDelete();
            $table->unsignedTinyInteger('depth')->default(1);
            $table->softDeletes();
            $table->index(['topic_id', 'parent_id', 'id']);
        });

        Schema::create('topic_ratings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('topic_id')->constrained('topics')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('stars');
            $table->timestamps();
            $table->unique(['topic_id', 'user_id']);
            $table->index(['topic_id', 'stars']);
        });

        Schema::create('topic_comment_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('topic_comment_id')->constrained('topic_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->smallInteger('value');
            $table->timestamps();
            $table->unique(['topic_comment_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topic_comment_votes');
        Schema::dropIfExists('topic_ratings');
        Schema::table('topic_comments', function (Blueprint $table): void {
            $table->dropForeign(['parent_id']);
            $table->dropForeign(['reply_to_id']);
            $table->dropIndex(['topic_id', 'parent_id', 'id']);
            $table->dropColumn(['parent_id', 'reply_to_id', 'depth', 'deleted_at']);
        });
    }
};
