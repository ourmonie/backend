<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's manual bank transfer: they were given a unique reference, paid
 * the cooperative's own bank, and uploaded a teller for review.
 *
 * The row is the authority for that payment until a reviewer decides. Nothing
 * here touches a balance - crediting goes through WalletService under the
 * approved transaction, exactly as a gateway credit does.
 */
class BankTransfer extends Model
{
    /** Reference issued, no receipt uploaded yet. The code stays live. */
    public const STATUS_PENDING = 'pending';

    /** Receipt uploaded, waiting on a reviewer. */
    public const STATUS_AWAITING_REVIEW = 'awaiting_review';

    /** Approved and credited to the member's wallet. */
    public const STATUS_APPROVED = 'approved';

    /** Refused by a reviewer. No money moved. */
    public const STATUS_REJECTED = 'rejected';

    /** Withdrawn by the member before a receipt was uploaded. */
    public const STATUS_CANCELLED = 'cancelled';

    /** Every state a reviewer may still act on. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_AWAITING_REVIEW];

    /** States that permanently end the request. */
    public const CLOSED_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'reference', 'member_id', 'amount', 'status',
        'bank_name', 'account_number', 'account_name', 'instructions',
        'payer_account_number',
        'receipt_path', 'receipt_original_name', 'receipt_mime', 'receipt_uploaded_at',
        'reviewed_by', 'review_note', 'reviewed_at', 'transaction_id',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'receipt_uploaded_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function hasReceipt(): bool
    {
        return $this->receipt_path !== null && $this->receipt_path !== '';
    }

    /** The one code the member quotes. Minted once, never recycled. */
    public static function generateReference(): string
    {
        return 'OMBT'.strtoupper(bin2hex(random_bytes(6)));
    }
}
