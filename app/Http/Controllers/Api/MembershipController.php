<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\PrincipalMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The cooperative's own membership listing.
 *
 * A member should be able to see who else they are sharing the cooperative
 * with - a name, a number and a face, which is the digital equivalent of
 * knowing the people in the room with you.
 *
 * Deliberately thin: no balances, no contact details, no identity numbers
 * and no KYC state. Only members whose membership is active appear, and the
 * only photograph exposed is the one they were already required to upload.
 */
class MembershipController extends Controller
{
    /**
     * The membership listing: searchable, sortable by registration date and
     * paginated.
     *
     * Ordering is the member's actual registration timestamp rather than
     * their member number. Numbers are issued by the system and can be
     * re-issued; the date is when the member genuinely joined, which is what
     * "the oldest members first" has to mean.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:60'],
            'sort' => ['nullable', 'string', 'in:oldest,newest'],
            // The ceiling is what stops a caller from pulling the entire
            // membership into one response; the floor only exists to keep
            // page sizes sane, so any small page is allowed.
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $search = trim((string) ($data['search'] ?? ''));
        $direction = ($data['sort'] ?? 'oldest') === 'newest' ? 'desc' : 'asc';

        $members = Member::query()
            ->where('membership_status', 'active')
            ->with(['user:id,name,passport_photo'])
            // The Principal Members section already heads the listing, so
            // without a search term this carries everyone else. A search is
            // a different question: a member typing a name wants that person
            // found whoever they are, so a term searches the whole active
            // membership rather than silently skipping the principals.
            ->when($search === '', fn ($query) => $query->doesntHave('principalRecord'))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';

                $query->where(function ($q) use ($like) {
                    $q->where('member_number', 'like', $like)
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like));
                });
            })
            // The id tiebreak keeps pagination stable: two members who
            // registered in the same second must not swap places between
            // page 1 and page 2, or a member is silently shown twice.
            ->orderBy('member_since', $direction)
            ->orderBy('id', $direction)
            ->paginate((int) ($data['per_page'] ?? 15))
            ->through(fn (Member $member) => $this->present($member));

        return response()->json($members);
    }

    /**
     * The Principal Members, in the hierarchy an administrator configured.
     *
     * Members who are no longer active are dropped here rather than needing
     * their designation cleared by hand: a suspended member must not keep
     * heading the directory.
     */
    public function principals(): JsonResponse
    {
        $members = PrincipalMember::query()
            ->with(['member:id,user_id,member_number', 'member.user:id,name,passport_photo'])
            ->whereHas('member', fn ($query) => $query->where('membership_status', 'active'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PrincipalMember $record) => $this->present($record->member))
            ->values();

        return response()->json(['data' => $members]);
    }

    /** Another member's face, streamed from the private disk - never a /storage URL. */
    public function photo(int $userId): JsonResponse|StreamedResponse
    {
        $path = Member::query()
            ->where('membership_status', 'active')
            ->where('user_id', $userId)
            ->with('user:id,passport_photo')
            ->first()
            ?->user?->passport_photo;

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'No photograph on file.'], 404);
        }

        return Storage::disk('local')->response($path, 'member-'.basename($path));
    }

    /**
     * The whole of what the membership listing is allowed to say about a
     * member: a face, a name and a cooperative number.
     *
     * This is deliberately the single place the shape is decided. A balance,
     * a phone number or a KYC state added here would turn an identification
     * listing into a disclosure, and `id` is the user id only because the
     * photograph endpoint is keyed on it - it carries no member information
     * of its own.
     */
    private function present(Member $member): array
    {
        return [
            'id' => $member->user_id,
            'name' => $member->user?->name,
            'member_number' => $member->member_number,
            'has_photo' => ! empty($member->user?->passport_photo),
        ];
    }
}
