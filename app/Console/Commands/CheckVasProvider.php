<?php

namespace App\Console\Commands;

use App\Features\Vas\Application\VasCatalogService;
use App\Features\Vas\Application\VasProviderRegistry;
use App\Features\Vas\Infrastructure\Providers\VasProvider;
use Illuminate\Console\Command;
use Throwable;

/**
 * Answers "does every VAS service still work against the live upstream?".
 *
 * It only calls read-only endpoints (plan lists and recipient verification), so
 * it never moves money and is safe to run on production. Verification needs a
 * real meter / smartcard / JAMB profile, so those are opt-in:
 *
 *     php artisan vas:check
 *     php artisan vas:check --meter=12345671234 --smartcard=10001234 --profile=12341234
 *
 * Airtime and electricity have no plan list to read, so airtime is reported as
 * purchase-only and electricity is covered by `--meter`.
 */
final class CheckVasProvider extends Command
{
    protected $signature = 'vas:check
        {--service=* : Limit the run to these services (airtime,data,tv,electricity,education)}
        {--meter= : Meter number to verify against every electricity biller}
        {--meter-type=prepaid : Meter type used with --meter (prepaid|postpaid)}
        {--smartcard= : Smartcard / IUC number to verify against every cable TV provider}
        {--profile= : JAMB profile id to verify}
        {--plan= : JAMB item (plan code) used with --profile; defaults to the first plan listed}';

    protected $description = 'Check every VAS service against the active upstream (read-only)';

