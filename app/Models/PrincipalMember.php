<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's place in the Principal Members section of the directory.
 *
 * Carries nothing but identity of the member and their position in the
 * configured hierarchy - see the migration for why this is not a column on
 * `members`.
 */
class PrincipalMember extends Model
{
    protected $fillable = [
        'member_id', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
