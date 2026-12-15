<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankTransfer;
use App\Models\Member;
use App\Models\Setting;
use App\Services\Auditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Manual bank transfer, from the member's side (PRD 21).
 *
 * The member is given ONE reference, told which account to pay, and keeps
 * that reference until they upload the teller. Nothing here moves money: the
 * wallet is credited only when a reviewer approves, through the same
 * double-entry posting every other funding channel goes through.
 *
 * Bank details are snapshotted onto the request when it is created, so a
 * later settings edit can never rewrite what a member was told to pay, and
 * they are only ever served to the authenticated member who asked - never
 * through the public settings endpoint.
 */
class BankTransferController extends Controller
{
    private const DISK = 'local';

    /** Receipts a member may hold open at once, so references cannot be minted endlessly. */
    private const DEFAULT_MAX_OPEN = 3;

    /* ---------------------------------------------------------------------- */
    /* What the funding screen needs */
    /* ---------------------------------------------------------------------- */

    public function options(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $configured = $this->configured();
        $enabled = (bool) Setting::getValue('bank_transfer.enabled', false) && $configured;

        $open = $this->openCount($member);
        $maxOpen = $this->maxOpen();

        return response()->json([
            'enabled' => $enabled,
            'configured' => $configured,
            'bank_name' => (string) Setting::getValue('bank_transfer.bank_name', ''),
            'account_number' => (string) Setting::getValue('bank_transfer.account_number', ''),
            'account_name' => (string) Setting::getValue('bank_transfer.account_name', ''),
            'instructions' => (string) Setting::getValue('bank_transfer.instructions', ''),
            'min_amount' => $this->minAmount(),
            'max_amount' => $this->maxAmount(),
            'open_references' => $open,
            'max_open_references' => $maxOpen,
            'can_request' => $enabled && $open < $maxOpen && ! $member->hasBlockingHold(),
            'transfers' => $this->summarise(
                BankTransfer::where('member_id', $member->id)
                    ->latest('id')
                    ->limit(20)
                    ->get()
            ),
        ]);
    }

    /* ---------------------------------------------------------------------- */
    /* Requesting a reference */
    /* ---------------------------------------------------------------------- */

