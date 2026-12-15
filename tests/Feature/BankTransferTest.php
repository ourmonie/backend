<?php

namespace Tests\Feature;

use App\Models\BankTransfer;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\MemberAccount;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The manual bank transfer channel, end to end.
 *
 * What is being pinned down: a reference is unique to the member it was
 * issued to, the bank details are frozen at the moment of issue, money only
 * moves on an approval that is both permitted and idempotent, and the receipt
 * - the evidence the approval rests on - is only ever reachable by staff who
 * hold the permission to see it.
 */
class BankTransferTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Roles, permissions, the chart of accounts and the settings rows
        // are all data - the gates and the postings under test need them.
        (new SystemSeeder)->run();
        (new RbacSeeder)->run();
    }

    /* ------------------------------ helpers ------------------------------- */

    private function makeMember(): Member
    {
        $this->sequence++;

        $user = User::factory()->create([
            'name' => 'Member '.$this->sequence,
        ]);

        return Member::create([
            'user_id' => $user->id,
            'member_number' => 'OM'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'referral_code' => 'REF'.$this->sequence,
            'membership_status' => 'active',
            'member_since' => now()->subDays($this->sequence)->startOfDay(),
        ]);
    }

    private function staffWithRole(string $roleCode): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', $roleCode)->firstOrFail()->id
        );

        return $user;
    }

    /** Turn the channel on with a bank a member could actually pay into. */
    private function configureChannel(): void
    {
        Setting::put('bank_transfer.enabled', '1', 'bank_transfer');
        Setting::put('bank_transfer.bank_name', 'Guaranty Trust Bank', 'bank_transfer');
        Setting::put('bank_transfer.account_number', '0123456789', 'bank_transfer');
        Setting::put('bank_transfer.account_name', 'OurMonie Cooperative', 'bank_transfer');
        Setting::put('bank_transfer.min_amount', '100', 'bank_transfer');
        Setting::put('bank_transfer.max_amount', '5000', 'bank_transfer');
        Setting::put('bank_transfer.max_open', '2', 'bank_transfer');
    }

    private function issue(Member $member, float $amount = 1000): BankTransfer
    {
        Sanctum::actingAs($member->user);

        return BankTransfer::where('reference', $this->postJson('/api/v1/payments/bank-transfers', [
            'amount' => $amount,
        ])->assertStatus(201)->json('transfer.reference'))->firstOrFail();
    }

    private function attachReceipt(Member $member, BankTransfer $transfer): void
    {
        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/receipt', [
            'receipt' => UploadedFile::fake()->create('teller.pdf', 64, 'application/pdf'),
        ])->assertOk();
    }

    private function walletBalance(Member $member): float
    {
        return (float) $member->accounts()
            ->where('type', MemberAccount::TYPE_WALLET)
            ->value('balance');
    }

    /* --------------------------- issuing a reference ---------------------- */

    public function test_the_channel_stays_closed_until_an_operator_has_configured_it(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/payments/bank-transfers')
            ->assertOk()
            ->assertJsonPath('enabled', false);

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 1000])
            ->assertStatus(422);

        $this->configureChannel();

        $this->getJson('/api/v1/payments/bank-transfers')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('bank_name', 'Guaranty Trust Bank');
    }

    public function test_a_reference_is_unique_to_its_member(): void
    {
        $this->configureChannel();

        $first = $this->issue($this->makeMember());
        $second = $this->issue($this->makeMember());

        $this->assertStringStartsWith('OMBT', $first->reference);
        $this->assertNotSame($first->reference, $second->reference);
        $this->assertLessThanOrEqual(40, strlen($first->reference));
    }

    public function test_the_bank_details_are_frozen_with_the_reference(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        // An operator reconfigures the account while a reference is open.
        Setting::put('bank_transfer.bank_name', 'Zenith Bank', 'bank_transfer');
        Setting::put('bank_transfer.account_number', '9999999999', 'bank_transfer');

        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/payments/bank-transfers/'.$transfer->reference)
            ->assertOk()
            ->assertJsonPath('transfer.bank_name', 'Guaranty Trust Bank')
            ->assertJsonPath('transfer.account_number', '0123456789');
    }

    public function test_an_amount_outside_the_configured_band_is_refused(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 50])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 5001])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 100])
            ->assertStatus(201);

        $this->assertDatabaseCount('bank_transfers', 1);
    }

    public function test_a_member_cannot_hold_more_open_references_than_allowed(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();

        $this->issue($member);
        $this->issue($member);

        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 1000])
            ->assertStatus(422);

        $this->assertDatabaseCount('bank_transfers', 2);

        // Closing one frees a slot again.
        $open = BankTransfer::where('member_id', $member->id)->first();

        $this->postJson('/api/v1/payments/bank-transfers/'.$open->reference.'/cancel')
            ->assertOk();

        $this->postJson('/api/v1/payments/bank-transfers', ['amount' => 1000])
            ->assertStatus(201);
    }

    /* ------------------------------ receipts ------------------------------ */

    public function test_uploading_a_receipt_moves_the_request_into_review(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        $this->assertSame(BankTransfer::STATUS_PENDING, $transfer->status);

        $this->attachReceipt($member, $transfer);

        $transfer->refresh();

        $this->assertSame(BankTransfer::STATUS_AWAITING_REVIEW, $transfer->status);
        $this->assertTrue($transfer->hasReceipt());
        $this->assertNotEmpty($transfer->receipt_uploaded_at);
    }

    public function test_a_file_that_is_not_a_teller_is_refused(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/receipt', [
            'receipt' => UploadedFile::fake()->create('notes.txt', 8, 'text/plain'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors('receipt');

        $this->assertFalse($transfer->refresh()->hasReceipt());
    }

    public function test_a_closed_request_cannot_take_another_receipt(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
        ])->assertOk();

        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/receipt', [
            'receipt' => UploadedFile::fake()->create('again.pdf', 8, 'application/pdf'),
        ])->assertStatus(422);
    }

    public function test_only_an_unpaid_reference_can_be_cancelled(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($member->user);

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/cancel')
            ->assertStatus(422);

        $this->assertSame(
            BankTransfer::STATUS_AWAITING_REVIEW,
            $transfer->refresh()->status
        );
    }

    /* ------------------------------- privacy ------------------------------ */

    public function test_a_member_cannot_touch_another_members_reference(): void
    {
        $this->configureChannel();

        $owner = $this->makeMember();
        $stranger = $this->makeMember();
        $transfer = $this->issue($owner);

        Sanctum::actingAs($stranger->user);

        $this->getJson('/api/v1/payments/bank-transfers/'.$transfer->reference)
            ->assertNotFound();

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/cancel')
            ->assertNotFound();

        $this->postJson('/api/v1/payments/bank-transfers/'.$transfer->reference.'/receipt', [
            'receipt' => UploadedFile::fake()->create('teller.pdf', 8, 'application/pdf'),
        ])->assertNotFound();

        $this->assertSame(
            BankTransfer::STATUS_PENDING,
            $transfer->refresh()->status
        );
    }

    public function test_the_review_queue_is_not_readable_without_the_permission(): void
    {
        $this->configureChannel();

        Sanctum::actingAs($this->staffWithRole('kyc_officer'));

        $this->getJson('/api/v1/admin/bank-transfers')->assertForbidden();
        $this->postJson('/api/v1/admin/bank-transfers/1/review', ['decision' => 'approve'])
            ->assertForbidden();
    }

    public function test_the_receipt_is_not_streamable_without_the_permission(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);
        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($this->staffWithRole('kyc_officer'));

        $this->get('/api/v1/admin/bank-transfers/'.$transfer->id.'/receipt')
            ->assertForbidden();
    }

    public function test_a_reviewer_who_may_only_look_cannot_decide(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);
        $this->attachReceipt($member, $transfer);

        // The auditor holds payment.view but not payment.review: read-only by
        // contract, so the approval action must be closed to it.
        Sanctum::actingAs($this->staffWithRole('auditor'));

        $this->getJson('/api/v1/admin/bank-transfers')
            ->assertOk()
            ->assertJsonPath('transfers.0.reference', $transfer->reference);

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
        ])->assertForbidden();

        $this->assertSame(BankTransfer::STATUS_AWAITING_REVIEW, $transfer->refresh()->status);
    }

    /* ------------------------------ approval ------------------------------ */

    public function test_approval_requires_a_receipt(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
        ])->assertStatus(422);

        $this->assertSame(BankTransfer::STATUS_PENDING, $transfer->refresh()->status);
        $this->assertSame(0.0, $this->walletBalance($member));
    }

    public function test_approval_credits_the_wallet_once_through_the_ledger(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member, 2500);
        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
            'note' => 'Teller matched to the cooperative account.',
        ])->assertOk();

        $transfer->refresh();

        $this->assertSame(BankTransfer::STATUS_APPROVED, $transfer->status);
        $this->assertNotNull($transfer->transaction_id);
        $this->assertEqualsWithDelta(2500.0, $this->walletBalance($member), 0.001);

        // The credit is a double-entry posting, not a balance write: cash at
        // bank grows, the member's liability grows by exactly the same amount.
        $transaction = Transaction::findOrFail($transfer->transaction_id);

        $this->assertSame('FUND_'.$transfer->reference, $transaction->reference);
        $this->assertSame(Transaction::WALLET_FUNDING, $transaction->type);
        $this->assertSame('manual', $transaction->source);

        $entries = LedgerEntry::where('transaction_id', $transaction->id)->get();

        $this->assertCount(2, $entries);
        $this->assertEqualsWithDelta(
            2500.0,
            $entries->where('direction', 'debit')->sum('amount'),
            0.001
        );
        $this->assertEqualsWithDelta(
            2500.0,
            $entries->where('direction', 'credit')->sum('amount'),
            0.001
        );

        $debit = $entries->firstWhere('direction', 'debit');
        $this->assertSame(
            LedgerAccount::CASH_AT_BANK,
            LedgerAccount::findOrFail($debit->ledger_account_id)->code
        );
    }

    public function test_a_second_review_cannot_credit_the_same_transfer_twice(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member, 1500);
        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
        ])->assertOk();

        // A second reviewer - or the same one clicking again - must be told
        // the request is already closed, and no second credit may exist.
        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'approve',
        ])->assertStatus(409);

        $this->assertEqualsWithDelta(1500.0, $this->walletBalance($member), 0.001);
        $this->assertSame(
            1,
            Transaction::where('reference', 'FUND_'.$transfer->reference)->count()
        );
    }

    public function test_refusal_needs_a_reason_and_moves_no_money(): void
    {
        $this->configureChannel();

        $member = $this->makeMember();
        $transfer = $this->issue($member, 1200);
        $this->attachReceipt($member, $transfer);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'reject',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->postJson('/api/v1/admin/bank-transfers/'.$transfer->id.'/review', [
            'decision' => 'reject',
            'note' => 'The teller amount does not match the reference.',
        ])->assertOk();

        $transfer->refresh();

        $this->assertSame(BankTransfer::STATUS_REJECTED, $transfer->status);
        $this->assertNull($transfer->transaction_id);
        $this->assertSame(0.0, $this->walletBalance($member));
        $this->assertSame(0, Transaction::where('reference', 'FUND_'.$transfer->reference)->count());
    }

    public function test_the_queue_reports_what_is_waiting_and_what_it_is_worth(): void
    {
        $this->configureChannel();

        $one = $this->makeMember();
        $two = $this->makeMember();

        $this->issue($one, 1000);

        $awaiting = $this->issue($two, 700);
        $this->attachReceipt($two, $awaiting);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $queue = $this->getJson('/api/v1/admin/bank-transfers')->assertOk();

        $this->assertSame(1, $queue->json('summary.awaiting_review.count'));
        $this->assertEqualsWithDelta(700.0, (float) $queue->json('summary.awaiting_review.amount'), 0.01);
        $this->assertSame(1, $queue->json('summary.pending.count'));
        $this->assertSame(2, $queue->json('summary.open_count'));

        $this->getJson('/api/v1/admin/bank-transfers?status=awaiting_review')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('transfers.0.reference', $awaiting->reference);
    }
}
