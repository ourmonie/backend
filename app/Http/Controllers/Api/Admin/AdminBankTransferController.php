<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankTransfer;
use App\Models\LedgerAccount;
use App\Services\Auditor;
use App\Services\Notifier;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reviewing manual bank transfers (PRD 21).
 *
 * Approval is the only place outside a gateway webhook that turns a claim
 * into member money, so it is built the same way: the row is locked, its
 * state is re-read under that lock, and the ledger posting and the status
 * change commit together or not at all. Two reviewers clicking approve at
 * the same moment therefore produce exactly one credit.
 *
 * A transfer can only be approved with a receipt attached - there is no
 * path that credits a wallet against an unverified claim.
 */
class AdminBankTransferController extends Controller
{
    private const DISK = 'local';

    private const PER_PAGE = 20;

    public function __construct(private readonly WalletService $walletService) {}

    /** The review queue: every request, newest first, with running totals. */
    public function index(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'status' => ['sometimes', 'string', 'in:pending,awaiting_review,approved,rejected,cancelled'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])->validate();

        $status = $validated['status'] ?? null;
        $search = trim((string) ($validated['q'] ?? ''));

        $query = BankTransfer::query()->with(['member.user', 'reviewer']);

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            // Escaped so a member typing a literal % cannot widen the match
            // past what this screen is meant to show.
            $needle = '%'.addcslashes($search, '%_\\').'%';

