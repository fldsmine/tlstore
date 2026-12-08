<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ERR-17: the committed Flutter web bundle was a stale build whose API origin
 * was the legacy `gosmm.com`. The Flutter SDK is not part of this
 * environment, so the bundle cannot be rebuilt in PHPUnit — these assertions
 * at least prevent the legacy origin (and the retired deep-link hosts) from
 * being published again, and keep the POSIX build script next to the bundle.
 *
 * When the bundle is rebuilt with a different production origin, update the
 * expectation here deliberately (see review/tool/build_web.sh, API_BASE_URL).
 */
class WebBundleTest extends TestCase
{
    private const PRODUCTION_API_ORIGIN = 'https://tlstore.org/api/v1/';

    public function test_the_committed_web_bundle_targets_the_production_api(): void
    {
        $bundle = (string) file_get_contents(public_path('web/main.dart.js'));

        $this->assertNotSame('', $bundle, 'public/web/main.dart.js is missing or empty.');
        $this->assertStringNotContainsString('gosmm', $bundle, 'The web bundle still points at the retired gosmm.com origin.');
        $this->assertStringContainsString(self::PRODUCTION_API_ORIGIN, $bundle);
    }

    public function test_the_web_bundle_carries_no_retired_hosts(): void
    {
        $bundle = (string) file_get_contents(public_path('web/main.dart.js'));

        $this->assertStringNotContainsString('gptminpro.online', $bundle);
        $this->assertStringNotContainsString('10.145.107.216', $bundle);
    }

    public function test_the_web_entrypoint_loads_the_bundle(): void
    {
        $index = (string) file_get_contents(public_path('web/index.html'));

        $this->assertFileExists(public_path('web/flutter_bootstrap.js'));
        $this->assertStringContainsString('flutter_bootstrap.js', $index);
    }

    /**
     * The bundle owns the root of the web host. A `/web/` base turns the folder
     * it is stored in into a public path prefix: every route resolves under
     * `/web/` and the app is reachable at two addresses for every screen.
     */
    public function test_the_bundle_is_built_for_the_host_root(): void
    {
        $index = (string) file_get_contents(public_path('web/index.html'));

        $this->assertStringContainsString('<base href="/">', $index);
        $this->assertStringNotContainsString('"/web/', $index);
        $this->assertStringNotContainsString('<base href="/web/"', $index);
    }

    public function test_a_posix_web_build_script_exists(): void
    {
        $script = (string) file_get_contents(base_path('review/tool/build_web.sh'));

        $this->assertStringStartsWith('#!/usr/bin/env bash', $script);
        $this->assertStringContainsString('flutter build web', $script);
        $this->assertStringContainsString('--dart-define=API_BASE_URL', $script);
    }

    public function test_neither_build_script_reintroduces_the_web_base_path(): void
    {
        foreach (['review/tool/build_web.sh', 'review/tool/build_web.ps1'] as $path) {
            $script = (string) file_get_contents(base_path($path));

            $this->assertStringContainsString('--base-href=/', $script, $path.' must build for the host root.');
            $this->assertStringNotContainsString('--base-href=/web/', $script, $path.' would put every route under /web/.');
        }
    }

    public function test_the_bundle_folder_is_its_own_document_root_with_a_spa_fallback(): void
    {
        $rules = (string) file_get_contents(public_path('web/.htaccess'));

        $this->assertStringContainsString('RewriteRule ^ index.html', $rules);
        $this->assertStringContainsString('RewriteRule ^web(?:/|$) - [F,L,NC]', $rules);
    }

    public function test_the_marketing_host_refuses_a_web_prefixed_bundle(): void
    {
        $rules = (string) file_get_contents(public_path('.htaccess'));

        $this->assertStringContainsString('RewriteRule ^web(?:/|$) - [F,L,NC]', $rules);
    }

    public function test_the_web_host_serves_the_app_at_the_host_root(): void
    {
        $this->assertStringContainsString(
            'text/html',
            (string) $this->get('https://web.tlstore.org/')->assertOk()->headers->get('Content-Type'),
        );

        // Every client-side route is the same document.
        foreach (['/login', '/register', '/dashboard', '/history'] as $route) {
            $response = $this->get('https://web.tlstore.org'.$route);

            $response->assertOk();
            $this->assertStringContainsString(
                'text/html',
                (string) $response->headers->get('Content-Type'),
                $route.' did not come back as the app document.',
            );
        }
    }

    public function test_the_web_host_serves_bundle_files_instead_of_the_app_shell(): void
    {
        $response = $this->get('https://web.tlstore.org/main.dart.js');

        $response->assertOk();
        $this->assertStringContainsString('javascript', (string) $response->headers->get('Content-Type'));

        $manifest = $this->get('https://web.tlstore.org/assets/AssetManifest.bin.json');
        $manifest->assertOk();
        $this->assertStringContainsString('json', (string) $manifest->headers->get('Content-Type'));

        $wasm = $this->get('https://web.tlstore.org/canvaskit/canvaskit.wasm');
        $wasm->assertOk();
        $this->assertStringContainsString('wasm', (string) $wasm->headers->get('Content-Type'));
    }

    public function test_a_missing_bundle_file_is_a_404_and_never_the_app_shell(): void
    {
        $this->get('https://web.tlstore.org/main.dart.js.map')->assertNotFound();
        $this->get('https://web.tlstore.org/NOTICES.md')->assertNotFound();
    }

    /**
     * `/web/` is where the build is stored, not a URL. Both hosts answer 404 so
     * there is one address per screen and no second, stale copy of the app.
     */
    public function test_the_bundle_is_not_reachable_under_a_web_path(): void
    {
        $this->get('https://web.tlstore.org/web/index.html')->assertNotFound();
        $this->get('https://tlstore.org/web/index.html')->assertNotFound();
        $this->get('https://tlstore.org/web/')->assertNotFound();
    }
}
