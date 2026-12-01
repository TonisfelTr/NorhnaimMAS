<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TopicsCategory;
use App\Models\User;
use App\Support\BlogContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogComposerDesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_author_sees_composer_and_all_toolbar_actions(): void
    {
        $this->withoutVite();
        TopicsCategory::query()->create(['name' => 'Исследования']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $html = $this->actingAs($user)->get(route('main.blog.create'))->assertOk()->getContent();
        foreach (['bold','italic','strike','underline','h2','h3','quote','bullet','numbered','checklist','link','code','codeblock','separator','undo','redo','fullscreen'] as $action) {
            $this->assertStringContainsString('data-action="'.$action.'"', $html);
        }
        $this->assertStringContainsString('data-blog-draft-key=', $html);
        $this->assertStringContainsString('data-blog-rendered-preview', $html);
        $this->assertStringContainsString('name="topics_category_id"', $html);
        $this->assertStringContainsString('name="content"', $html);
    }

    public function test_rendering_keeps_supported_markdown_and_rejects_unsafe_html(): void
    {
        $html = BlogContent::render("## Заголовок\n\n<u>Подчёркнутый</u> и ~~зачёркнутый~~\n\n<script>alert(1)</script><img src=x onerror=alert(1)>\n\n[опасная ссылка](javascript:alert(1))");
        $this->assertStringContainsString('<h2>Заголовок</h2>', $html);
        $this->assertStringContainsString('<u>Подчёркнутый</u>', $html);
        $this->assertStringContainsString('<del>зачёркнутый</del>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringNotContainsString('onerror=', $html);
    }
}
