<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTokenLifetimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_lifetime_expires_after_720_hours(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['token_created_at' => now()->subHours(720)]);

        $this->withToken($user->api_token)->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');
    }

    public function test_custom_lifetime_applies_only_to_the_selected_user(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['token_created_at' => now()->subHours(800)]);
        $user->forceFill(['token_ttl_hours' => 1440])->save();
        $otherUser = User::factory()->create(['token_created_at' => now()->subHours(800)]);

        $this->withToken($user->api_token)->getJson('/api/wishlist')->assertOk();
        $this->withToken($otherUser->api_token)->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');

        $user->update(['token_created_at' => now()->subHours(1440)]);
        $this->withToken($user->api_token)->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');
    }

    public function test_invalid_lifetime_and_future_issue_time_are_rejected(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $user->forceFill(['token_ttl_hours' => 0])->save();

        $this->withToken($user->api_token)->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');

        $user->forceFill(['token_ttl_hours' => 1440, 'token_created_at' => now()->addMinute()])->save();
        $this->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');
    }
}
