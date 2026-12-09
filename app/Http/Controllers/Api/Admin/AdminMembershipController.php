<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\PrincipalMember;
use App\Services\Auditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which members head the Membership listing, and in what order.
 *
 * This is display configuration, so it is guarded by `member.manage` and
 * written to the audit trail like any other membership change - an
 * administrator acting outside their responsibilities is visible afterwards,
 * and the previous order is recorded alongside the new one.
 */
class AdminMembershipController extends Controller
{
    /** The configured hierarchy, as the management screen will show it. */
    public function index(): JsonResponse
    {
        $principals = PrincipalMember::query()
            ->with(['member:id,user_id,member_number', 'member.user:id,name,passport_photo'])
            ->whereHas('member', fn ($query) => $query->where('membership_status', 'active'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PrincipalMember $record) => [
                'id' => $record->member?->user_id,
                'member_id' => $record->member_id,
                'name' => $record->member?->user?->name,
                'member_number' => $record->member?->member_number,
                'has_photo' => ! empty($record->member?->user?->passport_photo),
                'sort_order' => $record->sort_order,
            ])
            ->values();

        return response()->json(['data' => $principals]);
    }

    /**
     * Replace the whole ordered set in one shot.
     *
     * Sending the complete list rather than add/remove/reorder calls means
     * the configuration can never be left half-written: either the screen's
     * exact order lands or nothing changes at all. `sort_order` is simply
     * the position in the array an administrator saved.
     */
    public function update(Request $request): JsonResponse
    {
        // `present` rather than `required`: an empty array is how every
        // principal is cleared, and that has to stay a legal operation.
        $data = $request->validate([
            'member_ids' => ['present', 'array', 'max:30'],
            'member_ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_values(array_map('intval', $data['member_ids']));

        // Only active members may head the listing. Checked here rather
        // than trusted from the client, so a crafted request cannot slide a
        // suspended or deleted member into the section.
        $activeIds = Member::query()
            ->whereIn('id', $ids)
            ->where('membership_status', 'active')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($activeIds) !== count($ids)) {
            return response()->json([
                'message' => 'Every principal must be an active member of the cooperative.',
            ], 422);
        }

        $previous = PrincipalMember::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('member_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        DB::transaction(function () use ($ids) {
            PrincipalMember::query()->delete();

            foreach ($ids as $position => $memberId) {
                PrincipalMember::create([
                    'member_id' => $memberId,
                    'sort_order' => $position,
                ]);
            }
        });

        Auditor::record(
            'membership.principals_updated',
            'member',
            'Principal Members section updated',
            ['member_ids' => $previous],
            ['member_ids' => $ids],
        );

        return response()->json([
            'message' => $ids === [] ? 'Principal Members section cleared.' : 'Principal Members updated.',
            'count' => count($ids),
        ]);
    }
}
