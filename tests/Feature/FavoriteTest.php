<?php

namespace Tests\Feature;

use App\Models\Favorite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FavoriteTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function guest_is_redirected_from_favorites_page(): void
    {
        $this->get('/favorites')->assertRedirect('/login');
    }

    #[Test]
    public function guest_cannot_delete_favorites(): void
    {
        $this->delete('/favorites/5114')->assertRedirect('/login');
    }

    #[Test]
    public function authenticated_user_can_view_favorites_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/favorites')->assertStatus(200);
    }

    #[Test]
    public function toggle_favorite_requires_authentication(): void
    {
        $this->postJson('/favorites/toggle', [
            'mal_id' => 5114,
            'title' => 'Fullmetal Alchemist: Brotherhood',
        ])->assertStatus(401);
    }

    #[Test]
    public function authenticated_user_can_add_and_remove_favorite_via_toggle(): void
    {
        $user = User::factory()->create();

        $payload = [
            'mal_id' => 5114,
            'title' => 'Fullmetal Alchemist: Brotherhood',
            'image_url' => 'https://example.com/fma.jpg',
            'score' => 9.11,
            'type' => 'TV',
            'year' => 2009,
        ];

        $this->actingAs($user)->postJson('/favorites/toggle', $payload)
            ->assertStatus(200)
            ->assertJson(['status' => 'added']);

        $this->assertDatabaseHas('favorites', [
            'user_id' => $user->id,
            'mal_id' => 5114,
            'title' => 'Fullmetal Alchemist: Brotherhood',
        ]);

        $this->actingAs($user)->postJson('/favorites/toggle', $payload)
            ->assertStatus(200)
            ->assertJson(['status' => 'removed']);

        $this->assertDatabaseMissing('favorites', [
            'user_id' => $user->id,
            'mal_id' => 5114,
        ]);
    }

    #[Test]
    public function authenticated_user_can_delete_own_favorite(): void
    {
        $user = User::factory()->create();

        Favorite::create([
            'user_id' => $user->id,
            'mal_id' => 9253,
            'title' => 'Steins;Gate',
        ]);

        $this->actingAs($user)
            ->delete('/favorites/9253')
            ->assertRedirect(route('favorites.index'));

        $this->assertDatabaseMissing('favorites', [
            'user_id' => $user->id,
            'mal_id' => 9253,
        ]);
    }

    #[Test]
    public function user_cannot_modify_or_delete_another_users_favorites(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        Favorite::create([
            'user_id' => $owner->id,
            'mal_id' => 5114,
            'title' => 'Fullmetal Alchemist: Brotherhood',
        ]);

        // Other user attempting DELETE on same mal_id must not remove owner's favorite
        $this->actingAs($otherUser)
            ->delete('/favorites/5114')
            ->assertRedirect(route('favorites.index'));

        $this->assertDatabaseHas('favorites', [
            'user_id' => $owner->id,
            'mal_id' => 5114,
        ]);

        // Other user toggling same mal_id only creates their own record, leaving owner's untouched
        $this->actingAs($otherUser)->postJson('/favorites/toggle', [
            'mal_id' => 5114,
            'title' => 'Fullmetal Alchemist: Brotherhood',
        ])->assertStatus(200)->assertJson(['status' => 'added']);

        $this->assertDatabaseHas('favorites', ['user_id' => $owner->id, 'mal_id' => 5114]);
        $this->assertDatabaseHas('favorites', ['user_id' => $otherUser->id, 'mal_id' => 5114]);
    }
}
