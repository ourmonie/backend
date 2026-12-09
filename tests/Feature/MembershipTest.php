<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Member;
use App\Models\PrincipalMember;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Membership listing and the Principal Members configuration.
 *
 * Two things are being protected here: that the listing stays an
 * identification directory rather than a disclosure, and that only the
 * administrators who own membership decisions can decide who heads it.
 */
class MembershipTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Roles and permissions are rows, not constants - the gates under
        // test cannot be satisfied until the catalogue exists.
        (new RbacSeeder)->run();
    }

    /* ------------------------------ helpers ------------------------------- */

    private function makeMember(
        string $status = 'active',
        ?string $since = null,
        ?string $name = null,
        ?string $number = null,
    ): Member {
        $this->sequence++;

        $user = User::factory()->create([
            'name' => $name ?? 'Member '.$this->sequence,
        ]);

        return Member::create([
            'user_id' => $user->id,
            'member_number' => $number ?? 'OM'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'referral_code' => 'REF'.$this->sequence.Str::upper(Str::random(6)),
            'membership_status' => $status,
            'member_since' => $since ?? now()->subDays($this->sequence)->startOfDay(),
        ]);
    }

    private function adminWithRole(string $roleCode): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', $roleCode)->firstOrFail()->id
        );

        return $user;
    }

    private function designate(array $members): void
    {
        foreach ($members as $position => $member) {
            PrincipalMember::create([
                'member_id' => $member->id,
                'sort_order' => $position,
            ]);
        }
    }

    /* ------------------------------ privacy ------------------------------- */

    public function test_the_listing_exposes_only_a_face_a_name_and_a_number(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $response = $this->getJson('/api/v1/members')->assertOk();

        $row = $response->json('data.0');

        // The photograph requirement is expressed as a flag: the face itself
        // is only ever fetched through the dedicated endpoint.
        $this->assertSame(
            ['id', 'name', 'member_number', 'has_photo'],
            array_keys($row),
            'The membership listing must carry nothing beyond a face, a name and a cooperative number.'
        );

        // Belt and braces: no private field may appear anywhere in the body,
        // even nested or under another name.
        $body = $response->getContent() ?: '';

        foreach (['email', 'phone', 'whatsapp', 'bvn', 'nin', 'address', 'balance',
            'wallet', 'transaction', 'kyc', 'occupation', 'employer', 'date_of_birth'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $body);
        }
    }

    public function test_only_active_members_appear_in_the_listing(): void
    {
        $active = $this->makeMember('active', null, 'Active Ada');
        $this->makeMember('pending', null, 'Pending Peter');
        $this->makeMember('suspended', null, 'Suspended Sam');
        $this->makeMember('closed', null, 'Closed Chika');

        Sanctum::actingAs($active->user);

        $names = $this->getJson('/api/v1/members')->assertOk()->json('data.*.name');

        $this->assertSame(['Active Ada'], $names);
    }

    public function test_a_suspended_member_cannot_be_photographed(): void
    {
        $member = $this->makeMember('suspended');

        Sanctum::actingAs($this->makeMember('active')->user);

        $this->getJson('/api/v1/members/'.$member->user_id.'/photo')
            ->assertStatus(404);
    }

    /* ------------------------------ ordering ------------------------------ */

    public function test_the_default_order_is_registration_date_oldest_first(): void
    {
        $newest = $this->makeMember('active', now()->subDays(2)->toDateTimeString(), 'Newer Ned', 'OM000010');
        $oldest = $this->makeMember('active', now()->subDays(90)->toDateTimeString(), 'Older Ola', 'OM000020');
        $middle = $this->makeMember('active', now()->subDays(30)->toDateTimeString(), 'Middle Mo', 'OM000030');

        Sanctum::actingAs($oldest->user);

        $numbers = $this->getJson('/api/v1/members')->assertOk()->json('data.*.member_number');

        // Ordered by when they joined, not by the number the system issued.
        $this->assertSame(['OM000020', 'OM000030', 'OM000010'], $numbers);
    }

    public function test_sort_newest_returns_the_most_recently_registered_first(): void
    {
        $this->makeMember('active', now()->subDays(90)->toDateTimeString(), 'Older Ola', 'OM000020');
        $newest = $this->makeMember('active', now()->subDays(2)->toDateTimeString(), 'Newer Ned', 'OM000010');

        Sanctum::actingAs($newest->user);

        $numbers = $this->getJson('/api/v1/members?sort=newest')
            ->assertOk()
            ->json('data.*.member_number');

        $this->assertSame(['OM000010', 'OM000020'], $numbers);
    }

    public function test_an_unknown_sort_value_is_rejected(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/members?sort=random')->assertStatus(422);
    }

    /* -------------------------------- search ------------------------------ */

    public function test_search_matches_a_full_name(): void
    {
        $member = $this->makeMember('active', null, 'Abisola Adeyemi');
        $this->makeMember('active', null, 'Other Person');

        Sanctum::actingAs($member->user);

        $names = $this->getJson('/api/v1/members?search=Abisola')
            ->assertOk()
            ->json('data.*.name');

        $this->assertSame(['Abisola Adeyemi'], $names);
    }

    public function test_search_matches_a_member_number(): void
    {
        $member = $this->makeMember('active', null, 'Ada', 'OM777777');
        $this->makeMember('active', null, 'Ben', 'OM888888');

        Sanctum::actingAs($member->user);

        $numbers = $this->getJson('/api/v1/members?search=777777')
            ->assertOk()
            ->json('data.*.member_number');

        $this->assertSame(['OM777777'], $numbers);
    }

    public function test_a_search_with_no_match_returns_an_empty_page_not_an_error(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $response = $this->getJson('/api/v1/members?search=nobody-here')
            ->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertSame(0, $response->json('total'));
    }

    /* ---------------------------- principals ------------------------------ */

    public function test_principal_members_head_the_listing_and_the_rest_follow(): void
    {
        $principal = $this->makeMember('active', now()->subDays(5)->toDateTimeString(), 'Chairman Chi', 'OM000099');
        $ordinary = $this->makeMember('active', now()->subDays(60)->toDateTimeString(), 'Founder Femi', 'OM000001');

        $this->designate([$principal]);

        Sanctum::actingAs($ordinary->user);

        // The carousel already shows the principal, so the list beneath
        // carries everyone else - and the older ordinary member still heads
        // it, because registration date is what decides that order.
        $numbers = $this->getJson('/api/v1/members')->assertOk()->json('data.*.member_number');

        $this->assertSame(['OM000001'], $numbers);
    }

    public function test_a_search_still_finds_a_principal(): void
    {
        $principal = $this->makeMember('active', null, 'Chairman Chi', 'OM000099');
        $ordinary = $this->makeMember('active', null, 'Member Mo', 'OM000001');

        $this->designate([$principal]);

        Sanctum::actingAs($ordinary->user);

        $names = $this->getJson('/api/v1/members?search=Chairman')
            ->assertOk()
            ->json('data.*.name');

        $this->assertSame(['Chairman Chi'], $names);
    }

    public function test_principals_are_returned_in_the_configured_hierarchy(): void
    {
        $chairman = $this->makeMember('active', null, 'Chairman Chi');
        $secretary = $this->makeMember('active', null, 'Secretary Sa');
        $treasurer = $this->makeMember('active', null, 'Treasurer Tr');

        // Deliberately not alphabetical and not registration order.
        $this->designate([$treasurer, $chairman, $secretary]);

        Sanctum::actingAs($chairman->user);

        $names = $this->getJson('/api/v1/members/principals')
            ->assertOk()
            ->json('data.*.name');

        $this->assertSame(['Treasurer Tr', 'Chairman Chi', 'Secretary Sa'], $names);
    }

    public function test_a_suspended_principal_stops_heading_the_listing(): void
    {
        $principal = $this->makeMember('active', null, 'Chairman Chi');
        $viewer = $this->makeMember('active', null, 'Member Mo');

        $this->designate([$principal]);

        $principal->update(['membership_status' => 'suspended']);

        Sanctum::actingAs($viewer->user);

        $this->getJson('/api/v1/members/principals')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_the_principal_section_is_empty_until_one_is_designated(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/members/principals')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    /* -------------------------- pagination -------------------------------- */

    public function test_the_listing_is_paginated_rather_than_loading_every_member(): void
    {
        $viewer = $this->makeMember();

        for ($i = 0; $i < 12; $i++) {
            $this->makeMember('active', now()->subDays(100 + $i)->toDateTimeString());
        }

        Sanctum::actingAs($viewer->user);

        // The viewer is an active member too, so they are part of the
        // membership they are looking at: one viewer plus twelve.
        $first = $this->getJson('/api/v1/members?per_page=10')->assertOk();

        $this->assertCount(10, $first->json('data'));
        $this->assertSame(13, $first->json('total'));
        $this->assertNotNull($first->json('next_page_url'));

        $second = $this->getJson('/api/v1/members?per_page=10&page=2')->assertOk();

        $this->assertCount(3, $second->json('data'));
        $this->assertNull($second->json('next_page_url'));
    }

    public function test_per_page_cannot_be_raised_to_dump_the_table(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/members?per_page=5000')->assertStatus(422);
    }

    public function test_a_small_page_size_is_accepted(): void
    {
        $member = $this->makeMember();
        $this->makeMember('active', now()->subDays(40)->toDateTimeString());

        Sanctum::actingAs($member->user);

        // The guard is on the ceiling, not the floor: a caller asking for a
        // short page is doing nothing wrong.
        $response = $this->getJson('/api/v1/members?per_page=5')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(2, $response->json('total'));
        $this->assertNull($response->json('next_page_url'));
    }

    /* ------------------------- principal management ----------------------- */

    public function test_designating_principals_requires_a_session(): void
    {
        $member = $this->makeMember();

        $this->putJson('/api/v1/admin/membership/principals', ['member_ids' => [$member->id]])
            ->assertStatus(401);
    }

    public function test_a_regular_member_cannot_reach_the_administration(): void
    {
        $member = $this->makeMember();

        Sanctum::actingAs($member->user);

        $this->putJson('/api/v1/admin/membership/principals', ['member_ids' => [$member->id]])
            ->assertStatus(403);

        $this->getJson('/api/v1/admin/membership/principals')->assertStatus(403);
    }

    public function test_an_administrator_without_member_manage_is_refused(): void
    {
        // The Auditor reads everything financial but manages nothing.
        $auditor = $this->adminWithRole('auditor');
        $member = $this->makeMember();

        Sanctum::actingAs($auditor);

        $this->putJson('/api/v1/admin/membership/principals', ['member_ids' => [$member->id]])
            ->assertStatus(403)
            ->assertJsonPath('required', ['member.manage']);
    }

    public function test_an_administrator_with_member_manage_can_set_the_order(): void
    {
        $operator = $this->adminWithRole('operations');
        $first = $this->makeMember('active', null, 'First');
        $second = $this->makeMember('active', null, 'Second');

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$second->id, $first->id],
        ])->assertOk();

        $this->getJson('/api/v1/admin/membership/principals')
            ->assertOk()
            ->assertJsonPath('data.0.member_id', $second->id)
            ->assertJsonPath('data.1.member_id', $first->id);
    }

    public function test_a_member_who_is_not_active_cannot_be_made_a_principal(): void
    {
        $operator = $this->adminWithRole('operations');
        $suspended = $this->makeMember('suspended');

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$suspended->id],
        ])->assertStatus(422);

        $this->assertSame(0, PrincipalMember::count());
    }

    public function test_an_unknown_member_cannot_be_made_a_principal(): void
    {
        $operator = $this->adminWithRole('operations');

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', ['member_ids' => [999999]])
            ->assertStatus(422);
    }

    public function test_saving_the_same_member_twice_is_refused(): void
    {
        $operator = $this->adminWithRole('operations');
        $member = $this->makeMember();

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$member->id, $member->id],
        ])->assertStatus(422);
    }

    public function test_an_empty_list_clears_the_section(): void
    {
        $operator = $this->adminWithRole('operations');
        $member = $this->makeMember();
        $this->designate([$member]);

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', ['member_ids' => []])
            ->assertOk();

        $this->assertSame(0, PrincipalMember::count());
    }

    public function test_a_failed_save_leaves_the_previous_order_untouched(): void
    {
        $operator = $this->adminWithRole('operations');
        $good = $this->makeMember();
        $suspended = $this->makeMember('suspended');
        $this->designate([$good]);

        Sanctum::actingAs($operator);

        // The whole set is rejected: a half-applied order would leave the
        // directory showing a configuration nobody chose.
        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$suspended->id],
        ])->assertStatus(422);

        $this->assertSame([$good->id], PrincipalMember::query()->pluck('member_id')->all());
    }

    public function test_replacing_the_order_rewrites_it_wholesale(): void
    {
        $operator = $this->adminWithRole('operations');
        $kept = $this->makeMember();
        $added = $this->makeMember();
        $this->designate([$kept]);

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$added->id],
        ])->assertOk();

        $this->assertSame([$added->id], PrincipalMember::query()->pluck('member_id')->all());
    }

    public function test_changing_the_principals_writes_an_audit_entry(): void
    {
        $operator = $this->adminWithRole('operations');
        $member = $this->makeMember();

        Sanctum::actingAs($operator);

        $this->putJson('/api/v1/admin/membership/principals', [
            'member_ids' => [$member->id],
        ])->assertOk();

        $log = AuditLog::where('event', 'membership.principals_updated')->first();

        $this->assertNotNull($log, 'A change to who the cooperative presents must be auditable.');
        $this->assertSame('member', $log->group);
        $this->assertSame($operator->id, $log->user_id);
        $this->assertSame([$member->id], $log->new_values['member_ids']);
        $this->assertSame([], $log->old_values['member_ids']);
    }
}