    public function handle(VasCatalogService $catalog, VasProviderRegistry $registry): int
    {
        $provider = $registry->active();
        if ($provider === null) {
            $this->error('No VAS provider is configured. Add VTPASS_* or VTU_NG_* keys first.');

            return self::FAILURE;
        }

        if (! $catalog->enabled()) {
            $this->warn('Value-added services are switched off (`vas.enabled`); checking the catalogue anyway.');
        }

        $requested = array_values(array_filter(array_map(
            static fn ($value): string => strtolower(trim((string) $value)),
            (array) $this->option('service'),
        )));
        // With the store switched off nothing is public, but a configured
        // provider can still be wrong: check all five services instead.
        if ($requested === [] && ($catalog->catalog()['services'] ?? []) === []) {
            $requested = ['airtime', 'data', 'tv', 'electricity', 'education'];
        }

        $services = $this->services($catalog, $requested);
        if ($services === []) {
            $this->error('Nothing to check. Known services: airtime, data, tv, electricity, education');

            return self::FAILURE;
        }

        $this->line("Active provider: <info>{$provider->label()}</info> ({$provider->key()})");
        $this->newLine();

        $rows = [];
        $failures = 0;
        foreach ($services as $service) {
            foreach ($this->checks($provider, $service['key'], $service) as $row) {
                $row['service'] = $service['label'];
                $rows[] = $row;
                if ($row['result'] === 'FAIL') {
                    $failures++;
                }
            }
        }

        $this->table(['Service', 'Biller', 'Check', 'Result', 'Detail'], array_map(
            static fn (array $row): array => [
                $row['service'],
                $row['biller'],
                $row['check'],
                $row['result'] === 'OK' ? '<info>OK</info>' : ($row['result'] === 'FAIL' ? '<error>FAIL</error>' : '<comment>SKIP</comment>'),
                mb_substr($row['detail'], 0, 110),
            ],
            $rows,
        ));

        if ($failures > 0) {
            $this->newLine();
            $this->error("{$failures} check(s) failed against {$provider->label()}.");

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All read-only checks passed against '.$provider->label().'. Purchases are exercised by a real order.');

        return self::SUCCESS;
    }

    /**
     * The services to walk: everything the catalogue offers, narrowed to
     * `--service` when given, with every biller the active provider cannot sell
     * dropped (Showmax on VTU.ng, for example).
     *
     * @param  list<string>  $requested
     * @return list<array<string,mixed>>
     */
    private function services(VasCatalogService $catalog, array $requested): array
    {
        $definitions = [];
        foreach ($catalog->catalog()['services'] ?? [] as $service) {
            $definitions[(string) $service['key']] = $service;
        }

        foreach ($requested as $key) {
            if (isset($definitions[$key])) {
                continue;
            }

            try {
                $definitions[$key] = ['key' => $key, ...$catalog->definition($key)];
            } catch (Throwable) {
                $this->warn("Unknown service `{$key}` was skipped.");
            }
        }

        return collect($definitions)
            ->filter(static fn (array $service): bool => $requested === [] || in_array($service['key'], $requested, true))
            ->map(function (array $service) use ($catalog): array {
                $service['providers'] = array_values(array_filter(
                    (array) ($service['providers'] ?? []),
                    static fn ($biller): bool => is_array($biller)
                        && $catalog->supportsProvider((string) $service['key'], (string) ($biller['id'] ?? '')),
                ));

                return $service;
            })
            ->filter(static fn (array $service): bool => $service['providers'] !== [])
            ->values()
            ->all();
    }

    /**
     * @param  array<string,mixed>  $service
     * @return list<array{biller:string,check:string,result:string,detail:string}>
     */
    private function checks(VasProvider $provider, string $key, array $service): array
    {
        $rows = [];
        $providers = (array) ($service['providers'] ?? []);

        if ($key === 'airtime') {
            return [[
                'biller' => implode(', ', array_column($providers, 'label')),
                'check' => 'purchase only',
                'result' => 'SKIP',
                'detail' => 'Airtime has no read-only endpoint; a real top-up proves it.',
            ]];
        }

        foreach ($providers as $biller) {
            $id = (string) ($biller['id'] ?? '');
            $label = (string) ($biller['label'] ?? $id);
            if ($id === '') {
                continue;
            }

            if (! in_array($key, ['data', 'tv', 'education'], true)) {
                continue;
            }

            $plans = $provider->plans($key, $id);
            $count = count($plans['variations'] ?? []);
            $rows[] = [
                'biller' => $label,
                'check' => 'plans',
                'result' => $plans['ok'] && $count > 0 ? 'OK' : 'FAIL',
                'detail' => $plans['ok'] ? "{$count} plan(s)" : (string) ($plans['message'] ?? 'No plans returned.'),
            ];
        }

        // Electricity has no plan list: the meter verification is the whole
        // read-only check, and it is the one that broke first.
        if ($key === 'electricity') {
            $meter = (string) $this->option('meter');
            if ($meter === '') {
                $rows[] = [
                    'biller' => count($providers).' DisCo(s)',
                    'check' => 'verify meter',
                    'result' => 'SKIP',
                    'detail' => 'Pass --meter=<number> to verify the discos.',
                ];
            } else {
                $meterType = strtolower((string) $this->option('meter-type')) === 'postpaid' ? 'postpaid' : 'prepaid';
                foreach ($providers as $biller) {
                    $id = (string) ($biller['id'] ?? '');
                    $verification = $provider->verify($key, $id, $meter, $meterType);
                    $rows[] = [
                        'biller' => (string) ($biller['label'] ?? $id),
                        'check' => "verify {$meterType} meter",
                        'result' => $verification['ok'] ? 'OK' : 'FAIL',
                        'detail' => $verification['ok'] ? (string) $verification['customer_name'] : (string) $verification['message'],
                    ];
                }
            }
        }

        if ($key === 'tv' && (string) $this->option('smartcard') !== '') {
            foreach ($providers as $biller) {
                $id = (string) ($biller['id'] ?? '');
                $verification = $provider->verify('tv', $id, (string) $this->option('smartcard'));
                $rows[] = [
                    'biller' => (string) ($biller['label'] ?? $id),
                    'check' => 'verify smartcard',
                    'result' => $verification['ok'] ? 'OK' : 'FAIL',
                    'detail' => $verification['ok'] ? (string) $verification['customer_name'] : (string) $verification['message'],
                ];
            }
        }

        if ($key === 'education' && (string) $this->option('profile') !== '') {
            $profile = (string) $this->option('profile');
            $plan = (string) $this->option('plan');
            if ($plan === '') {
                $plans = $provider->plans('education', 'jamb');
                $plan = (string) ($plans['variations'][0]['code'] ?? '');
            }

            if ($plan === '') {
                $rows[] = [
                    'biller' => 'JAMB',
                    'check' => 'verify profile',
                    'result' => 'FAIL',
                    'detail' => 'No JAMB plan was listed; pass --plan=<code>.',
                ];
            } else {
                $verification = $provider->verify('education', 'jamb', $profile, $plan);
                $rows[] = [
                    'biller' => 'JAMB',
                    'check' => "verify profile ({$plan})",
                    'result' => $verification['ok'] ? 'OK' : 'FAIL',
                    'detail' => $verification['ok'] ? (string) $verification['customer_name'] : (string) $verification['message'],
                ];
            }
        }

        return $rows;
    }
}
