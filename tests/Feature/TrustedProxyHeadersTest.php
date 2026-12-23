<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/proxy-headers', fn (Request $request) => response()->json([
            'url' => url('/password-reset/reset'),
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]));
    }

    public function testGeneratedLinksIgnoreForwardedHostPortAndPrefix(): void
    {
        $this->get('/_test/proxy-headers', [
            'X-Forwarded-Host' => 'other.example',
            'X-Forwarded-Port' => '8443',
            'X-Forwarded-Prefix' => '/elsewhere',
        ])->assertJsonPath('url', config('app.url') . '/password-reset/reset');
    }

    public function testClientIpAndSchemeStillComeFromTheProxy(): void
    {
        $this->get('/_test/proxy-headers', [
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Proto' => 'https',
        ])
            ->assertJsonPath('ip', '203.0.113.7')
            ->assertJsonPath('secure', true);
    }
}
