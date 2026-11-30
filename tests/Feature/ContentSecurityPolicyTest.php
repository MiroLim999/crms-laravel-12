<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Content-Security-Policy lets a script run only if it carries the
 * response's nonce. A page whose inline script lost its @nonce would break in
 * the browser without any error here, so every page is checked.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        return [
            'dashboard' => ['dashboard'],
            'new document' => ['documents.create'],
            'saved records' => ['records.index'],
            'audit log' => ['audit.index'],
            'template builder' => ['templates.index'],
            'OCR workspace' => ['ocr.index'],
            'settings' => ['settings.edit'],
        ];
    }

    #[DataProvider('pages')]
    public function test_every_script_on_the_page_may_run(string $route): void
    {
        Http::fake(['*' => Http::response(status: 500)]);
        $response = $this->actingAs(User::factory()->create())->get(route($route))->assertOk();

        $this->assertScriptsCarryTheNonce($response);
    }

    public function test_the_sign_in_pages_too(): void
    {
        User::factory()->create();

        $this->assertScriptsCarryTheNonce($this->get(route('login'))->assertOk());
    }

    public function test_the_policy_allows_no_other_site_but_the_ocr_service(): void
    {
        config(['services.ocr.browser_url' => 'http://127.0.0.1:8081']);
        User::factory()->create();

        $policy = $this->get(route('login'))->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertStringContainsString('connect-src', $policy);
        $this->assertStringContainsString('http://127.0.0.1:8081', $policy);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $policy);
        $this->assertStringNotContainsString('googleapis', $policy);
    }

    public function test_report_only_and_off_are_ways_back(): void
    {
        User::factory()->create();

        config(['crms.csp' => 'report-only']);
        $response = $this->get(route('login'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
        $this->assertTrue($response->headers->has('Content-Security-Policy-Report-Only'));

        config(['crms.csp' => 'off']);
        $response = $this->get(route('login'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
    }

    private function assertScriptsCarryTheNonce(\Illuminate\Testing\TestResponse $response): void
    {
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/'nonce-([^']+)'/", $policy);
        preg_match("/'nonce-([^']+)'/", $policy, $match);
        $nonce = $match[1];

        preg_match_all('/<script\b([^>]*)>/i', (string) $response->getContent(), $tags);
        $this->assertNotEmpty($tags[1]);

        foreach ($tags[1] as $attributes) {
            if (preg_match('/type="application\/(ld\+)?json"/', $attributes)) {
                continue; // data, never run
            }
            $this->assertStringContainsString('nonce="'.$nonce.'"', $attributes, "A script would be blocked: <script{$attributes}>");
        }
    }
}
