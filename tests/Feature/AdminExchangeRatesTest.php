<?php

namespace Tests\Feature;

use App\Application\Money\CurrencyConverter;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ExchangeRateSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → Exchange rates.
 *
 * The page replaced `/admin/modules/exchange-rates`. It reads the newest
 * snapshot per pair, writes live snapshots from a (fakeable) feed, and writes
 * manual overrides when the feed is late or down. CurrencyConverter is the
 * consumer that proves an edit took effect.
 */
class AdminExchangeRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    // -----------------------------------------------------------------------
    // Module retirement and access
    // -----------------------------------------------------------------------

    public function test_the_generic_module_is_gone_and_the_old_url_redirects(): void
    {
        $this->assertNull(config('admin.modules.exchange-rates'));
        $this->assertArrayNotHasKey('exchange-rates', config('admin_permissions.modules'));

        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/exchange-rates')
            ->assertRedirect(route('admin.exchange-rates.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/exchange-rates/create')
            ->assertRedirect(route('admin.exchange-rates.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/exchange-rates/4/edit')
            ->assertRedirect(route('admin.exchange-rates.index'));
    }

    public function test_the_console_is_limited_to_the_operator_roles(): void
    {
        $this->get(route('admin.exchange-rates.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.exchange-rates.data'))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.exchange-rates.refresh'))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.exchange-rates.manual'), [])->assertRedirect(route('admin.login'));

        foreach (['super_admin', 'admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.exchange-rates.index'))
                ->assertOk()
                ->assertSee('window.TL_FX', false)
                ->assertSee('js/admin/exchange-rates.js', false)
                ->assertSee('Reload live rates')
                ->assertSee('Manual rate')
                ->assertDontSee('/admin/modules/exchange-rates', false);
        }

        foreach (['finance', 'content_admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')->get(route('admin.exchange-rates.index'))->assertForbidden();
            $this->actingAs($this->admin($role), 'admin')->getJson(route('admin.exchange-rates.data'))->assertForbidden();
            $this->actingAs($this->admin($role), 'admin')->postJson(route('admin.exchange-rates.refresh'))->assertForbidden();
            $this->actingAs($this->admin($role), 'admin')
                ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'NGN', 'rate' => 1500])
                ->assertForbidden();
        }
    }

    // -----------------------------------------------------------------------
    // Board
    // -----------------------------------------------------------------------

    public function test_the_board_shows_the_newest_snapshot_per_pair_with_source_and_staleness(): void
    {
        $this->snapshot('USD', 'NGN', 1400, 'demo_seed_not_live', now()->subDays(3), true);
        $this->snapshot('USD', 'NGN', 1500, 'open.er-api.com', now()->subHours(2));
        $this->snapshot('USD', 'GHS', 11.5, 'open.er-api.com', now()->subHours(40));
        $this->snapshot('USD', 'KES', 129.5, 'manual_admin', now()->subMinutes(20), false, 'Bank rate');

        $admin = $this->admin('admin');
        $payload = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.exchange-rates.data'))
            ->assertOk()
            ->json();

        $this->assertSame('USD', $payload['base']);
        $this->assertSame(['GHS', 'KES', 'NGN'], array_column($payload['rows'], 'quote'));
        $this->assertSame(3, $payload['meta']['total']);
        $this->assertFalse($payload['meta']['paginated']);

        $ngn = $this->rowFor($payload, 'NGN');
        $this->assertSame('1,500.00', $ngn['rate']);
        $this->assertEqualsWithDelta(1500.0, (float) $ngn['rate_raw'], 0.000001);
        $this->assertSame('green', $ngn['tone']);
        $this->assertSame('Live · open.er-api.com', $ngn['source_label']);
        $this->assertFalse($ngn['stale']);
        $this->assertTrue($ngn['is_live']);
        $this->assertSame('0.00066667', $ngn['inverse']);

        $ghs = $this->rowFor($payload, 'GHS');
        $this->assertTrue($ghs['stale']);
        $this->assertSame('red', $ghs['tone']);

        $kes = $this->rowFor($payload, 'KES');
        $this->assertTrue($kes['is_manual']);
        $this->assertSame('gold', $kes['tone']);
        $this->assertSame('Manual override', $kes['source_label']);
        $this->assertSame('Bank rate', $kes['note']);

        $stats = array_column($payload['stats'], 'value', 'key');
        $this->assertSame('3', $stats['pairs']);
        $this->assertSame('1', $stats['live']);
        $this->assertSame('1', $stats['manual']);
        $this->assertSame('1', $stats['stale']);
        $this->assertSame(['all' => 3, 'live' => 2, 'manual' => 1, 'fallback' => 0], $payload['status_counts']);

        $this->assertFalse($payload['freshness']['is_stale']);
        $this->assertTrue($payload['freshness']['endpoint_configured']);
        $this->assertSame('open.er-api.com', $payload['freshness']['provider']);
        $this->assertNotNull($payload['freshness']['last_live_at']);

        // Filters
        $manual = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.exchange-rates.data', ['source' => 'manual']))
            ->json();
        $this->assertSame(['KES'], array_column($manual['rows'], 'quote'));

        $search = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.exchange-rates.data', ['q' => 'bank']))
            ->json();
        $this->assertSame(['KES'], array_column($search['rows'], 'quote'));

        $byRate = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.exchange-rates.data', ['sort' => 'rate']))
            ->json();
        $this->assertSame(['NGN', 'KES', 'GHS'], array_column($byRate['rows'], 'quote'));

        // Rows default to the configured base, and an explicit base is honoured.
        $this->snapshot('NGN', 'USD', 0.00067, 'open.er-api.com', now()->subHour());
        $ngnBase = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.exchange-rates.data', ['base' => 'NGN']))
            ->json();
        $this->assertSame('NGN', $ngnBase['base']);
        $this->assertSame(['USD'], array_column($ngnBase['rows'], 'quote'));
    }

    public function test_a_pair_endpoint_returns_history_delta_and_the_live_reference(): void
    {
        $this->snapshot('USD', 'NGN', 1500, 'open.er-api.com', now()->subHours(5));
        $this->snapshot('USD', 'NGN', 1600, 'manual_admin', now()->subHour(), false, 'CBN rate');
        $this->snapshot('USD', 'NGN', 1580, 'manual_admin', now()->subMinutes(10));

        $pair = $this->actingAs($this->admin('admin'), 'admin')
            ->getJson(route('admin.exchange-rates.show', ['base' => 'usd', 'quote' => 'ngn']))
            ->assertOk()
            ->json('pair');

        $this->assertSame('USD', $pair['base']);
        $this->assertSame('NGN', $pair['quote']);
        $this->assertSame('1,580.00', $pair['current']['rate']);
        $this->assertTrue($pair['current']['is_manual']);
        $this->assertSame('1,600.00', $pair['previous']['rate']);
        $this->assertSame(-1.25, $pair['delta_percent']);
        $this->assertSame('1,500.00', $pair['live_reference']['rate']);
        $this->assertCount(3, $pair['history']);
        $this->assertEqualsWithDelta(1580.0, (float) $pair['manual']['rate'], 0.000001);
        $this->assertContains('NGN', $pair['currencies']);
        $this->assertNotContains('USD', $pair['currencies']);
        $this->assertTrue($pair['can_edit']);
    }

    // -----------------------------------------------------------------------
    // Manual overrides
    // -----------------------------------------------------------------------

    public function test_a_manual_rate_is_stored_with_provenance_and_used_by_the_converter(): void
    {
        $this->snapshot('USD', 'NGN', 1500, 'open.er-api.com', now()->subHours(2));
        $admin = $this->admin('admin');

        // Before the override: 1,600 NGN at 1,500/USD ≈ 1.0667 USD.
        $this->assertSame(107, app(CurrencyConverter::class)->convertMinor(160000, 'NGN', 'USD')['amount_minor']);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), [
                'base' => 'USD',
                'quote' => 'ngn',
                'rate' => 1600,
                'note' => 'Bank rate for today',
            ])
            ->assertOk()
            ->json();

        $this->assertStringContainsString('1 USD = 1,600.00 NGN', $response['message']);
        $this->assertSame('NGN', $response['pair']['quote']);
        $this->assertSame('1,600.00', $response['pair']['current']['rate']);
        $this->assertSame('Manual override', $response['pair']['current']['source_label']);
        $this->assertSame(['NGN'], array_column($response['data']['rows'], 'quote'));

        $this->assertDatabaseHas('exchange_rate_snapshots', [
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'source' => 'manual_admin',
            'is_fallback' => false,
            'note' => 'Bank rate for today',
            'updated_by_admin_id' => $admin->id,
        ]);

        $converted = app(CurrencyConverter::class)->convertMinor(160000, 'NGN', 'USD');
        $this->assertSame(100, $converted['amount_minor']);
        $this->assertEqualsWithDelta(1 / 1600, $converted['rate'], 0.000000001);

        $this->assertDatabaseHas('audit_logs', [
            'actor_admin_id' => $admin->id,
            'action' => 'exchange_rate.manual_update',
            'entity_id' => 'USD/NGN',
        ]);

        $audit = AuditLog::query()->where('action', 'exchange_rate.manual_update')->firstOrFail();
        $this->assertSame('1500.000000000000', $audit->before_values['rate']);
        $this->assertSame('Bank rate for today', $audit->after_values['note']);
    }

    public function test_a_manual_rate_requires_a_positive_number_and_a_tracked_currency(): void
    {
        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'NGN'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rate');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'NGN', 'rate' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rate');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'USD', 'rate' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'ZZZ', 'rate' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote');

        $this->assertSame(0, ExchangeRateSnapshot::query()->count());
    }

    // -----------------------------------------------------------------------
    // Live reload
    // -----------------------------------------------------------------------

    public function test_reloading_live_rates_writes_fresh_snapshots_and_audits(): void
    {
        $this->snapshot('USD', 'NGN', 1400, 'demo_seed_not_live', now()->subDays(3), true);

        Http::fake([
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'USD',
                'time_last_update_unix' => 1764200000,
                'rates' => [
                    'USD' => 1,
                    'NGN' => 1525.5,
                    'GHS' => 11.8,
                    'KES' => 129.2,
                    'XYZ' => 4.2,
                ],
            ]),
        ]);

        $admin = $this->admin('admin');
        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.refresh'), ['base' => 'USD'])
            ->assertOk()
            ->json();

        $this->assertSame('3 live rates refreshed from open.er-api.com.', $response['message']);
        $this->assertSame(3, $response['summary']['updated']);
        $this->assertSame(1, $response['summary']['skipped']);
        $this->assertCount(3, $response['data']['rows']);

        foreach (['NGN' => 1525.5, 'GHS' => 11.8, 'KES' => 129.2] as $quote => $rate) {
            $this->assertDatabaseHas('exchange_rate_snapshots', [
                'base_currency' => 'USD',
                'quote_currency' => $quote,
                'source' => 'open.er-api.com',
                'is_fallback' => false,
                'updated_by_admin_id' => $admin->id,
            ]);
            $latest = ExchangeRateSnapshot::query()
                ->where('base_currency', 'USD')
                ->where('quote_currency', $quote)
                ->orderByDesc('fetched_at')
                ->firstOrFail();
            $this->assertEqualsWithDelta($rate, (float) $latest->rate, 0.000001);
            $this->assertNotNull($latest->source_published_at);
        }

        $this->assertSame(0, ExchangeRateSnapshot::query()->where('quote_currency', 'XYZ')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'exchange_rate.live_refresh', 'actor_admin_id' => $admin->id]);

        $rows = collect($response['data']['rows'])->keyBy('quote');
        $this->assertFalse($rows['NGN']['stale']);
        $this->assertSame('Live · open.er-api.com', $rows['NGN']['source_label']);
        $this->assertSame('1,525.50', $rows['NGN']['rate']);
    }

    public function test_reloading_normalises_a_feed_quoted_in_another_base(): void
    {
        Http::fake([
            '*' => Http::response([
                'result' => 'success',
                'base_code' => 'GBP',
                'time_last_update_unix' => 1764200000,
                'rates' => ['GBP' => 1, 'USD' => 1.25, 'NGN' => 1875],
            ]),
        ]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.exchange-rates.refresh'), ['base' => 'USD'])
            ->assertOk();

        $ngn = ExchangeRateSnapshot::query()
            ->where('base_currency', 'USD')
            ->where('quote_currency', 'NGN')
            ->firstOrFail();

        // 1875 NGN per GBP ÷ 1.25 USD per GBP = 1500 NGN per USD.
        $this->assertEqualsWithDelta(1500.0, (float) $ngn->rate, 0.000001);
        // 1 USD = 1/1.25 GBP = 0.8 GBP, so the feed base itself is still tracked.
        $gbp = ExchangeRateSnapshot::query()->where('base_currency', 'USD')->where('quote_currency', 'GBP')->firstOrFail();
        $this->assertEqualsWithDelta(0.8, (float) $gbp->rate, 0.000001);
    }

    public function test_an_http_error_from_the_feed_is_reported_with_manual_fallback(): void
    {
        Http::fake(['*' => Http::response('upstream down', 503)]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.exchange-rates.refresh'))
            ->assertStatus(502)
            ->assertJsonPath('manual_available', true)
            ->assertJsonPath('message', 'The live exchange-rate source answered with HTTP 503. You can still edit rates manually.');
    }

    public function test_an_empty_feed_is_reported_instead_of_writing_nothing(): void
    {
        Http::fake(['*' => Http::response(['result' => 'success', 'rates' => []])]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.exchange-rates.refresh'))
            ->assertStatus(502)
            ->assertJsonPath('message', 'The live exchange-rate source returned no rates.');
    }

    public function test_an_unreachable_feed_is_reported_and_manual_editing_still_works(): void
    {
        Http::fake(function (): void {
            throw new ConnectionException('cURL error 28: operation timed out');
        });

        $admin = $this->admin('admin');
        $failed = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.refresh'))
            ->assertStatus(502)
            ->json();

        $this->assertStringContainsString('could not be reached', $failed['message']);
        $this->assertTrue($failed['manual_available']);

        // The console still works, and a manual rate still lands.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.exchange-rates.manual'), ['base' => 'USD', 'quote' => 'NGN', 'rate' => 1510])
            ->assertOk();

        $this->assertDatabaseHas('exchange_rate_snapshots', [
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'source' => 'manual_admin',
        ]);
    }

    public function test_a_reload_that_matches_no_tracked_currency_reports_instead_of_writing_nothing(): void
    {
        Http::fake(['*' => Http::response([
            'result' => 'success',
            'base_code' => 'USD',
            'rates' => ['USD' => 1, 'XYZ' => 2],
        ])]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.exchange-rates.refresh'))
            ->assertStatus(422)
            ->assertJsonPath('manual_available', true)
            ->assertJsonPath('message', 'The live source answered but returned none of the currencies this store tracks. Manual editing is still available.');

        $this->assertSame(0, ExchangeRateSnapshot::query()->count());
    }

    public function test_a_newer_live_reload_takes_over_from_an_older_manual_override(): void
    {
        $this->snapshot('USD', 'NGN', 1800, 'manual_admin', now()->subHour());

        Http::fake(['*' => Http::response([
            'result' => 'success',
            'base_code' => 'USD',
            'rates' => ['USD' => 1, 'NGN' => 1500],
        ])]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.exchange-rates.refresh'))
            ->assertOk();

        $latest = ExchangeRateSnapshot::query()
            ->where('base_currency', 'USD')
            ->where('quote_currency', 'NGN')
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertSame('open.er-api.com', $latest->source);
        $this->assertEqualsWithDelta(1500.0, (float) $latest->rate, 0.000001);
        $this->assertSame(107, app(CurrencyConverter::class)->convertMinor(160000, 'NGN', 'USD')['amount_minor']);
    }

    public function test_the_page_ships_the_live_reload_and_manual_controls(): void
    {
        // The shell ships the button and its id for the JS; the JS owns the busy state.
        $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.exchange-rates.index'))
            ->assertOk()
            ->assertSee('id="exReload"', false)
            ->assertSee('id="exManualOpen"', false)
            ->assertSee('id="exStatus"', false)
            ->assertSee('id="exDrawer"', false);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function snapshot(
        string $base,
        string $quote,
        float $rate,
        string $source,
        ?\DateTimeInterface $fetchedAt = null,
        bool $fallback = false,
        ?string $note = null,
    ): ExchangeRateSnapshot {
        return ExchangeRateSnapshot::query()->create([
            'base_currency' => $base,
            'quote_currency' => $quote,
            'rate' => $rate,
            'source' => $source,
            'is_fallback' => $fallback,
            'fetched_at' => $fetchedAt ?? now(),
            'note' => $note,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function rowFor(array $payload, string $quote): array
    {
        foreach ($payload['rows'] as $row) {
            if ($row['quote'] === $quote) {
                return $row;
            }
        }

        $this->fail('No row for '.$quote);
    }
}
