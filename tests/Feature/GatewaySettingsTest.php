<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Gateways\GatewayConfig;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three settings groups this task added, and the two rails they drive.
 *
 * Two properties matter more than the field list: a saved credential is
 * never echoed back to the browser, and the choice of which gateway issues
 * accounts is a setting rather than a hardcoded order - so an operator can
 * exercise a newly configured rail without first switching the incumbent off.
 */
class GatewaySettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        (new SystemSeeder)->run();
        (new RbacSeeder)->run();
    }

    private function admin(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', 'coop_admin')->firstOrFail()->id
        );

        Sanctum::actingAs($user);
    }

    private function makeMonnifyReady(): void
    {
        Setting::put('monnify.enabled', '1', 'monnify');
        Setting::put('monnify.mode', 'test', 'monnify');
        Setting::put('monnify.test_api_key', 'MK_TEST_ABC123', 'monnify');
        Setting::put('monnify.test_secret_key', 'SANDBOX_SECRET_ABC123', 'monnify');
        Setting::put('monnify.test_contract_code', '915483727511', 'monnify');
    }

    private function makePaystackReady(): void
    {
        Setting::put('paystack.enabled', '1', 'paystack');
        Setting::put('paystack.mode', 'test', 'paystack');
        Setting::put('paystack.test_secret_key', 'PAYSTACK_SECRET_ABC123', 'paystack');
    }

    /* ------------------------------- reading ------------------------------ */

    public function test_the_monnify_group_is_readable_and_reports_keys_as_presence_only(): void
    {
        $this->admin();
        $this->makeMonnifyReady();

        $response = $this->getJson('/api/v1/admin/settings/monnify')->assertOk();
        $data = $response->json('settings');

        $this->assertTrue($data['enabled']);
        $this->assertSame('test', $data['mode']);
        $this->assertSame('915483727511', $data['test_contract_code']);
        $this->assertTrue($data['test_api_key_set']);
        $this->assertTrue($data['test_secret_key_set']);
        $this->assertNotSame('MK_TEST_ABC123', $data['test_api_key']);
        $this->assertStringNotContainsString('SANDBOX_SECRET_ABC123', $response->getContent() ?? '');
        $this->assertStringNotContainsString('MK_TEST_ABC123', $response->getContent() ?? '');
    }

    public function test_the_manual_transfer_group_round_trips_its_configuration(): void
    {
        $this->admin();

        $this->putJson('/api/v1/admin/settings/bank_transfer', [
            'enabled' => true,
            'bank_name' => 'Guaranty Trust Bank',
            'account_number' => '0123456789',
            'account_name' => 'OurMonie Cooperative',
            'min_amount' => 500,
            'max_amount' => 250000,
            'max_open' => 4,
        ])->assertOk();

        $data = $this->getJson('/api/v1/admin/settings/bank_transfer')
            ->assertOk()
            ->json('settings');

        $this->assertTrue($data['enabled']);
        $this->assertSame('Guaranty Trust Bank', $data['bank_name']);
        $this->assertSame('0123456789', $data['account_number']);
        $this->assertSame(4, $data['max_open']);
    }

    public function test_an_account_number_that_is_not_an_account_number_is_refused(): void
    {
        $this->admin();

        $this->putJson('/api/v1/admin/settings/bank_transfer', [
            'account_number' => 'not-a-number',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('account_number');

        $this->putJson('/api/v1/admin/settings/bank_transfer', [
            'max_open' => 0,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('max_open');
    }

    public function test_private_gateway_settings_are_not_in_the_public_settings_response(): void
    {
        $this->makeMonnifyReady();

        $body = $this->getJson('/api/v1/public/settings')->assertOk()->getContent() ?? '';

        $this->assertStringNotContainsString('monnify', strtolower($body));
        $this->assertStringNotContainsString('ABC123', $body);
        $this->assertStringNotContainsString('Guaranty', $body);
    }

    /* ------------------------------ the rail ------------------------------ */

    public function test_the_funding_rail_defaults_to_the_first_ready_gateway(): void
    {
        $this->makePaystackReady();
        $this->makeMonnifyReady();

        $this->assertSame(GatewayConfig::PAYSTACK, GatewayConfig::activeGateway());
    }

    public function test_the_funding_rail_can_be_pinned_to_a_gateway_that_is_ready(): void
    {
        $this->admin();
        $this->makePaystackReady();
        $this->makeMonnifyReady();

        $this->putJson('/api/v1/admin/settings/payment', ['default_rail' => 'monnify'])
            ->assertOk();

        $this->assertSame(GatewayConfig::MONNIFY, GatewayConfig::activeGateway());
    }

    public function test_a_rail_that_is_not_ready_cannot_be_pinned(): void
    {
        $this->admin();
        $this->makePaystackReady();

        // Monnify has no keys yet, so pinning it must not silently fall back
        // to Paystack - it must fail loudly and leave the setting alone.
        $this->putJson('/api/v1/admin/settings/payment', ['default_rail' => 'monnify'])
            ->assertOk();

        $this->assertSame('monnify', Setting::getValue('payment.default_rail'));
        $this->assertNull(GatewayConfig::activeGateway());
        $this->assertSame(GatewayConfig::PAYSTACK, GatewayConfig::payoutGateway());
    }

    public function test_an_unknown_rail_is_refused(): void
    {
        $this->admin();

        $this->putJson('/api/v1/admin/settings/payment', ['default_rail' => 'stripe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_rail');
    }

    public function test_a_collections_only_gateway_never_carries_a_payout(): void
    {
        $this->admin();
        $this->makeMonnifyReady();

        $this->putJson('/api/v1/admin/settings/payment', ['default_rail' => 'monnify'])->assertOk();

        // Monnify collects but cannot send, so with no payout rail ready the
        // withdrawal path must report "nowhere to send it" rather than route
        // a payout into a collections-only gateway.
        $this->assertSame(GatewayConfig::MONNIFY, GatewayConfig::activeGateway());
        $this->assertNull(GatewayConfig::payoutGateway());
        $this->assertFalse(GatewayConfig::supportsPayout(GatewayConfig::MONNIFY));

        // With Paystack available it is picked for payouts even though
        // Monnify is the rail issuing accounts.
        $this->makePaystackReady();

        $this->assertSame(GatewayConfig::MONNIFY, GatewayConfig::activeGateway());
        $this->assertSame(GatewayConfig::PAYSTACK, GatewayConfig::payoutGateway());
    }

    /* --------------------------- the payments screen ---------------------- */

    public function test_the_payments_screen_no_longer_carries_the_event_log(): void
    {
        $this->admin();
        $response = $this->getJson('/api/v1/admin/payments')->assertOk();
        $this->assertNull($response->json('events'));
    }
    public function test_provider_events_are_paged_on_their_own_screen(): void
    {
        $this->admin();
        $response = $this->getJson('/api/v1/admin/payments/events')->assertOk();
        $this->assertIsArray($response->json('events'));
        $this->assertSame(10, $response->json('meta.per_page'));
        $this->assertArrayHasKey('total', $response->json('meta'));
        $this->assertArrayHasKey('last_page', $response->json('meta'));
        $this->assertArrayHasKey('current_page', $response->json('meta'));
    }
    public function test_a_member_without_settings_access_cannot_read_provider_events(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/admin/payments/events')->assertForbidden();
    }
    public function test_the_payments_screen_lists_monnify_alongside_the_existing_rails(): void
    {
        $this->admin();

        $response = $this->getJson('/api/v1/admin/payments')->assertOk();

        $this->assertSame(
            ['paystack', 'flutterwave', 'monnify'],
            array_column($response->json('gateways'), 'gateway')
        );

        $this->assertArrayHasKey('monnify', $response->json('webhooks'));
        $this->assertStringContainsString(
            '/webhooks/monnify',
            $response->json('webhooks.monnify.url')
        );

        $monnify = collect($response->json('gateways'))->firstWhere('gateway', 'monnify');

        $this->assertFalse($monnify['supports_payout']);
        $this->assertSame('Monnify', $monnify['label']);
    }

    public function test_a_monnify_key_pair_can_be_proven_before_it_is_switched_on(): void
    {
        $this->admin();
        $this->makeMonnifyReady();

        Http::fake([
            '*/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseCode' => '0',
                'responseBody' => ['accessToken' => 'token', 'expiresIn' => 3600],
            ]),
            '*/api/v1/merchant/transactions/search*' => Http::response([
                'requestSuccessful' => true,
                'responseCode' => '0',
                'responseBody' => ['content' => []],
            ]),
        ]);

        $this->postJson('/api/v1/admin/payments/test', ['gateway' => 'monnify'])
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('gateway', 'monnify');

        $this->assertStringContainsString(
            'Monnify test keys authenticate',
            $this->postJson('/api/v1/admin/payments/test', ['gateway' => 'monnify'])
                ->json('message')
        );
    }

    public function test_an_unrecognised_gateway_cannot_be_tested(): void
    {
        $this->admin();

        $this->postJson('/api/v1/admin/payments/test', ['gateway' => 'stripe'])
            ->assertStatus(422);
    }

    /* ------------------------------ permissions --------------------------- */

    public function test_a_role_that_may_only_look_cannot_rewrite_gateway_keys(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', 'auditor')->firstOrFail()->id
        );

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/admin/settings/monnify')->assertOk();

        $this->putJson('/api/v1/admin/settings/monnify', [
            'test_secret_key' => 'attacker-controlled',
        ])->assertForbidden();
    }

    /* --------------------------- the wildcard role ------------------------ */

    /**
     * Super Admin is granted `*`, and `hasPermission()` treats it as holding
     * everything. The session payload the client gates its routes on has to
     * say the same thing - otherwise a permission a later migration adds is
     * enforced by the API but hides the screen that would use it, and the
     * administrator is quietly locked out of their own tooling.
     */
    public function test_a_super_admin_session_carries_every_permission_the_client_gates_on(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', 'super_admin')->firstOrFail()->id
        );

        Sanctum::actingAs($user);

        $granted = $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->json('user.permissions');

        $this->assertContains('payment.view', $granted);
        $this->assertContains('payment.review', $granted);
        $this->assertContains('settings.general', $granted);

        $this->assertEqualsCanonicalizing(
            Permission::query()->pluck('code')->all(),
            $granted,
        );
    }
}
