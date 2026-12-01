<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\PrivateMedicalDocumentPath;
use App\Support\ReverbOriginPolicy;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ApplicationSecurityPhase6Test extends TestCase
{
    public function test_global_headers_and_no_store_on_session_response(): void
    {
        Route::middleware('web')->get('/__phase6/header-fixture', fn () => response('<p>fixture</p>', 200, [
            'Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=600',
        ]));
        $r = $this->get('/__phase6/header-fixture');
        $r->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertStringContainsString("frame-ancestors 'self'", $r->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('script-src', $r->headers->get('Content-Security-Policy'));
    }

    public function test_existing_stronger_headers_preserved(): void
    {
        Route::get('/__phase6/strong-fixture', fn () => response('fixture', 200, [
            'Content-Type' => 'text/html', 'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'",
        ]));
        $this->get('/__phase6/strong-fixture')->assertOk()->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Content-Security-Policy', "default-src 'none'");
    }

    public function test_not_found_has_baseline_headers(): void
    {
        $this->get('/__phase6/nonexistent-fixture')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_local_http_does_not_send_hsts(): void
    {
        Route::get('/__phase6/http-fixture', fn () => response('fixture'));
        $this->get('/__phase6/http-fixture')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_production_origins_are_literal_hosts_and_never_wildcard(): void
    {
        $this->assertSame(['app.example.test'], ReverbOriginPolicy::allowed('production', 'https://app.example.test:443', ''));
        $this->assertSame(['app.example.test', 'portal.example.test'], ReverbOriginPolicy::allowed('production', '', '*,app.example.test, portal.example.test,https://invalid.example.test,*.example.test'));
        $this->assertSame([], ReverbOriginPolicy::allowed('production', '', '*'));
        $this->assertSame(['*'], ReverbOriginPolicy::allowed('local', '', ''));
    }

    public function test_document_path_and_mime_are_verified(): void
    {
        $disk = Storage::fake('local');
        $disk->put('private/documents/123/plain.pdf', '<html>not a PDF</html>');
        $this->assertSame('private/documents/123/plain.pdf', PrivateMedicalDocumentPath::existing('private/documents/123/plain.pdf'));
        $this->assertNull(PrivateMedicalDocumentPath::inlineMime('private/documents/123/plain.pdf'));
        $disk->put('private/documents/123/valid.pdf', "%PDF-1.4\n%%EOF\n");
        $this->assertSame('application/pdf', PrivateMedicalDocumentPath::inlineMime('private/documents/123/valid.pdf'));
    }

    public function test_unsafe_document_paths_and_symlinks_are_rejected(): void
    {
        $disk = Storage::fake('local');
        $disk->put('public/fixture.txt', 'synthetic');
        $disk->put('private/documents/123/placeholder.txt', 'synthetic');
        $link = $disk->path('private/documents/123/link.txt');
        $this->assertTrue(symlink($disk->path('public/fixture.txt'), $link));
        foreach (['public/fixture.txt', 'private/documents/../secret', '/etc/passwd', 'private/documents/123/link.txt'] as $path) {
            try {
                PrivateMedicalDocumentPath::existing($path);
                $this->fail('Unsafe document path accepted');
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }
    }
}
