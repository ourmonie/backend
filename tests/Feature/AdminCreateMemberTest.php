<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staff open an account for someone who cannot use the public join form.
 *
 * The rules this pins down: nothing exists without a delivered credential,
 * the credential is the one the hash accepts, the account refuses everything
 * until the member replaces it, and none of it is reachable by someone
 * without `member.manage`.
 */
class AdminCreateMemberTest extends TestCase
{
    use RefreshDatabase;

    private ArrayTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Roles and permissions are rows, not constants, and the chart of
        // accounts a new member is provisioned against is seeded the same way.
        (new SystemSeeder)->run();
        (new RbacSeeder)->run();

        // A member can only be opened if their credential can leave the
        // building, so the switch is on for every test that expects one.
        Setting::where('key', 'mail.enabled')->update(['value' => '1']);
        Setting::where('key', 'mail.host')->update(['value' => 'smtp.example.test']);
        Setting::where('key', 'mail.username')->update(['value' => 'smtp@example.test']);
        Setting::where('key', 'mail.from_address')->update(['value' => 'noreply@africanolympiads.com']);
        Setting::where('key', 'mail.from_name')->update(['value' => 'OurMonie']);

        // Capture what would leave the server instead of sending it.
        $this->transport = new ArrayTransport;
        $mailer = new Mailer('array', $this->app['view'], $this->transport);
        $mailer->alwaysFrom('noreply@africanolympiads.com', 'OurMonie');
        Mail::swap($mailer);
    }

    /* ------------------------------- helpers ------------------------------- */

    private function staffWithRole(string $roleCode): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(Role::where('code', $roleCode)->firstOrFail()->id);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Adebayo Okafor',
            'email' => 'adebayo@gmail.com',
            'phone' => '08031234567',
            'whatsapp' => '08031234567',
            'date_of_birth' => '1990-04-12',
        ], $overrides);
    }

    private function lastEmailBody(): string
    {
        $messages = $this->transport->messages();

        $this->assertNotEmpty($messages, 'No message was recorded on the transport.');

        return (string) $messages->last()->getOriginalMessage()->getHtmlBody();
    }

    private function lastEmailSubject(): string
    {
        return (string) $this->transport->messages()->last()->getOriginalMessage()->getSubject();
    }

    /** A member whose password was chosen for them by staff. */
    private function lockedMember(): User
    {
        $user = User::factory()->create([
            'is_admin' => false,
            'must_change_password' => true,
            'password' => 'Temporary1234',
        ]);

        Member::create([
            'user_id' => $user->id,
            'member_number' => 'OM'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
            'referral_code' => 'TEMP'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'membership_status' => 'active',
            'kyc_status' => 'not_started',
            'member_since' => now(),
        ]);

        return $user;
    }

    /** The plain token a reset link carries, read back out of the message. */
    private function lastResetToken(): string
    {
        preg_match('/token=([A-Za-z0-9]+)/', $this->lastEmailBody(), $matches);

        $this->assertNotEmpty($matches[1] ?? null, 'No reset token in the message.');

        return $matches[1];
    }

    /* --------------------------- creating the member ------------------------ */

    public function test_staff_can_open_a_member_account(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));

        $response = $this->postJson('/api/v1/admin/members', $this->payload())->assertCreated();

        $member = Member::where('member_number', $response->json('member.member_number'))->firstOrFail();

        $this->assertSame('Adebayo Okafor', $member->user->name);
        $this->assertSame('adebayo@gmail.com', $member->user->email);
        $this->assertSame('08031234567', $member->user->phone);
        $this->assertSame('pending', $member->membership_status);
        $this->assertSame('not_started', $member->kyc_status);
        $this->assertNotNull($member->member_since);
        $this->assertTrue($member->user->is_active);

        // No photograph is taken on the member's behalf: they upload their own.
        $this->assertNull($member->user->passport_photo);

        $this->assertDatabaseHas('audit_logs', ['event' => 'member.created']);
    }

    public function test_a_new_member_receives_the_same_accounts_as_a_joining_member(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));

        $response = $this->postJson('/api/v1/admin/members', $this->payload())->assertCreated();
        $member = Member::where('member_number', $response->json('member.member_number'))->firstOrFail();

        $this->assertSame(4, $member->accounts()->count(), 'Wallet, swift save, quest save and time vault.');
        $this->assertNotNull($member->wallet()->first(), 'A wallet record with its own account number.');
        $this->assertNotNull($member->rewardAccount()->first());
        $this->assertSame(0.0, (float) $member->accounts()->sum('balance'));
        $this->assertNotNull($member->referral_code);
    }

    /* --------------------------- the credential itself ---------------------- */

    public function test_the_password_that_leaves_is_the_one_that_opens_the_account(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));
        $this->postJson('/api/v1/admin/members', $this->payload())->assertCreated();

        $user = User::where('email', 'adebayo@gmail.com')->firstOrFail();
        $body = $this->lastEmailBody();

        $this->assertSame(
            'adebayo@gmail.com',
            $this->transport->messages()->last()->getOriginalMessage()->getTo()[0]->getAddress()
        );
        $this->assertStringContainsString('OurMonie', $this->lastEmailSubject());

        // The message carries a plain-text password; prove the hash accepts it.
        preg_match_all('/[A-Za-z0-9]{8,20}/', $body, $matches);
        $delivered = collect($matches[0])
            ->contains(fn (string $candidate) => Hash::check($candidate, $user->password));

        $this->assertTrue($delivered, 'The emailed message does not contain the password that opens the account.');
    }

    public function test_the_generated_password_meets_the_sign_in_rule(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));
        $this->postJson('/api/v1/admin/members', $this->payload())->assertCreated();

        $body = $this->lastEmailBody();
        $user = User::where('email', 'adebayo@gmail.com')->firstOrFail();

        preg_match_all('/[A-Za-z0-9]{8,20}/', $body, $matches);
        $password = collect($matches[0])
            ->first(fn (string $candidate) => Hash::check($candidate, $user->password));

        $this->assertNotNull($password);
        $this->assertGreaterThanOrEqual(8, strlen($password));
        $this->assertMatchesRegularExpression('/[A-Za-z]/', $password);
        $this->assertMatchesRegularExpression('/[0-9]/', $password);
    }

    /* ------------------------- who may do this ------------------------------ */

    public function test_a_member_without_the_permission_cannot_create_one(): void
    {
        Sanctum::actingAs($this->staffWithRole('kyc_officer'));

        $this->postJson('/api/v1/admin/members', $this->payload())->assertStatus(403);
        $this->assertSame(0, User::where('email', 'adebayo@gmail.com')->count());
        $this->assertSame(0, $this->transport->messages()->count());
    }

    public function test_an_ordinary_member_cannot_create_one(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => false]));

        $this->postJson('/api/v1/admin/members', $this->payload())->assertStatus(403);
        $this->assertSame(0, User::where('email', 'adebayo@gmail.com')->count());
    }

    /* ---------------------------- refused inputs ---------------------------- */

    public function test_a_duplicate_email_is_refused(): void
    {
        User::factory()->create(['email' => 'adebayo@gmail.com', 'is_admin' => false]);

        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/members', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        // Only the account that was already there exists, and nothing left.
        $this->assertSame(1, User::where('email', 'adebayo@gmail.com')->count());
        $this->assertSame(0, $this->transport->messages()->count());
    }

    public function test_a_minor_is_refused(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/members', $this->payload(['date_of_birth' => '2015-01-01']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);

        $this->assertSame(0, User::where('email', 'adebayo@gmail.com')->count());
    }

    public function test_an_unaccepted_email_domain_is_refused(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/members', $this->payload(['email' => 'adebayo@proton.me']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(0, User::where('email', 'adebayo@proton.me')->count());
    }

    public function test_nothing_is_created_when_email_is_switched_off(): void
    {
        Setting::where('key', 'mail.enabled')->update(['value' => '0']);
        Sanctum::actingAs($this->staffWithRole('operations'));

        $this->postJson('/api/v1/admin/members', $this->payload())->assertStatus(422);

        $this->assertSame(0, User::where('email', 'adebayo@gmail.com')->count());
        $this->assertSame(0, $this->transport->messages()->count());
    }

    /* --------------------------- the first sign-in -------------------------- */

    public function test_the_new_member_is_locked_to_a_password_change(): void
    {
        Sanctum::actingAs($this->staffWithRole('operations'));
        $response = $this->postJson('/api/v1/admin/members', $this->payload())->assertCreated();

        $member = Member::where('member_number', $response->json('member.member_number'))->firstOrFail();
        $user = $member->user;

        $this->assertTrue($user->must_change_password);
        $this->assertNull($user->password_changed_at);
        $this->assertNull($user->onboarded_at);
    }

    public function test_everything_else_is_refused_until_the_password_changes(): void
    {
        $user = $this->lockedMember();
        Sanctum::actingAs($user);

        // Reading the session is allowed - the client needs it to know why.
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true);

        // Nothing else is, including the photograph they would upload next.
        $this->getJson('/api/v1/auth/passport-photo')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');

        $this->getJson('/api/v1/kyc')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');

        $this->getJson('/api/v1/notifications')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');

        $this->getJson('/api/v1/admin/members')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');
    }

    public function test_changing_the_password_releases_the_account(): void
    {
        $user = $this->lockedMember();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'Temporary1234',
            'password' => 'MyOwnPass123',
            'password_confirmation' => 'MyOwnPass123',
        ])->assertOk();

        $fresh = $user->fresh();

        $this->assertFalse($fresh->must_change_password);
        $this->assertNotNull($fresh->password_changed_at);
        $this->assertTrue(Hash::check('MyOwnPass123', $fresh->password));
        $this->assertFalse(Hash::check('Temporary1234', $fresh->password));

        // The photograph and KYC routes are open again.
        $this->assertNotSame(403, $this->getJson('/api/v1/auth/passport-photo')->getStatusCode());
        $this->getJson('/api/v1/notifications')->assertOk();
    }

    public function test_a_password_reset_through_the_mailbox_also_releases_it(): void
    {
        $user = $this->lockedMember();

        // The member cannot sign in comfortably, so they use the link a
        // reset sends to the same mailbox the temporary password went to.
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = $this->lastResetToken();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ])->assertOk();

        // The reset loaded its own copy of the account, so re-present the
        // freshly written row rather than the one held from before it.
        Sanctum::actingAs($user->fresh());

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertNotSame(403, $this->getJson('/api/v1/kyc')->getStatusCode());
    }
}
