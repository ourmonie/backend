<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\PaymentEvent;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountProvisioner;
use App\Services\Gateways\MonnifyGateway;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Monnify collection rail.
 *
 * The rule this file exists to enforce: a webhook body is only ever a hint.
 * Whatever it claims, the transaction is re-read from Monnify's own API
 * before a kobo is posted, the member is matched through the reference we
 * minted when the account was reserved, and a second delivery of the same
 * event cannot produce a second credit.
 *
 * Signature handling follows what the provider actually does: the sandbox
 * signs nothing, live signs every delivery with an HMAC-SHA512 keyed by the
 * secret key - and a header that IS present must verify in either mode.
 */
class MonnifyWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSACTION_REFERENCE = 'MNFY|87|20230629132018|049239';

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        (new SystemSeeder)->run();
        (new RbacSeeder)->run();

        $this->configureMonnify('test');
    }

    /* ------------------------------ helpers ------------------------------- */

    /** @param array<string, string> $keys */
    private function configureMonnify(string $mode, array $keys = []): void
    {
        Setting::put('monnify.enabled', '1', 'monnify');
        Setting::put('monnify.mode', $mode, 'monnify');
        Setting::put('monnify.test_api_key', $keys['test_api_key'] ?? 'MK_TEST_KEY', 'monnify');
        Setting::put('monnify.test_secret_key', $keys['test_secret_key'] ?? 'TEST_SECRET_KEY', 'monnify');
        Setting::put('monnify.test_contract_code', '915483727511', 'monnify');
        Setting::put('monnify.live_api_key', $keys['live_api_key'] ?? 'MK_LIVE_KEY', 'monnify');
        Setting::put('monnify.live_secret_key', $keys['live_secret_key'] ?? 'LIVE_SECRET_KEY', 'monnify');
        Setting::put('monnify.live_contract_code', '915483727512', 'monnify');
    }

    /** A member whose wallet already carries a reserved Monnify account. */
    private function memberWithReservedAccount(string $accountReference = 'OMMN1'): Member
    {
        $this->sequence++;

        $user = User::factory()->create([
            'name' => 'Member '.$this->sequence,
            'email' => 'member'.$this->sequence.'@example.com',
        ]);

        $member = Member::create([
            'user_id' => $user->id,
            'member_number' => 'OM'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'referral_code' => 'REF'.$this->sequence,
            'membership_status' => 'active',
            'member_since' => now()->startOfDay(),
        ]);

        app(AccountProvisioner::class)->provisionFor($member);

        $member->wallet()->update([
            'provider' => 'monnify',
            'provider_reference' => $accountReference,
            'account_number' => '7025415989',
        ]);

        return $member->fresh();
    }

    private function event(array $overrides = []): array
    {
        return array_replace_recursive([
            'eventType' => 'SUCCESSFUL_TRANSACTION',
            'eventData' => [
                'transactionReference' => self::TRANSACTION_REFERENCE,
                'paymentReference' => self::TRANSACTION_REFERENCE,
                'amountPaid' => '5000.00',
                'paymentStatus' => 'PAID',
                'paymentMethod' => 'ACCOUNT_TRANSFER',
                'currency' => 'NGN',
                'product' => ['type' => 'RESERVED_ACCOUNT', 'reference' => 'OMMN1'],
                'customer' => ['email' => 'nobody@example.com', 'name' => 'A Member'],
            ],
        ], $overrides);
    }

    /**
     * The sandbox login and the authoritative transaction re-read.
     *
     * @param  array<string, mixed>  $query
     */
    private function fakeMonnify(array $query): void
    {
        Http::fake([
            '*/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseCode' => '0',
                'responseMessage' => 'success',
                'responseBody' => ['accessToken' => 'sandbox-token', 'expiresIn' => 3600],
            ]),
            '*/api/v2/merchant/transactions/query*' => Http::response([
                'requestSuccessful' => true,
                'responseCode' => '0',
                'responseMessage' => 'success',
                'responseBody' => $query,
            ]),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function deliver(array $body, array $headers = []): TestResponse
    {
        return $this->call(
            'POST',
            '/api/v1/webhooks/monnify',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $headers,
            json_encode($body)
        );
    }

    private function paidQuery(string $status = 'PAID'): array
    {
        return [
            'transactionReference' => self::TRANSACTION_REFERENCE,
            'paymentReference' => self::TRANSACTION_REFERENCE,
            'amountPaid' => '5000.00',
            'paymentStatus' => $status,
            'currency' => 'NGN',
            'paymentMethod' => 'ACCOUNT_TRANSFER',
        ];
    }

    private function walletBalance(Member $member): float
    {
        return (float) $member->accounts()->where('type', 'wallet')->value('balance');
    }

    /* ---------------------------- the happy path -------------------------- */

    public function test_a_delivery_is_verified_against_the_api_before_a_kobo_moves(): void
    {
        $member = $this->memberWithReservedAccount();
        $this->fakeMonnify($this->paidQuery());

        $this->deliver($this->event())->assertOk();

        $transaction = Transaction::where('member_id', $member->id)->firstOrFail();

        $this->assertSame(Transaction::WALLET_FUNDING, $transaction->type);
        $this->assertSame('monnify', $transaction->source);
        $this->assertSame('FUND_'.self::TRANSACTION_REFERENCE, $transaction->reference);
        $this->assertEqualsWithDelta(5000.0, (float) $transaction->amount, 0.001);
        $this->assertEqualsWithDelta(5000.0, $this->walletBalance($member), 0.001);

        // The float Monnify holds is its own asset, separate from Paystack's.
        $entries = LedgerEntry::where('transaction_id', $transaction->id)->get();
        $debit = $entries->firstWhere('direction', 'debit');

        $this->assertSame(
            '1004',
            LedgerAccount::findOrFail($debit->ledger_account_id)->code
        );

        $event = PaymentEvent::where('provider', 'monnify')->firstOrFail();
        $this->assertSame(PaymentEvent::STATUS_PROCESSED, $event->status);
        $this->assertSame($transaction->id, $event->transaction_id);
    }

    public function test_a_second_delivery_of_the_same_event_does_not_credit_twice(): void
    {
        $member = $this->memberWithReservedAccount();
        $this->fakeMonnify($this->paidQuery());

        $this->deliver($this->event())->assertOk();
        $this->deliver($this->event())->assertOk();

        $this->assertSame(
            1,
            Transaction::where('member_id', $member->id)->count(),
            'A replayed Monnify event must not produce a second wallet funding.'
        );
        $this->assertEqualsWithDelta(5000.0, $this->walletBalance($member), 0.001);
        $this->assertSame(1, PaymentEvent::where('provider', 'monnify')->count());
    }

    public function test_a_live_delivery_with_the_expected_signature_is_accepted(): void
    {
        $this->configureMonnify('live');

        $member = $this->memberWithReservedAccount();
        $this->fakeMonnify($this->paidQuery());

        $body = json_encode($this->event());

        $this->deliver($this->event(), [
            'HTTP_MONNIFY_SIGNATURE' => hash_hmac('sha512', $body, 'LIVE_SECRET_KEY'),
        ])->assertOk();

        $this->assertEqualsWithDelta(5000.0, $this->walletBalance($member), 0.001);
    }

    /* --------------------------- what is refused -------------------------- */

    public function test_a_signature_that_does_not_match_is_refused(): void
    {
        $this->memberWithReservedAccount();
        Http::fake();

        $this->deliver($this->event(), ['HTTP_MONNIFY_SIGNATURE' => str_repeat('a', 128)])
            ->assertStatus(401);

        $this->assertSame(0, Transaction::count());
    }

    public function test_a_live_delivery_with_no_signature_at_all_is_refused(): void
    {
        $this->configureMonnify('live');
        $this->memberWithReservedAccount();
        Http::fake();

        $this->deliver($this->event())->assertStatus(401);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, PaymentEvent::where('provider', 'monnify')->count());
    }

    public function test_webhooks_are_refused_while_the_gateway_is_switched_off(): void
    {
        Setting::put('monnify.enabled', '0', 'monnify');
        $this->memberWithReservedAccount();
        Http::fake();

        $this->deliver($this->event())->assertStatus(401);

        $this->assertSame(0, Transaction::count());
    }

    public function test_a_charge_monnify_still_calls_pending_is_not_credited(): void
    {
        $member = $this->memberWithReservedAccount();
        $this->fakeMonnify($this->paidQuery('PENDING'));

        $this->deliver($this->event())->assertOk();

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0.0, $this->walletBalance($member));
        $this->assertSame(
            PaymentEvent::STATUS_IGNORED,
            PaymentEvent::where('provider', 'monnify')->firstOrFail()->status
        );
    }

    public function test_a_credit_that_matches_no_member_is_reported_not_credited(): void
    {
        $this->memberWithReservedAccount('OMMN_SOMEBODY_ELSE');
        $this->fakeMonnify($this->paidQuery());

        $this->deliver($this->event())->assertStatus(500);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(
            PaymentEvent::STATUS_FAILED,
            PaymentEvent::where('provider', 'monnify')->firstOrFail()->status
        );
    }

    public function test_an_event_that_is_not_a_successful_transaction_is_ignored(): void
    {
        $this->memberWithReservedAccount();
        Http::fake();

        $this->deliver([
            'eventType' => 'WEBHOOK_URL_UPDATED',
            'eventData' => ['url' => 'https://example.com'],
        ])->assertOk();

        $this->assertSame(0, PaymentEvent::where('provider', 'monnify')->count());
        $this->assertSame(0, Transaction::count());
    }

    /* ----------------------------- signature ------------------------------ */

    public function test_the_signature_is_an_hmac_of_the_raw_body_keyed_with_the_secret(): void
    {
        $body = json_encode($this->event());

        $this->assertTrue(
            MonnifyGateway::verifySignature($body, hash_hmac('sha512', $body, 'TEST_SECRET_KEY')),
            'The sandbox secret must verify a sandbox signature.'
        );

        $this->assertTrue(
            MonnifyGateway::verifySignature($body, strtoupper(hash_hmac('sha512', $body, 'LIVE_SECRET_KEY'))),
            'A live signature must verify against the live secret, whatever case it arrives in.'
        );

        $this->assertFalse(
            MonnifyGateway::verifySignature($body, hash_hmac('sha512', $body, 'NOT_A_SAVED_KEY')),
            'A signature keyed with an unknown secret must never verify.'
        );

        $this->assertFalse(MonnifyGateway::verifySignature($body, ''));
    }
}
