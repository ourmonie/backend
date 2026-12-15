<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PRD 21 - a third collection rail (Monnify) and the manual bank transfer
 * channel, where a member is given a unique reference, pays the cooperative's
 * own bank directly and uploads the teller for review before the wallet moves.
 *
 * Every row here is additive. Settings are inserted only when the key has
 * never been seen, so re-running this migration can never overwrite a value
 * an operator has already configured, and the permissions are inserted by
 * code rather than by name so a renamed role keeps working.
 */
return new class extends Migration
{
    /**
     * [key, value, type, label, description]
     *
     * @var array<int, array{0:string,1:string,2:string,3:string,4:string}>
     */
    private const SETTINGS = [
        /* --------------------------- Funding rail --------------------------- */
        ['payment.default_rail', 'auto', 'string', 'Default funding rail', 'Which gateway issues member virtual accounts. auto follows the order Paystack, Flutterwave, Monnify.', false],

        /* ------------------------------- Monnify ------------------------------ */
        ['monnify.enabled', '0', 'boolean', 'Monnify enabled', 'Accept Monnify as an active payment gateway.', false],
        ['monnify.mode', 'test', 'string', 'Monnify environment', 'test or live. Sandbox keys sign sandbox requests, live keys sign live requests.', false],
        ['monnify.test_api_key', '', 'string', 'Sandbox API key', 'From Developers > API Keys & Contracts on the Monnify dashboard.', false],
        ['monnify.test_secret_key', '', 'string', 'Sandbox secret key', 'Signs sandbox requests and sandbox webhook signatures.', false],
        ['monnify.test_contract_code', '', 'string', 'Sandbox contract code', 'Contract code for the sandbox environment.', false],
        ['monnify.live_api_key', '', 'string', 'Live API key', 'From Developers > API Keys & Contracts on the live Monnify dashboard.', false],
        ['monnify.live_secret_key', '', 'string', 'Live secret key', 'Signs live requests and the monnify-signature webhook header.', false],
        ['monnify.live_contract_code', '', 'string', 'Live contract code', 'Contract code for the live environment.', false],
        ['monnify.preferred_banks', '', 'string', 'Preferred bank codes', 'Comma-separated Monnify bank codes. Empty means every partner bank.', false],

        /* --------------------------- Manual transfer -------------------------- */
        ['bank_transfer.enabled', '0', 'boolean', 'Manual bank transfer enabled', 'Members may request a reference, pay the cooperative bank directly and upload a receipt.', false],
        ['bank_transfer.bank_name', '', 'string', 'Bank name', 'Bank members transfer to, e.g. Guaranty Trust Bank.', false],
        ['bank_transfer.account_number', '', 'string', 'Account number', 'Account members transfer to.', false],
        ['bank_transfer.account_name', '', 'string', 'Account name', 'Account name members will see on their transfer.', false],
        ['bank_transfer.instructions', 'Transfer the exact amount to the account below, then upload the receipt or teller. Your wallet is credited after review.', 'string', 'Member instructions', 'Shown to the member when they request a reference.', false],
        ['bank_transfer.min_amount', '100', 'decimal', 'Minimum amount', 'Smallest amount a member may request a reference for.', false],
        ['bank_transfer.max_amount', '0', 'decimal', 'Maximum amount', 'Largest amount a member may request a reference for. 0 means no cap.', false],
        ['bank_transfer.max_open', '3', 'integer', 'Open references per member', 'How many unpaid references a member may hold at the same time.', false],
    ];

    private const PERMISSIONS = [
        ['payment.view', 'View bank transfers', 'finance', 'Read manual bank transfer requests, receipts and their review state.'],
        ['payment.review', 'Review bank transfers', 'finance', 'Approve or reject manual bank transfers and credit member wallets.'],
    ];

    /** role code => permission codes granted by default. */
    private const ROLE_GRANTS = [
        'operations' => ['payment.view', 'payment.review'],
        'finance' => ['payment.view', 'payment.review'],
        'coop_admin' => ['payment.view', 'payment.review'],
        'customer_support' => ['payment.view'],
        'auditor' => ['payment.view'],
    ];

    public function up(): void
    {
        $this->createBankTransfersTable();
        $this->seedSettings();
        $this->seedChartOfAccounts();
        $this->seedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transfers');
    }

    private function createBankTransfersTable(): void
    {
        if (Schema::hasTable('bank_transfers')) {
            return;
        }

        Schema::create('bank_transfers', function (Blueprint $table) {
            $table->id();

            // The code the member quotes at the bank. Unique, minted once and
            // never reused: it stays tied to this request from the moment it
            // is issued until a reviewer decides on it.
            $table->string('reference', 40)->unique();

            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 18, 2);

            // pending: reference issued, no receipt yet
            // awaiting_review: receipt uploaded, waiting on a reviewer
            // approved: wallet credited, transaction_id set
            // rejected / cancelled: terminal, no money moved
            $table->string('status', 20)->default('pending')->index();

            // Snapshot of the account the member was told to pay, so a later
            // settings edit cannot rewrite what an issued reference said.
            $table->string('bank_name', 120)->nullable();
            $table->string('account_number', 30)->nullable();
            $table->string('account_name', 120)->nullable();
            $table->text('instructions')->nullable();

            // The member's own source account, so a reviewer can match the
            // inflow without asking the member a second time.
            $table->string('payer_account_number', 30)->nullable();

            $table->string('receipt_path', 255)->nullable();
            $table->string('receipt_original_name', 190)->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->timestamp('receipt_uploaded_at')->nullable();

            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();

            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * insertOrIgnore against the unique key: a key that already exists is
     * left exactly as it is, so an operator's configured value survives a
     * redeploy and a re-run of this migration changes nothing.
     */
    private function seedSettings(): void
    {
        foreach (self::SETTINGS as [$key, $value, $type, $label, $description]) {
            DB::table('settings')->insertOrIgnore([
                'group' => explode('.', $key)[0],
                'key' => $key,
                'value' => $value,
                'type' => $type,
                'label' => $label,
                'description' => $description,
                'is_public' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The Monnify float is a separate asset from the Paystack float, so a
     * balance sheet can tell them apart. insertOrIgnore on the unique code:
     * a chart an operator has already edited is left alone.
     */
    private function seedChartOfAccounts(): void
    {
        if (! Schema::hasTable('ledger_accounts')) {
            return;
        }

        DB::table('ledger_accounts')->insertOrIgnore([
            'code' => '1004',
            'name' => 'Monnify Clearing',
            'type' => 'asset',
            'normal_side' => 'debit',
            'group' => 'clearing',
            'is_system' => true,
            'is_active' => true,
            'description' => 'Monnify collections held before they settle to the cooperative bank account.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedPermissions(): void
    {
        foreach (self::PERMISSIONS as [$code, $name, $group, $description]) {
            DB::table('permissions')->insertOrIgnore([
                'code' => $code,
                'name' => $name,
                'group' => $group,
                'description' => $description,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('code', array_column(self::PERMISSIONS, 0))
            ->pluck('id', 'code');

        foreach (self::ROLE_GRANTS as $roleCode => $codes) {
            $roleId = DB::table('roles')->where('code', $roleCode)->value('id');

            if ($roleId === null) {
                continue;
            }

            foreach ($codes as $code) {
                if (! isset($permissionIds[$code])) {
                    continue;
                }

                // Grants only. A role an operator has deliberately stripped
                // a permission from does not get it back on a deploy.
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionIds[$code],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
