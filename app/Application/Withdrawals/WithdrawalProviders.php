<?php

declare(strict_types=1);

namespace App\Application\Withdrawals;

use App\Models\SystemSetting;
use App\Models\WithdrawalRequest;

/**
 * Knows every payout provider and which one is active.
 *
 * The administrator picks the active provider in Settings → Withdrawals
 * (`withdrawals.auto_provider`) from the providers that have credentials, so an
 * auto-payout can never be released to a provider with no keys. When the saved
 * choice stops being usable the first configured provider takes over, which
 * keeps "Auto pay" working after a key rotation instead of failing silently.
 *
 * The provider actually used is recorded on the request (`auto_provider`), so a
 * later retry or a support question can name it even after a switch.
 */
final class WithdrawalProviders
{
    public const PROVIDER_KEY = 'withdrawals.auto_provider';
    public const ENABLED_KEY = 'withdrawals.auto_pay_enabled';

    /** @var array<string, AutoWithdrawalProvider> */
    private array $providers = [];

    /** @param iterable<AutoWithdrawalProvider> $providers */
    public function __construct(iterable $providers)
    {
        foreach ($providers as $provider) {
            $this->providers[$provider->key()] = $provider;
        }
    }

    /** @return array<string, AutoWithdrawalProvider> */
    public function all(): array
    {
        return $this->providers;
    }

    public function find(?string $key): ?AutoWithdrawalProvider
    {
        $key = trim((string) $key);

        return $key !== '' ? ($this->providers[$key] ?? null) : null;
    }

    /** @return array<string, AutoWithdrawalProvider> */
    public function configured(): array
    {
        return array_filter($this->providers, static fn (AutoWithdrawalProvider $provider): bool => $provider->configured());
    }

    /** @return array<string, string> provider key => label */
    public function configuredLabels(): array
    {
        return array_map(
            static fn (AutoWithdrawalProvider $provider): string => $provider->label(),
            $this->configured(),
        );
    }

    /** The provider stored in system settings, whatever its state. */
    public function selected(): ?AutoWithdrawalProvider
    {
        return $this->find($this->selectedKey());
    }

    /**
     * The provider that receives "Auto pay": the administrator's choice while
     * it has credentials, otherwise the first configured provider.
     */
    public function active(): ?AutoWithdrawalProvider
    {
        $selected = $this->selected();

        if ($selected?->configured() === true) {
            return $selected;
        }

        return array_values($this->configured())[0] ?? null;
    }

    public function activeKey(): ?string
    {
        return $this->active()?->key();
    }

    /** Is the console's auto-pay allowed at all? */
    public function enabled(): bool
    {
        $value = self::setting(self::ENABLED_KEY);

        if ($value === null) {
            return true;
        }

        if (is_array($value)) {
            $value = $value['value'] ?? $value['enabled'] ?? true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether auto pay can run for a request right now, and why not.
     *
     * @return array{ok:bool,provider:?string,reason:?string}
     */
    public function check(WithdrawalRequest $withdrawal): array
    {
        if (! $this->enabled()) {
            return ['ok' => false, 'provider' => null, 'reason' => 'Automatic payouts are switched off in System settings → Withdrawals.'];
        }

        $provider = $this->active();

        if ($provider === null) {
            return ['ok' => false, 'provider' => null, 'reason' => 'No payout provider is configured. Save a provider key on System settings → API keys & secrets.'];
        }

        $reason = $provider->refusal($withdrawal);

        return ['ok' => $reason === null, 'provider' => $provider->key(), 'reason' => $reason];
    }

    /** Labels for the settings picker: only providers that can be used. */
    public static function optionLabels(): array
    {
        return app(self::class)->configuredLabels();
    }

    public function selectedKey(): string
    {
        $value = self::setting(self::PROVIDER_KEY);

        if (is_array($value)) {
            $value = $value['provider'] ?? (array_values($value)[0] ?? null);
        }

        return is_string($value) ? strtolower(trim($value)) : '';
    }

    /**
     * Read a setting through the model so its `array` cast unwraps the JSON the
     * settings screen wrote. `SystemSetting::get()` is avoided on purpose: it
     * reads the config cache, which a settings save does not refresh.
     */
    private static function setting(string $key): mixed
    {
        $row = SystemSetting::query()->where('setting_key', $key)->first(['setting_key', 'value']);

        if ($row === null) {
            return null;
        }

        $value = $row->value;

        if ($value !== null) {
            return $value;
        }

        $raw = $row->getRawOriginal('value');

        if (! is_string($raw)) {
            return $raw;
        }

        $decoded = json_decode(trim($raw), true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : trim($raw);
    }
}