            $query->where(function ($inner) use ($needle) {
                $inner->where('reference', 'like', $needle)
                    ->orWhereHas('member', fn ($member) => $member->where('member_number', 'like', $needle))
                    ->orWhereHas('member.user', fn ($user) => $user->where('name', 'like', $needle));
            });
        }

        $page = $query->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return response()->json([
            'transfers' => $page->getCollection()->map(fn (BankTransfer $transfer) => $this->row($transfer))->values()->all(),
            'summary' => $this->summary(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $transfer = BankTransfer::with(['member.user', 'reviewer', 'transaction'])
            ->findOrFail($id);

        return response()->json([
            'transfer' => array_merge($this->row($transfer), [
                'bank_name' => $transfer->bank_name,
                'account_number' => $transfer->account_number,
                'account_name' => $transfer->account_name,
                'instructions' => $transfer->instructions,
                'payer_account_number' => $transfer->payer_account_number,
                'receipt_name' => $transfer->receipt_original_name,
                'receipt_mime' => $transfer->receipt_mime,
                'receipt_uploaded_at' => optional($transfer->receipt_uploaded_at)->toIso8601String(),
                'review_note' => $transfer->review_note,
                'member' => [
                    'id' => $transfer->member?->id,
                    'member_number' => $transfer->member?->member_number,
                    'name' => $transfer->member?->displayName(),
                    'email' => $transfer->member?->user?->email,
                    'phone' => $transfer->member?->user?->phone,
                ],
                'transaction_reference' => $transfer->transaction?->reference,
            ]),
        ]);
    }

    /**
     * Stream the teller. Private disk, permission-checked route, no public
     * URL - the same treatment KYC documents get.
     */
    public function receipt(int $id): StreamedResponse|JsonResponse
    {
        $transfer = BankTransfer::findOrFail($id);

        if (! $transfer->hasReceipt()) {
            return response()->json(['message' => 'No receipt has been uploaded for this request.'], 404);
        }

        if (! Storage::disk(self::DISK)->exists($transfer->receipt_path)) {
            return response()->json(['message' => 'The receipt file is no longer available.'], 404);
        }

        return Storage::disk(self::DISK)->response(
            $transfer->receipt_path,
            $transfer->receipt_original_name ?: 'receipt',
        );
    }

    /**
     * Approve (credit the wallet) or refuse a transfer.
     */
    public function review(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'decision' => ['required', 'string', 'in:approve,reject'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $decision = $request->input('decision');
        $note = trim((string) ($request->input('note') ?? ''));

        if ($decision === 'reject' && $note === '') {
            throw ValidationException::withMessages([
                'note' => ['Tell the member why this transfer was refused.'],
            ]);
        }

        $transfer = BankTransfer::with('member')->findOrFail($id);

        if ($decision === 'approve' && ! $transfer->hasReceipt()) {
            throw ValidationException::withMessages([
                'decision' => ['A receipt must be attached before this transfer can be credited.'],
            ]);
        }

        $result = DB::transaction(function () use ($decision, $note, $request, $id) {
            $locked = BankTransfer::whereKey($id)->lockForUpdate()->firstOrFail();

            // Re-read under the lock: if another reviewer has already
            // decided, this request must not move money a second time.
            if (! in_array($locked->status, BankTransfer::OPEN_STATUSES, true)) {
                return null;
            }

            if ($decision === 'reject') {
                $locked->forceFill([
                    'status' => BankTransfer::STATUS_REJECTED,
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                    'review_note' => $note,
                ])->save();

                Auditor::record(
                    'bank_transfer.rejected',
                    'payment',
                    'Bank transfer '.$locked->reference.' refused',
                    ['status' => BankTransfer::STATUS_AWAITING_REVIEW],
                    ['status' => BankTransfer::STATUS_REJECTED, 'note' => $note],
                    $locked,
                );

                return $locked;
            }

            $member = $locked->member;

            if ($member === null) {
                // Cannot credit a member who no longer exists. Reported as a
                // conflict rather than as a silent success.
                return null;
            }

            $transaction = $this->walletService->fundWallet(
                $member,
                round((float) $locked->amount, 2),
                $locked->reference,
                [
                    'bank_transfer_reference' => $locked->reference,
                    'reviewed_by' => $request->user()->id,
                ],
                [
                    // The money is already in the cooperative's own account,
                    // so this is cash at bank - not a provider float.
                    'source' => 'manual',
                    'clearing_account' => LedgerAccount::CASH_AT_BANK,
                    'channel' => 'bank_transfer',
                    'description' => 'Wallet funding via direct bank transfer',
                    'memo' => 'Direct bank transfer received',
                ],
            );

            $locked->forceFill([
                'status' => BankTransfer::STATUS_APPROVED,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $note !== '' ? $note : null,
                'transaction_id' => $transaction->id,
            ])->save();

            Auditor::record(
                'bank_transfer.approved',
                'payment',
                sprintf(
                    'Bank transfer %s approved: ₦%s credited to %s',
                    $locked->reference,
                    number_format((float) $locked->amount, 2),
                    $member->member_number
                ),
                ['status' => BankTransfer::STATUS_AWAITING_REVIEW],
                [
                    'status' => BankTransfer::STATUS_APPROVED,
                    'amount' => round((float) $locked->amount, 2),
                    'transaction_reference' => $transaction->reference,
                ],
                $locked,
            );

            return $locked->refresh();
        });

        if ($result === null) {
            return response()->json([
                'message' => 'This request has already been decided.',
                'status' => BankTransfer::whereKey($id)->value('status'),
            ], 409);
        }

        $this->notifyMember($result, $decision, $note);

        return response()->json([
            'message' => $decision === 'approve'
                ? 'Transfer approved and the wallet has been credited.'
                : 'Transfer refused. The member has been told why.',
            'transfer' => $this->row($result),
        ]);
    }

    /* ---------------------------------------------------------------------- */

    private function notifyMember(BankTransfer $transfer, string $decision, string $note): void
    {
        $member = $transfer->member;

        if ($member === null) {
            return;
        }

        $amount = number_format((float) $transfer->amount, 2);

        try {
            if ($decision === 'approve') {
                Notifier::notify(
                    $member,
                    'wallet.credited',
                    'Wallet funded',
                    sprintf('₦%s from your bank transfer (%s) has been credited to your wallet.', $amount, $transfer->reference),
                    'success',
                    '/app/wallet',
                    ['reference' => $transfer->reference]
                );

                return;
            }

            Notifier::notify(
                $member,
                'bank_transfer.rejected',
                'Bank transfer not credited',
                sprintf('Your bank transfer %s of ₦%s was not credited: %s', $transfer->reference, $amount, $note),
                'warning',
                '/app/wallet',
                ['reference' => $transfer->reference]
            );
        } catch (\Throwable $exception) {
            // The decision is already committed; a failed notification must
            // not undo it.
            report($exception);
        }
    }

    /** @return array<string, mixed> */
    private function row(BankTransfer $transfer): array
    {
        return [
            'id' => $transfer->id,
            'reference' => $transfer->reference,
            'amount' => round((float) $transfer->amount, 2),
            'status' => $transfer->status,
            'has_receipt' => $transfer->hasReceipt(),
            'created_at' => optional($transfer->created_at)->toIso8601String(),
            'reviewed_at' => optional($transfer->reviewed_at)->toIso8601String(),
            'reviewed_by' => $transfer->reviewer?->name,
            'member' => [
                'id' => $transfer->member?->id,
                'member_number' => $transfer->member?->member_number,
                'name' => $transfer->member?->displayName(),
            ],
            'transaction_reference' => $transfer->transaction?->reference,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $counts = BankTransfer::query()
            ->selectRaw('status, COUNT(*) as total, COALESCE(SUM(amount), 0) as amount')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $stat = function (string $status) use ($counts): array {
            $row = $counts->get($status);

            return [
                'count' => (int) ($row->total ?? 0),
                'amount' => round((float) ($row->amount ?? 0), 2),
            ];
        };

        $awaiting = $stat(BankTransfer::STATUS_AWAITING_REVIEW);

        return [
            'awaiting_review' => $awaiting,
            'pending' => $stat(BankTransfer::STATUS_PENDING),
            'approved' => $stat(BankTransfer::STATUS_APPROVED),
            'rejected' => $stat(BankTransfer::STATUS_REJECTED),
            'cancelled' => $stat(BankTransfer::STATUS_CANCELLED),
            'open_count' => $awaiting['count'] + $stat(BankTransfer::STATUS_PENDING)['count'],
        ];
    }
}
