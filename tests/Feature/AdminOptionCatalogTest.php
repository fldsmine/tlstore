<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\PaymentOption;
use App\Models\User;
use App\Models\UserPayoutProfile;
use App\Models\Wallet;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → deposit methods + withdrawal methods: the two standalone
 * catalogs that replaced the generic `/admin/modules/payment-options` and
 * `/admin/modules/withdrawal-options` CRUD screens and their raw JSON columns.
 */
class AdminOptionCatalogTest extends TestCase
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
    // Deposit methods
    // -----------------------------------------------------------------------

    public function test_the_payment_option_module_is_gone_and_legacy_urls_forward(): void
    {
        $this->assertNull(config('admin.modules.payment-options'));

        $option = $this->paymentOption(['gateway_alias' => 'naira']);
        $admin = $this->admin('finance');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/payment-options')
            ->assertRedirect(route('admin.payment-options.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/payment-options/create')
            ->assertRedirect(route('admin.payment-options.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/payment-options/'.$option->id.'/edit')
            ->assertRedirect(route('admin.payment-options.index', ['edit' => $option->id]));
    }

    public function test_the_deposit_methods_page_is_role_gated(): void
    {
        $this->get(route('admin.payment-options.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.payment-options.data'))->assertRedirect(route('admin.login'));

        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.payment-options.index'))
                ->assertOk()
                ->assertSee('window.TL_OPTIONS', false)
                ->assertSee('js/admin/options.js', false)
                ->assertSee('Deposit methods');
        }

        foreach (['content_admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.payment-options.index'))
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.payment-options.data'))
                ->assertForbidden();
        }
    }

    public function test_the_deposit_catalog_lists_accounts_with_charges_and_filters(): void
    {
        $naira = $this->paymentOption([
            'name' => 'NAIRA', 'gateway_alias' => 'naira', 'currency' => 'NGN', 'symbol' => '₦',
            'method_code' => 1003, 'rate' => 1500, 'order' => 1,
            'addresses' => ['1877702516 - BAV SERVICES - ACCESS BANK', '23293827323 - MERCY SMITH - GT BANK'],
        ]);
        $paypal = $this->paymentOption([
            'name' => 'PayPal', 'gateway_alias' => 'paypal', 'currency' => 'USD', 'symbol' => '$',
            'method_code' => 1004, 'rate' => 1, 'percent_charge' => 2, 'fixed_charge' => 1, 'order' => 2,
            'addresses' => ['payment@example.test'],
        ]);
        $this->paymentOption([
            'name' => 'GHANA CEDIS', 'gateway_alias' => 'ghana_cedis', 'currency' => 'CEDIS', 'symbol' => '₵',
            'method_code' => 1001, 'rate' => 16, 'status' => false, 'order' => 3,
            'addresses' => ['0508466528 - ODEI ROSE BIANTEY - VODAFONE'],
        ]);

        $admin = $this->admin('finance');

        $response = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data'))
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('rows.0.id', $naira->id)
            ->assertJsonPath('rows.0.key', 'naira')
            ->assertJsonPath('rows.0.active', true)
            ->assertJsonPath('rows.0.account_count', 2)
            ->assertJsonPath('rows.0.charge_label', 'No extra charge')
            ->assertJsonPath('rows.1.charge_label', '2% + $1')
            ->assertJsonStructure([
                'rows' => [[
                    'id', 'name', 'key', 'currency', 'symbol', 'method_code', 'rate', 'percent_charge',
                    'fixed_charge', 'charge_label', 'rate_label', 'active', 'status_label', 'status_tone',
                    'order', 'description', 'addresses', 'account_count', 'logo', 'logo_url', 'updated_at', 'can_delete',
                ]],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
                'stats' => [['label', 'value', 'hint']],
                'status_counts' => ['all', 'active', 'paused'],
                'filters' => ['q', 'status', 'currency', 'sort'],
                'currencies',
            ]);

        $this->assertSame(['1877702516 - BAV SERVICES - ACCESS BANK', '23293827323 - MERCY SMITH - GT BANK'], $response->json('rows.0.addresses'));
        $this->assertSame('1 USD = 1,500 NGN', $response->json('rows.0.rate_label'));
        $this->assertSame(2, $response->json('status_counts.active'));
        $this->assertSame(1, $response->json('status_counts.paused'));
        $this->assertContains('NGN', $response->json('currencies'));

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data').'?status=paused')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.name', 'GHANA CEDIS');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data').'?currency=ngn')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $naira->id);

        // Search reaches into the (former JSON) account list.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data').'?q=mercy')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $naira->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data').'?sort=name')
            ->assertJsonPath('rows.0.name', 'GHANA CEDIS');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.data').'?status=bogus&sort=bogus')
            ->assertJsonPath('filters.status', 'all')
            ->assertJsonPath('filters.sort', 'order');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.show', $paypal->id))
            ->assertOk()
            ->assertJsonPath('record.percent_charge', 2)
            ->assertJsonPath('record.status', true)
            ->assertJsonPath('record.addresses.0', 'payment@example.test');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.payment-options.show', 999999))
            ->assertNotFound();
    }

    public function test_a_deposit_method_can_be_created_edited_toggled_and_deleted(): void
    {
        $admin = $this->admin('finance');

        $created = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.payment-options.store'), [
                'name' => 'USDT TRC20',
                'gateway_alias' => 'usdt_trc20',
                'method_code' => 1005,
                'currency' => 'usdt',
                'symbol' => '₮',
                'rate' => 1,
                'percent_charge' => 0,
                'fixed_charge' => 1.5,
                'order' => 6,
                'description' => 'Pay to the wallet below',
                'status' => true,
                'addresses' => ['  TXYZ123  ', ''],
            ])
            ->assertCreated()
            ->assertJsonPath('record.key', 'usdt_trc20')
            ->assertJsonPath('record.currency', 'USDT')
            ->assertJsonPath('record.addresses', ['TXYZ123'])
            ->assertJsonPath('record.charge_label', '₮1.5');

        $id = (int) $created->json('record.id');
        $this->assertDatabaseHas('payment_options', ['id' => $id, 'currency' => 'USDT', 'gateway_alias' => 'usdt_trc20']);
        $this->assertSame(1, AuditLog::query()->where('action', 'payment_option.created')->where('entity_id', (string) $id)->count());

        // Duplicate keys are rejected.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.payment-options.store'), [
                'name' => 'Duplicate', 'gateway_alias' => 'usdt_trc20', 'method_code' => 1,
                'currency' => 'USD', 'rate' => 1, 'percent_charge' => 0, 'fixed_charge' => 0,
                'addresses' => ['x'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['gateway_alias']);

        // A method with no account cannot be saved: users would have nowhere to pay.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.payment-options.store'), [
                'name' => 'No accounts', 'gateway_alias' => 'no_accounts', 'method_code' => 1,
                'currency' => 'USD', 'rate' => 1, 'percent_charge' => 0, 'fixed_charge' => 0,
                'addresses' => [''],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['addresses']);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.payment-options.update', $id), [
                'name' => 'USDT TRC-20',
                'gateway_alias' => 'usdt_trc20',
                'method_code' => 1005,
                'currency' => 'USDT',
                'symbol' => '₮',
                'rate' => 1,
                'percent_charge' => 1,
                'fixed_charge' => 0,
                'order' => 6,
                'description' => 'Pay to the wallet below',
                'status' => true,
                'addresses' => ['TXYZ123', 'TABC456'],
            ])
            ->assertOk()
            ->assertJsonPath('record.name', 'USDT TRC-20')
            ->assertJsonPath('record.addresses', ['TXYZ123', 'TABC456'])
            ->assertJsonPath('record.charge_label', '1%');

        $this->assertSame(1, AuditLog::query()->where('action', 'payment_option.updated')->where('entity_id', (string) $id)->count());

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.payment-options.toggle', $id))
            ->assertOk()
            ->assertJsonPath('record.active', false);

        $this->assertDatabaseHas('payment_options', ['id' => $id, 'status' => false]);
        $this->assertSame(1, AuditLog::query()->where('action', 'payment_option.toggled')->where('entity_id', (string) $id)->count());

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.payment-options.destroy', $id))
            ->assertOk();

        $this->assertDatabaseMissing('payment_options', ['id' => $id]);
        $this->assertSame(1, AuditLog::query()->where('action', 'payment_option.deleted')->where('entity_id', (string) $id)->count());
    }

    // -----------------------------------------------------------------------
    // Withdrawal methods
    // -----------------------------------------------------------------------

    public function test_the_withdrawal_option_module_is_gone_and_legacy_urls_forward(): void
    {
        $this->assertNull(config('admin.modules.withdrawal-options'));

        $option = $this->withdrawalOption(['option_id' => 'bank_transfer']);
        $admin = $this->admin('finance');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/withdrawal-options')
            ->assertRedirect(route('admin.withdrawal-options.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/withdrawal-options/create')
            ->assertRedirect(route('admin.withdrawal-options.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/withdrawal-options/'.$option->id.'/edit')
            ->assertRedirect(route('admin.withdrawal-options.index', ['edit' => $option->id]));
    }

    public function test_the_withdrawal_methods_page_is_role_gated(): void
    {
        $this->get(route('admin.withdrawal-options.index'))->assertRedirect(route('admin.login'));

        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.withdrawal-options.index'))
                ->assertOk()
                ->assertSee('window.TL_OPTIONS', false)
                ->assertSee('Withdrawal methods');
        }

        $this->actingAs($this->admin('moderator'), 'admin')
            ->getJson(route('admin.withdrawal-options.data'))
            ->assertForbidden();
    }

    public function test_the_withdrawal_catalog_lists_fees_and_payout_fields(): void
    {
        $bank = $this->withdrawalOption([
            'option_id' => 'bank_transfer', 'name' => 'Bank Transfer', 'tax' => 10, 'min_withdrawal' => 16,
            'fields' => ['bank_name', 'account_number', 'account_name'], 'order' => 1,
        ]);
        $this->withdrawalOption([
            'option_id' => 'paypal', 'name' => 'PayPal', 'tax' => 4, 'min_withdrawal' => 20,
            'fields' => ['paypal_email'], 'is_available' => false, 'order' => 2,
        ]);

        $admin = $this->admin('finance');

        $response = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawal-options.data'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('rows.0.id', $bank->id)
            ->assertJsonPath('rows.0.tax_label', '10%')
            ->assertJsonPath('rows.0.min_label', '16 USD')
            ->assertJsonPath('rows.0.fields', ['bank_name', 'account_number', 'account_name'])
            ->assertJsonPath('rows.0.field_labels', ['Bank name', 'Account number', 'Account name'])
            ->assertJsonPath('rows.0.fee_example', '100 USD → 90 USD after the 10% fee')
            ->assertJsonPath('rows.0.can_delete', true)
            ->assertJsonPath('status_counts.available', 1)
            ->assertJsonPath('status_counts.paused', 1)
            ->assertJsonStructure([
                'rows' => [[
                    'id', 'name', 'key', 'icon', 'description', 'currency', 'tax', 'tax_label',
                    'min_withdrawal', 'min_label', 'fee_example', 'fields', 'field_labels',
                    'available', 'status_label', 'status_tone', 'order', 'usage', 'can_delete', 'updated_at',
                ]],
                'stats' => [['label', 'value', 'hint']],
                'filters',
            ]);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawal-options.data').'?status=paused')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.key', 'paypal');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawal-options.data').'?sort=fee')
            ->assertJsonPath('rows.0.key', 'bank_transfer');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawal-options.data').'?q=bank_name')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $bank->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawal-options.show', $bank->id))
            ->assertOk()
            ->assertJsonPath('record.is_available', true)
            ->assertJsonPath('record.usage', 0)
            ->assertJsonPath('record.payout_profiles', 0);
    }

    public function test_a_withdrawal_method_can_be_created_edited_and_toggled(): void
    {
        $admin = $this->admin('finance');

        $created = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawal-options.store'), [
                'name' => 'Crypto (USDT)',
                'option_id' => 'crypto',
                'icon' => '₿',
                'currency' => 'usd',
                'tax' => 7.5,
                'min_withdrawal' => 25,
                'order' => 4,
                'description' => 'USDT BEP20 payouts',
                'is_available' => true,
                'fields' => ['Wallet_Address', 'network', 'network'],
            ])
            ->assertCreated()
            ->assertJsonPath('record.key', 'crypto')
            ->assertJsonPath('record.currency', 'USD')
            ->assertJsonPath('record.tax_label', '7.5%')
            ->assertJsonPath('record.fields', ['wallet_address', 'network'])
            ->assertJsonPath('record.field_labels', ['Wallet address', 'Network']);

        $id = (int) $created->json('record.id');
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal_option.created')->where('entity_id', (string) $id)->count());

        // Field keys must be machine-safe, and at least one is required.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawal-options.store'), [
                'name' => 'Bad', 'option_id' => 'bad', 'currency' => 'USD', 'tax' => 0, 'min_withdrawal' => 0,
                'fields' => ['Bank Name!'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fields.0']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawal-options.store'), [
                'name' => 'No fields', 'option_id' => 'no_fields', 'currency' => 'USD', 'tax' => 0, 'min_withdrawal' => 0,
                'fields' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fields']);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.withdrawal-options.update', $id), [
                'name' => 'Crypto (USDT BEP20)',
                'option_id' => 'crypto',
                'icon' => '₿',
                'currency' => 'USD',
                'tax' => 5,
                'min_withdrawal' => 20,
                'order' => 4,
                'description' => 'USDT BEP20 payouts',
                'is_available' => true,
                'fields' => ['wallet_address', 'network', 'memo'],
            ])
            ->assertOk()
            ->assertJsonPath('record.name', 'Crypto (USDT BEP20)')
            ->assertJsonPath('record.fields', ['wallet_address', 'network', 'memo'])
            ->assertJsonPath('record.min_label', '20 USD');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawal-options.toggle', $id))
            ->assertOk()
            ->assertJsonPath('record.available', false);

        $this->assertDatabaseHas('withdrawal_options', ['id' => $id, 'is_available' => false]);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal_option.toggled')->where('entity_id', (string) $id)->count());
    }

    public function test_a_method_in_use_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $admin = $this->admin('finance');
        $free = $this->withdrawalOption(['option_id' => 'paypal_free', 'name' => 'PayPal']);
        $used = $this->withdrawalOption(['option_id' => 'bank_used', 'name' => 'Bank Transfer']);

        $user = $this->user();
        $wallet = Wallet::query()->create([
            'user_id' => $user->id, 'wallet_type' => 'referral', 'currency' => 'NGN', 'status' => 'active',
        ]);
        $wallet->forceFill(['balance_minor' => 100000])->save();

        WithdrawalRequest::query()->create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'withdrawal_option_id' => $used->id,
            'amount_minor' => 50000,
            'fee_minor' => 5000,
            'currency' => 'NGN',
            'payout_details' => ['bank_name' => 'GTBank', 'account_number' => '0123456789'],
            'status' => 'pending',
            'requested_at' => now(),
            'idempotency_key' => 'wd-'.Str::uuid(),
        ]);

        UserPayoutProfile::query()->create([
            'user_id' => $user->id,
            'withdrawal_option_id' => $free->id,
            'details' => ['paypal_email' => 'ada@example.test'],
        ]);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.withdrawal-options.destroy', $used->id))
            ->assertStatus(409)
            ->assertJsonPath('message', fn ($message) => str_contains((string) $message, 'cannot be deleted'));

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.withdrawal-options.destroy', $free->id))
            ->assertStatus(409);

        $unused = $this->withdrawalOption(['option_id' => 'crypto_free', 'name' => 'Crypto']);
        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.withdrawal-options.destroy', $unused->id))
            ->assertOk();

        $this->assertDatabaseMissing('withdrawal_options', ['id' => $unused->id]);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal_option.deleted')->where('entity_id', (string) $unused->id)->count());
    }

    public function test_the_navigation_points_at_the_new_pages(): void
    {
        $this->actingAs($this->admin('finance'), 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.payment-options.index'), false)
            ->assertSee(route('admin.withdrawal-options.index'), false)
            ->assertDontSee('/admin/modules/payment-options', false)
            ->assertDontSee('/admin/modules/withdrawal-options', false);
    }

    // -----------------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst($role).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function user(): User
    {
        return User::query()->create([
            'full_name' => 'Options Tester',
            'username' => 'options-'.Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function paymentOption(array $overrides = []): PaymentOption
    {
        static $counter = 0;
        $counter++;

        return PaymentOption::query()->create(array_merge([
            'name' => 'Method '.$counter,
            'currency' => 'NGN',
            'symbol' => '₦',
            'method_code' => 1000 + $counter,
            'gateway_alias' => 'method-'.$counter.'-'.Str::lower(Str::random(4)),
            'percent_charge' => 0,
            'fixed_charge' => 0,
            'rate' => 1,
            'status' => true,
            'description' => 'Pay to the account below',
            'addresses' => ['0123456789 - TEST ACCOUNT - TEST BANK'],
            'logo' => 'payment/bank.png',
            'order' => 1,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function withdrawalOption(array $overrides = []): WithdrawalOption
    {
        static $counter = 0;
        $counter++;

        return WithdrawalOption::query()->create(array_merge([
            'option_id' => 'method_'.$counter.'_'.Str::lower(Str::random(4)),
            'name' => 'Method '.$counter,
            'icon' => '🏦',
            'description' => 'Transfer to your account',
            'fields' => ['account_number'],
            'currency' => 'USD',
            'tax' => 10,
            'min_withdrawal' => 16,
            'is_available' => true,
            'order' => 1,
        ], $overrides));
    }
}
