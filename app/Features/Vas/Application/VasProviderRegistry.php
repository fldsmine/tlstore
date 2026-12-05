<?php

namespace App\Features\Vas\Application;

use App\Features\Vas\Infrastructure\Providers\VasProvider;
use App\Models\SystemSetting;

/**
 * Knows every VAS upstream and which one is active.
 *
 * The admin picks the active provider in Settings → VAS (`vas.provider`) from
 * the providers whose credentials are present, so a half-configured provider
 * can never take customer money. Orders store the key they were sent to and
 * are always reconciled through that same provider, even after a switch.
 */
final class VasProviderRegistry
{
    /** @var array<string,VasProvider> */
    private array $providers = [];

    /** @param iterable<VasProvider> $providers */
    public function __construct(iterable $providers)
    {
        foreach ($providers as $provider) {
            $this->providers[$provider->key()] = $provider;
        }
    }

    /** @return array<string,VasProvider> */
    public function all(): array
    {
        return $this->providers;
    }

    public function find(?string $key): ?VasProvider
    {
        $key = trim((string) $key);

        return $key !== '' ? ($this->providers[$key] ?? null) : null;
    }

    /** @return array<string,VasProvider> */
    public function configured(): array
    {
        return array_filter($this->providers, static fn (VasProvider $provider): bool => $provider->configured());
    }

    /** @return array<string,string> provider key => label */
    public function configuredLabels(): array
    {
        return array_map(
            static fn (VasProvider $provider): string => $provider->label(),
            $this->configured(),
        );
    }

    /** The provider stored in system settings, when it is still usable. */
    public function selected(): ?VasProvider
    {
        $provider = $this->find($this->selectedKey());

        return $provider?->configured() === true ? $provider : null;
    }

    /**
     * The provider that actually receives traffic: the admin's choice when its
     * credentials are present, otherwise the first configured provider (in
     * registration order, VTpass first) so an expired selection never turns the
     * VAS store off.
     */
    public function active(): ?VasProvider
    {
        return $this->selected() ?? (array_values($this->configured())[0] ?? null);
    }

    public function activeKey(): ?string
    {
        return $this->active()?->key();
    }

    /** @throws \Symfony\Component\HttpKernel\Exception\HttpException */
    public function activeOrFail(): VasProvider
    {
        $provider = $this->active();
        abort_if($provider === null, 503, 'No value-added-services provider is configured. Please contact support.');

        return $provider;
    }

    /** Labels of providers that can be selected right now, for the settings screen. */
    public static function optionLabels(): array
    {
        return app(self::class)->configuredLabels();
    }

    private function selectedKey(): string
    {
        $value = SystemSetting::query()->where('setting_key', 'vas.provider')->first()?->value;

        if (is_array($value)) {
            $value = $value['provider'] ?? (array_values($value)[0] ?? null);
        }

        return is_string($value) ? trim($value) : '';
    }
}
