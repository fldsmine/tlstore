<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The admin console path comes from ADMIN_PATH (config('admin.path')); the route
 * *names* stay `admin.*`, so nothing but the URL moves.
 */
class AdminPathPrefixTest extends TestCase
{
    /** @var array<string, array{env: mixed, server: mixed, putenv: string|false}> */
    private array $originalEnvironment = [];

    protected function tearDown(): void
    {
        $this->restoreEnvironment();

        parent::tearDown();
    }

    public function test_every_admin_route_lives_under_the_configured_prefix(): void
    {
        // phpunit.xml pins ADMIN_PATH=admin so the suite never depends on the
        // developer's local .env.
        $this->assertSame('admin', config('admin.path'));

        $this->assertSame(url('admin/login'), route('admin.login'));
        $this->assertSame('admin', Route::getRoutes()->getByName('admin.dashboard')->uri());
        $this->assertSame('admin/users', Route::getRoutes()->getByName('admin.users.index')->uri());
        $this->assertSame('admin/users/data', Route::getRoutes()->getByName('admin.users.data')->uri());

        // The console answers there, and every admin URL is built from the same
        // prefix — no page is left behind on the old one.
        $this->get('/admin/login')->assertOk();

        $adminUris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'admin.'))
            ->map(fn ($route): string => $route->uri())
            ->values();

        $this->assertNotEmpty($adminUris);
        $this->assertTrue(
            $adminUris->every(fn (string $uri): bool => $uri === 'admin' || str_starts_with($uri, 'admin/')),
            'Every admin.* route must sit under the configured prefix.'
        );
    }

    public function test_changing_admin_path_in_the_environment_moves_the_console(): void
    {
        if (is_file($this->app->getCachedConfigPath())) {
            $this->markTestSkipped('The configuration is cached; run `php artisan config:clear` to exercise ADMIN_PATH.');
        }

        $this->setEnvironment('ADMIN_PATH', 'manage/console');

        try {
            $this->refreshApplication();

            $this->assertSame('manage/console', config('admin.path'));
            $this->assertSame(url('manage/console/login'), route('admin.login'));
            $this->assertSame('manage/console', Route::getRoutes()->getByName('admin.dashboard')->uri());
            $this->assertSame('manage/console/users', Route::getRoutes()->getByName('admin.users.index')->uri());

            // The console is served on the new path…
            $this->get('/manage/console/login')->assertOk();

            // …and nothing is left answering on the old one.
            $this->get('/admin/login')->assertNotFound();
            $this->get('/admin')->assertNotFound();
        } finally {
            $this->restoreEnvironment();
            $this->refreshApplication();
        }
    }

    private function setEnvironment(string $key, string $value): void
    {
        $this->originalEnvironment[$key] = [
            'env' => $_ENV[$key] ?? null,
            'server' => $_SERVER[$key] ?? null,
            'putenv' => getenv($key),
        ];

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    private function restoreEnvironment(): void
    {
        foreach ($this->originalEnvironment as $key => $previous) {
            if ($previous['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previous['env'];
            }

            if ($previous['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previous['server'];
            }

            $previous['putenv'] === false ? putenv($key) : putenv($key.'='.$previous['putenv']);
        }

        $this->originalEnvironment = [];
    }
}
