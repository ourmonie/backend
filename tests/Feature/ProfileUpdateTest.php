<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The profile edit accepts every identity field the account stores.
 */
class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_name_phone_whatsapp_and_date_of_birth_can_be_updated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->putJson('/api/v1/auth/profile', [
            'name' => 'Adebayo Okafor',
            'phone' => '08031234567',
            'whatsapp' => '08031234567',
            'date_of_birth' => '1990-04-12',
        ])->assertOk();

        $this->assertSame('Adebayo Okafor', $response->json('user.name'));
        $this->assertSame('08031234567', $response->json('user.phone'));
        $this->assertSame('08031234567', $response->json('user.whatsapp'));
        $this->assertSame('1990-04-12', $response->json('user.date_of_birth'));
    }

    public function test_a_bad_phone_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/auth/profile', ['phone' => 'not-a-phone'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_a_bad_whatsapp_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/auth/profile', ['whatsapp' => '123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp']);
    }

    public function test_a_future_date_of_birth_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/auth/profile', ['date_of_birth' => '2099-01-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_a_minor_date_of_birth_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/auth/profile', ['date_of_birth' => '2015-01-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);
    }
}