    public function store(Request $request): JsonResponse
    {
        $member = $this->member($request);

        if (! (bool) Setting::getValue('bank_transfer.enabled', false)) {
            throw ValidationException::withMessages([
                'amount' => ['Direct bank transfer is not available right now.'],
            ]);
        }

        if (! $this->configured()) {
            throw ValidationException::withMessages([
                'amount' => ['Direct bank transfer is not configured yet. Please use another funding option.'],
            ]);
        }

        if ($member->hasBlockingHold() || ! $member->isActive()) {
            throw ValidationException::withMessages([
                'account' => ['This action is restricted on your account. Please contact support.'],
            ]);
        }

        if ($this->openCount($member) >= $this->maxOpen()) {
            throw ValidationException::withMessages([
                'amount' => [sprintf(
                    'You already hold %d unpaid reference(s). Upload or cancel them before requesting another.',
                    $this->maxOpen()
                )],
            ]);
        }

        $validator = Validator::make($request->all(), [
            'amount' => ['required', 'numeric'],
            'payer_account_number' => ['nullable', 'string', 'digits:10'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $amount = round((float) $request->input('amount'), 2);
        $min = $this->minAmount();
        $max = $this->maxAmount();

        if ($amount < $min) {
            throw ValidationException::withMessages([
                'amount' => [sprintf('The minimum amount is ₦%s.', number_format($min, 2))],
            ]);
        }

        if ($max > 0 && $amount > $max) {
            throw ValidationException::withMessages([
                'amount' => [sprintf('The maximum amount is ₦%s.', number_format($max, 2))],
            ]);
        }

        $transfer = BankTransfer::create([
            'reference' => BankTransfer::generateReference(),
            'member_id' => $member->id,
            'amount' => $amount,
            'status' => BankTransfer::STATUS_PENDING,
            // Snapshot: what this member was told to pay, frozen at the moment
            // the reference was issued.
            'bank_name' => (string) Setting::getValue('bank_transfer.bank_name', ''),
            'account_number' => (string) Setting::getValue('bank_transfer.account_number', ''),
            'account_name' => (string) Setting::getValue('bank_transfer.account_name', ''),
            'instructions' => (string) Setting::getValue('bank_transfer.instructions', ''),
            'payer_account_number' => $request->input('payer_account_number'),
        ]);

        Auditor::record(
            'bank_transfer.requested',
            'payment',
            'Bank transfer reference '.$transfer->reference.' issued to '.$member->member_number,
            [],
            ['reference' => $transfer->reference, 'amount' => $amount],
            $transfer,
        );

        return response()->json([
            'message' => 'Reference created. Transfer the exact amount and upload your receipt.',
            'transfer' => $this->detail($transfer),
        ], 201);
    }

    /* ---------------------------------------------------------------------- */
    /* Reading and completing a request */
    /* ---------------------------------------------------------------------- */

    public function show(Request $request, string $reference): JsonResponse
    {
        $member = $this->member($request);

        $transfer = BankTransfer::where('member_id', $member->id)
            ->where('reference', $reference)
            ->firstOrFail();

        return response()->json(['transfer' => $this->detail($transfer)]);
    }

    /**
     * Attach the teller. This is the moment the reference stops being a
     * promise and becomes a claim a reviewer has to decide on.
     */
    public function uploadReceipt(Request $request, string $reference): JsonResponse
    {
        $member = $this->member($request);

        $transfer = BankTransfer::where('member_id', $member->id)
            ->where('reference', $reference)
            ->firstOrFail();

        if (! in_array($transfer->status, BankTransfer::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages([
                'receipt' => ['This reference is already closed and cannot be updated.'],
            ]);
        }

        $validator = Validator::make($request->all(), [
            'receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $file = $request->file('receipt');
        $extension = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $path = sprintf(
            'bank-transfers/%d/%s-%s.%s',
            $member->id,
            $reference,
            now()->format('YmdHis').bin2hex(random_bytes(3)),
            $extension
        );

        Storage::disk(self::DISK)->put($path, file_get_contents($file->getRealPath()));

        $previous = $transfer->receipt_path;

        $transfer->forceFill([
            'status' => BankTransfer::STATUS_AWAITING_REVIEW,
            'receipt_path' => $path,
            'receipt_original_name' => mb_substr($file->getClientOriginalName(), 0, 190),
            'receipt_mime' => (string) $file->getMimeType(),
            'receipt_uploaded_at' => now(),
        ])->save();

        // Only after the new file is on record: a failure here must never
        // leave the transfer pointing at a file that no longer exists.
        if ($previous !== null && $previous !== '') {
            Storage::disk(self::DISK)->delete($previous);
        }

        Auditor::record(
            'bank_transfer.receipt_uploaded',
            'payment',
            'Receipt uploaded for bank transfer '.$reference,
            ['status' => BankTransfer::STATUS_PENDING],
            ['status' => BankTransfer::STATUS_AWAITING_REVIEW, 'file' => $file->getClientOriginalName()],
            $transfer,
        );

        return response()->json([
            'message' => 'Receipt uploaded. Your wallet will be credited once it is reviewed.',
            'transfer' => $this->detail($transfer->refresh()),
        ]);
    }

    /** Withdraw a reference that was never paid. */
    public function cancel(Request $request, string $reference): JsonResponse
    {
        $member = $this->member($request);

        $transfer = BankTransfer::where('member_id', $member->id)
            ->where('reference', $reference)
            ->firstOrFail();

        if ($transfer->status !== BankTransfer::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'reference' => ['Only an unpaid reference can be cancelled.'],
            ]);
        }

        $transfer->forceFill(['status' => BankTransfer::STATUS_CANCELLED])->save();

        Auditor::record(
            'bank_transfer.cancelled',
            'payment',
            'Bank transfer reference '.$reference.' cancelled by the member',
            ['status' => BankTransfer::STATUS_PENDING],
            ['status' => BankTransfer::STATUS_CANCELLED],
            $transfer,
        );

        return response()->json([
            'message' => 'Reference cancelled.',
            'transfer' => $this->detail($transfer),
        ]);
    }

    /* ---------------------------------------------------------------------- */
    /* Helpers */
    /* ---------------------------------------------------------------------- */

    private function member(Request $request): Member
    {
        $member = $request->user()->member;

        if ($member === null) {
            abort(403, 'No member profile is attached to this account.');
        }

        return $member;
    }

    private function configured(): bool
    {
        foreach (['bank_name', 'account_number', 'account_name'] as $key) {
            if (trim((string) Setting::getValue('bank_transfer.'.$key, '')) === '') {
                return false;
            }
        }

        return true;
    }

    private function minAmount(): float
    {
        return max(0, (float) Setting::getValue('bank_transfer.min_amount', 0));
    }

    private function maxAmount(): float
    {
        return max(0, (float) Setting::getValue('bank_transfer.max_amount', 0));
    }

    private function maxOpen(): int
    {
        return max(1, (int) Setting::getValue('bank_transfer.max_open', self::DEFAULT_MAX_OPEN));
    }

    private function openCount(Member $member): int
    {
        return BankTransfer::where('member_id', $member->id)
            ->whereIn('status', BankTransfer::OPEN_STATUSES)
            ->count();
    }

    /** @param  Collection<int, BankTransfer>  $transfers */
    private function summarise($transfers): array
    {
        return $transfers->map(fn (BankTransfer $transfer) => [
            'reference' => $transfer->reference,
            'amount' => round((float) $transfer->amount, 2),
            'status' => $transfer->status,
            'has_receipt' => $transfer->hasReceipt(),
            'created_at' => optional($transfer->created_at)->toIso8601String(),
            'reviewed_at' => optional($transfer->reviewed_at)->toIso8601String(),
            'review_note' => $transfer->review_note,
        ])->values()->all();
    }

    private function detail(BankTransfer $transfer): array
    {
        return [
            'reference' => $transfer->reference,
            'amount' => round((float) $transfer->amount, 2),
            'status' => $transfer->status,
            'bank_name' => $transfer->bank_name,
            'account_number' => $transfer->account_number,
            'account_name' => $transfer->account_name,
            'instructions' => $transfer->instructions,
            'payer_account_number' => $transfer->payer_account_number,
            'has_receipt' => $transfer->hasReceipt(),
            'receipt_name' => $transfer->receipt_original_name,
            'receipt_uploaded_at' => optional($transfer->receipt_uploaded_at)->toIso8601String(),
            'review_note' => $transfer->review_note,
            'created_at' => optional($transfer->created_at)->toIso8601String(),
            'reviewed_at' => optional($transfer->reviewed_at)->toIso8601String(),
        ];
    }
}
