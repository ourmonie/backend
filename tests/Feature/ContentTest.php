<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The content manager: page copy and artwork for the sign-in, registration,
 * dashboard and public screens.
 *
 * Three properties are being protected. That the public endpoint serves the
 * catalogue and nothing else - no credential ever rides along with it. That
 * the editor can only write keys the catalogue declares, so a crafted
 * payload cannot repoint an unrelated setting. And that artwork is stored on
 * the private disk behind an endpoint that refuses to leave its directory,
 * rather than dropped into a public /storage folder.
 */
class ContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Roles and permissions are rows, not constants - the gates under
        // test cannot be satisfied until the catalogue exists.
        (new RbacSeeder)->run();
    }

    /* ------------------------------ helpers ------------------------------- */

    private function staffWithRole(string $roleCode): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $user->roles()->attach(
            Role::where('code', $roleCode)->firstOrFail()->id
        );

        return $user;
    }

    private function setContent(string $shortKey, mixed $value): void
    {
        Setting::updateOrCreate(
            ['key' => 'content.'.$shortKey],
            ['group' => 'content', 'value' => is_array($value) ? json_encode($value) : (string) $value]
        );
    }

    /* --------------------------- Public reading --------------------------- */

    public function test_public_content_serves_the_whole_catalogue(): void
    {
        $response = $this->getJson('/api/v1/content')->assertOk();

        $payload = $response->json();

        $this->assertArrayHasKey('content', $payload);
        $this->assertArrayHasKey('images', $payload);
        $this->assertArrayHasKey('seo', $payload);
        $this->assertArrayHasKey('maintenance', $payload);

        // Every seeded field reaches the client, so the front door renders
        // from data rather than from the copy baked into the bundle.
        foreach ([
            'site_title', 'meta_description',
            'auth_headline', 'auth_support', 'auth_points', 'auth_copyright',
            'login_title', 'login_join_label', 'login_footer', 'login_notice',
            'register_title', 'register_signin_label', 'register_intro',
            'register_footer', 'register_cta', 'register_continue_cta',
            'greeting_morning', 'greeting_afternoon', 'greeting_evening',
            'dashboard_welcome', 'promo_title', 'promo_body', 'promo_cta', 'promo_href',
            'sidebar_tagline', 'sidebar_subtitle', 'install_label',
            'notfound_title', 'notfound_body', 'notfound_action',
        ] as $key) {
            $this->assertArrayHasKey($key, $payload['content'], "Missing content key: $key");
            $this->assertNotEmpty($payload['content'][$key], "Empty content key: $key");
        }

        $this->assertSame('OurMonie · Save, Grow, Together', $payload['content']['site_title']);
        $this->assertSame(
            ['Earn a share of the cooperative', 'Save together, grow together', 'See every naira, any time'],
            $payload['content']['auth_points']
        );
        $this->assertSame('OurMonie · Save, Grow, Together', $payload['seo']['title']);
        $this->assertSame('#1f66f0', $payload['theme_color']);
        $this->assertSame('OurMonie', $payload['app_name']);
    }

    public function test_public_content_never_serves_a_private_setting(): void
    {
        // Gateway credentials sit in the same table. They are marked private
        // and must have no path into a response any visitor can fetch.
        Setting::updateOrCreate(
            ['key' => 'paystack.live_secret_key'],
            ['group' => 'paystack', 'value' => 'sk_live_should_never_leak', 'is_public' => false]
        );

        $body = $this->getJson('/api/v1/content')->assertOk()->getContent();

        $this->assertStringNotContainsString('sk_live_should_never_leak', $body);
        $this->assertStringNotContainsString('paystack', $body);
        $this->assertStringNotContainsString('_secret_key', $body);
        $this->assertStringNotContainsString('dojah', $body);
    }

    public function test_public_content_serves_artwork_as_relative_api_urls(): void
    {
        Storage::fake('local');
        $this->setContent(
            'brand_logo',
            UploadedFile::fake()->image('logo.png', 32, 32)->storeAs('content', 'brand_logo-url.png', 'local')
        );

        $payload = $this->getJson('/api/v1/content')->assertOk()->json();

        // Relative, so the React client resolves its own API origin rather
        // than inheriting whatever host generated the link.
        $this->assertSame('/api/v1/content/image/brand_logo', $payload['images']['brand_logo']);
        $this->assertNull($payload['images']['brand_favicon']);
        $this->assertNull($payload['images']['og_image']);

        $this->assertStringNotContainsString('http://localhost', json_encode($payload));
    }

    public function test_artwork_with_nothing_uploaded_reports_no_image(): void
    {
        $payload = $this->getJson('/api/v1/content')->assertOk()->json();

        foreach (['brand_logo', 'brand_favicon', 'auth_image', 'promo_image', 'og_image'] as $key) {
            $this->assertArrayHasKey($key, $payload['images']);
            $this->assertNull($payload['images'][$key], "$key should have no image yet");
        }
    }

    public function test_artwork_is_streamed_without_a_session(): void
    {
        Storage::fake('local');

        $path = UploadedFile::fake()->image('logo.png', 64, 64)
            ->storeAs('content', 'brand_logo-test.png', 'local');
        $this->setContent('brand_logo', $path);

        // The favicon is requested before any session exists, and the logo
        // appears on the sign-in screen itself - so this must be open.
        $response = $this->get('/api/v1/content/image/brand_logo');

        $response->assertOk();
        $this->assertStringContainsString('image/png', (string) $response->headers->get('content-type'));
        // Streamed, so the body has to be pulled rather than read in place.
        $this->assertNotEmpty($response->streamedContent());
    }

    public function test_artwork_for_an_unknown_key_is_not_found(): void
    {
        $this->get('/api/v1/content/image/not_a_real_key')->assertNotFound();
    }

    public function test_artwork_that_has_never_been_uploaded_is_not_found(): void
    {
        $this->get('/api/v1/content/image/brand_logo')->assertNotFound();
    }

    /**
     * The stored value is a path the dashboard wrote. If anything ever
     * pointed it outside the artwork directory, the stream must refuse
     * rather than hand over the file.
     */
    public function test_artwork_outside_the_content_directory_is_not_served(): void
    {
        $this->setContent('brand_logo', '.env');
        $this->get('/api/v1/content/image/brand_logo')->assertNotFound();

        $this->setContent('brand_logo', '../.env');
        $this->get('/api/v1/content/image/brand_logo')->assertNotFound();

        $this->setContent('brand_logo', 'storage/oauth-private.key');
        $this->get('/api/v1/content/image/brand_logo')->assertNotFound();
    }

    /* ---------------------------- Editor reading -------------------------- */

    public function test_reading_the_editor_requires_the_settings_permission(): void
    {
        $this->getJson('/api/v1/admin/content')->assertUnauthorized();

        Sanctum::actingAs($this->staffWithRole('operations'));
        $this->getJson('/api/v1/admin/content')->assertForbidden();

        Sanctum::actingAs($this->staffWithRole('auditor'));
        $this->getJson('/api/v1/admin/content')->assertOk();
    }

    public function test_editor_returns_sections_with_their_fields(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $payload = $this->getJson('/api/v1/admin/content')->assertOk()->json();

        $sections = array_column($payload['sections'], 'key');
        $this->assertSame(['brand', 'seo', 'auth', 'login', 'register', 'dashboard', 'public'], $sections);

        $brand = $payload['sections'][0];
        $this->assertSame('Brand & images', $brand['label']);
        $this->assertCount(5, $brand['fields']);

        $logo = $brand['fields'][0];
        $this->assertSame('brand_logo', $logo['key']);
        $this->assertSame('image', $logo['kind']);
        $this->assertSame('Application logo', $logo['label']);
        $this->assertNull($logo['image']); // nothing uploaded yet

        // Copy fields arrive with the saved value, artwork with its URL.
        $seo = $payload['sections'][1];
        $this->assertSame('OurMonie · Save, Grow, Together', $seo['fields'][0]['value']);

        $this->assertSame('list', $payload['sections'][2]['fields'][2]['kind']);
        $this->assertCount(3, $payload['sections'][2]['fields'][2]['value']);
    }

    /* ---------------------------- Editor writing -------------------------- */

    public function test_editing_requires_the_write_permission(): void
    {
        Sanctum::actingAs($this->staffWithRole('auditor')); // settings.view only
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'site_title', 'value' => 'Hijacked']],
        ])->assertForbidden();

        $this->assertSame(
            'OurMonie · Save, Grow, Together',
            Setting::getValue('content.site_title')
        );

        Sanctum::actingAs($this->staffWithRole('operations')); // neither
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'site_title', 'value' => 'Hijacked']],
        ])->assertForbidden();
    }

    public function test_editing_is_visible_on_the_public_endpoint(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [
            'items' => [
                ['key' => 'site_title', 'value' => 'Unity Cooperative · Save Together'],
                ['key' => 'auth_headline', 'value' => 'One wallet. Every member.'],
                ['key' => 'auth_points', 'value' => ['First point', 'Second point']],
                ['key' => 'promo_href', 'value' => '/app/wallet'],
            ],
        ])->assertOk()->assertJsonPath('updated', ['site_title', 'auth_headline', 'auth_points', 'promo_href']);

        $payload = $this->getJson('/api/v1/content')->assertOk()->json();

        $this->assertSame('Unity Cooperative · Save Together', $payload['content']['site_title']);
        $this->assertSame('Unity Cooperative · Save Together', $payload['seo']['title']);
        $this->assertSame('One wallet. Every member.', $payload['content']['auth_headline']);
        $this->assertSame(['First point', 'Second point'], $payload['content']['auth_points']);
        $this->assertSame('/app/wallet', $payload['content']['promo_href']);
    }

    public function test_editing_rejects_a_key_the_editor_does_not_own(): void
    {
        Setting::updateOrCreate(
            ['key' => 'paystack.live_secret_key'],
            ['group' => 'paystack', 'value' => 'sk_live_untouched', 'is_public' => false]
        );

        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [
            'items' => [
                ['key' => 'paystack.live_secret_key', 'value' => 'sk_live_stolen'],
                ['key' => 'general.app_name', 'value' => 'Not OurMonie'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.key', 'items.1.key']);

        // A poisoned payload writes nothing at all - not even the valid
        // half of the batch.
        $this->assertSame('sk_live_untouched', Setting::getValue('paystack.live_secret_key'));
        $this->assertSame('OurMonie', Setting::getValue('general.app_name'));
    }

    public function test_editing_rejects_an_artwork_field(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'brand_logo', 'value' => 'content/sneaky.png']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.key']);

        $this->assertSame('', Setting::getValue('content.brand_logo'));
    }

    public function test_editing_validates_each_kind_of_field(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        // A list cannot be replaced with prose.
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'auth_points', 'value' => 'not a list']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.value']);

        // Nor grow past the eight entries the panel can display.
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'auth_points', 'value' => array_fill(0, 9, 'entry')]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.value']);

        // A headline is a headline, not a wall of text.
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'site_title', 'value' => str_repeat('x', 301)]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.value']);

        $this->assertSame('OurMonie · Save, Grow, Together', Setting::getValue('content.site_title'));
    }

    public function test_editing_a_field_that_has_not_changed_saves_nothing(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'site_title', 'value' => 'OurMonie · Save, Grow, Together']],
        ])->assertOk()->assertJsonPath('message', 'Nothing to save.')
            ->assertJsonPath('updated', []);

        $this->assertSame(0, AuditLog::where('event', 'content.updated')->count());
    }

    public function test_editing_records_an_audit_entry(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [
            'items' => [
                ['key' => 'site_title', 'value' => 'Renamed Cooperative'],
                ['key' => 'promo_cta', 'value' => 'Start now'],
            ],
        ])->assertOk();

        $log = AuditLog::where('event', 'content.updated')->first();
        $this->assertNotNull($log);
        $this->assertSame('settings', $log->group);
        $this->assertStringContainsString('site_title', $log->description);
        $this->assertStringContainsString('promo_cta', $log->description);
        $this->assertSame('OurMonie · Save, Grow, Together', $log->old_values['site_title']);
        $this->assertSame('Renamed Cooperative', $log->new_values['site_title']);
        $this->assertSame('Start saving', $log->old_values['promo_cta']);
        $this->assertSame('Start now', $log->new_values['promo_cta']);
    }

    public function test_editing_requires_an_items_list(): void
    {
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->putJson('/api/v1/admin/content', [])->assertUnprocessable();
        $this->putJson('/api/v1/admin/content', ['items' => []])->assertUnprocessable();
    }

    /* ------------------------------- Artwork ------------------------------ */

    public function test_uploading_artwork_makes_it_public(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $response = $this->postJson('/api/v1/admin/content/image', [
            'key' => 'brand_logo',
            'file' => UploadedFile::fake()->image('logo.png', 128, 128),
        ])->assertOk()->assertJsonPath('key', 'brand_logo')
            ->assertJsonPath('image', '/api/v1/content/image/brand_logo');

        $stored = Setting::getValue('content.brand_logo');
        $this->assertStringStartsWith('content/brand_logo-', $stored);
        Storage::disk('local')->assertExists($stored);

        // The public endpoint now serves the bytes, with no session.
        $streamed = $this->get('/api/v1/content/image/brand_logo');
        $streamed->assertOk();
        $this->assertStringContainsString('image/png', (string) $streamed->headers->get('content-type'));

        // And the public catalogue points at it.
        $payload = $this->getJson('/api/v1/content')->assertOk()->json();
        $this->assertSame('/api/v1/content/image/brand_logo', $payload['images']['brand_logo']);

        $this->assertSame($response->json('image'), $payload['images']['brand_logo']);
    }

    public function test_uploading_rejects_a_file_that_is_not_an_image(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->postJson('/api/v1/admin/content/image', [
            'key' => 'brand_logo',
            'file' => UploadedFile::fake()->create('payload.php', 20, 'application/x-php'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $this->assertSame('', Setting::getValue('content.brand_logo'));
    }

    public function test_uploading_rejects_a_field_that_does_not_take_artwork(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $this->postJson('/api/v1/admin/content/image', [
            'key' => 'site_title',
            'file' => UploadedFile::fake()->image('logo.png', 32, 32),
        ])->assertUnprocessable()->assertJsonValidationErrors(['key']);

        $this->assertSame('OurMonie · Save, Grow, Together', Setting::getValue('content.site_title'));
    }

    public function test_replacing_artwork_removes_the_previous_file(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $first = UploadedFile::fake()->image('one.png', 32, 32)
            ->storeAs('content', 'brand_logo-first.png', 'local');
        $this->setContent('brand_logo', $first);
        Storage::disk('local')->assertExists($first);

        $this->postJson('/api/v1/admin/content/image', [
            'key' => 'brand_logo',
            'file' => UploadedFile::fake()->image('two.png', 32, 32),
        ])->assertOk();

        // The private disk must not accumulate every logo ever uploaded.
        Storage::disk('local')->assertMissing($first);
        $this->assertNotSame($first, Setting::getValue('content.brand_logo'));
        Storage::disk('local')->assertExists(Setting::getValue('content.brand_logo'));
    }

    public function test_removing_artwork_returns_the_field_to_no_image(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $path = UploadedFile::fake()->image('logo.png', 32, 32)
            ->storeAs('content', 'brand_favicon-test.png', 'local');
        $this->setContent('brand_favicon', $path);

        $this->deleteJson('/api/v1/admin/content/image/brand_favicon')
            ->assertOk()->assertJsonPath('key', 'brand_favicon');

        $this->assertSame('', Setting::getValue('content.brand_favicon'));
        Storage::disk('local')->assertMissing($path);
        $this->get('/api/v1/content/image/brand_favicon')->assertNotFound();

        $payload = $this->getJson('/api/v1/content')->assertOk()->json();
        $this->assertNull($payload['images']['brand_favicon']);

        // Removing what is not there is a 404, not a silent success.
        $this->deleteJson('/api/v1/admin/content/image/brand_favicon')->assertNotFound();
    }

    public function test_artwork_writes_require_the_write_permission(): void
    {
        Storage::fake('local');

        Sanctum::actingAs($this->staffWithRole('auditor')); // settings.view only
        $this->postJson('/api/v1/admin/content/image', [
            'key' => 'brand_logo',
            'file' => UploadedFile::fake()->image('logo.png', 32, 32),
        ])->assertForbidden();

        $path = UploadedFile::fake()->image('logo.png', 32, 32)
            ->storeAs('content', 'brand_logo-kept.png', 'local');
        $this->setContent('brand_logo', $path);

        $this->deleteJson('/api/v1/admin/content/image/brand_logo')->assertForbidden();
        $this->assertSame($path, Setting::getValue('content.brand_logo'));
    }

    public function test_artwork_changes_are_audited(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->staffWithRole('coop_admin'));

        $path = UploadedFile::fake()->image('logo.png', 32, 32)
            ->storeAs('content', 'brand_logo-audited.png', 'local');
        $this->setContent('brand_logo', $path);

        $this->deleteJson('/api/v1/admin/content/image/brand_logo')->assertOk();

        $log = AuditLog::where('event', 'content.image_removed')->first();
        $this->assertNotNull($log);
        $this->assertSame('settings', $log->group);
        $this->assertSame($path, $log->old_values['path']);
    }

    /* ------------------------------ Integrity ----------------------------- */

    public function test_saving_content_leaves_every_other_setting_alone(): void
    {
        $before = Setting::where('group', '!=', 'content')
            ->pluck('value', 'key')
            ->all();

        Sanctum::actingAs($this->staffWithRole('coop_admin'));
        $this->putJson('/api/v1/admin/content', [
            'items' => [['key' => 'install_label', 'value' => 'Get the app']],
        ])->assertOk();

        $after = Setting::where('group', '!=', 'content')
            ->pluck('value', 'key')
            ->all();

        $this->assertSame($before, $after);
        $this->assertSame('Get the app', Setting::getValue('content.install_label'));
    }

    public function test_the_editor_never_echoes_a_private_value_back(): void
    {
        Setting::updateOrCreate(
            ['key' => 'paystack.live_secret_key'],
            ['group' => 'paystack', 'value' => 'sk_live_must_not_return', 'is_public' => false]
        );

        Sanctum::actingAs($this->staffWithRole('coop_admin'));
        $body = $this->getJson('/api/v1/admin/content')->assertOk()->getContent();

        $this->assertStringNotContainsString('sk_live_must_not_return', $body);
        $this->assertStringNotContainsString('live_secret_key', $body);
    }
}
