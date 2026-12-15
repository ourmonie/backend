<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;

/**
 * One row per provider event we have ever been sent. The unique `event_id`
 * is the idempotency key: Paystack retries every few minutes for 72 hours,
 * Flutterwave re-sends on a slow 200, and a member may sit on a pending
 * screen refreshing. None of them can move money twice, because the second
 * claim on the same event_id loses.
 */
class PaymentEvent extends Model
{
    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DUPLICATE = 'duplicate';

    protected $fillable = [
        'event_id', 'event_type', 'provider', 'reference', 'status',
        'payload', 'error', 'transaction_id', 'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * Claim an event so only one worker ever processes it.
     * Returns null when another request already holds this event_id.
     */
    public static function claim(string $eventId, string $eventType, string $provider, ?string $reference = null): ?self
    {
        try {
            return static::create([
                'event_id' => $eventId,
                'event_type' => $eventType,
                'provider' => $provider,
                'reference' => $reference,
                'status' => self::STATUS_RECEIVED,
            ]);
        } catch (QueryException $exception) {
            // Unique constraint - someone else is on it, or already was.
            if (self::isDuplicateKey($exception)) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * The same "already exists" failure, named differently by every driver.
     *
     * Only the drivers' own unique-violation signals count: SQLite reuses
     * error 19 for every constraint, so a foreign-key or NOT NULL failure
     * must still surface instead of being mistaken for a replay.
     */
    private static function isDuplicateKey(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return (int) ($exception->errorInfo[1] ?? 0) === 1062            // MySQL / MariaDB
            || ($exception->errorInfo[0] ?? '') === '23505'              // PostgreSQL
            || str_contains($message, 'unique constraint failed')        // SQLite
            || str_contains($message, 'duplicate entry');                // MySQL wording
    }
}
