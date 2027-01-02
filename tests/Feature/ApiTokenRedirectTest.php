<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The servers send "Referrer-Policy: no-referrer", so these requests carry no
 * Referer header and back() would resolve to the last full page load instead.
 */
class ApiTokenRedirectTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($this->user)
            ->withSession(['_previous' => ['url' => url('/dashboard')]]);
    }

    public function test_creating_a_token_returns_to_the_token_page_and_shows_the_token(): void
    {
        $response = $this->post('/user/api-tokens', [
            'name' => 'Test Token',
            'permissions' => ['project:read'],
        ]);

        $response->assertRedirect(route('api-tokens.index'));

        $plainTextToken = session('flash.token');
        $this->assertNotEmpty($plainTextToken);
        $this->assertSame(
            hash('sha256', $plainTextToken),
            $this->user->tokens()->sole()->token
        );

        $this->get(route('api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('API/Index')
                ->where('jetstream.flash.token', $plainTextToken));
    }

    public function test_validation_errors_return_to_the_token_page(): void
    {
        $this->post('/user/api-tokens', ['name' => ''])
            ->assertRedirect(route('api-tokens.index'))
            ->assertSessionHasErrors('name');

        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_updating_a_token_returns_to_the_token_page(): void
    {
        $token = $this->user->createToken('Test Token', ['project:read'])->accessToken;

        $this->put("/user/api-tokens/{$token->id}", ['permissions' => ['project:update']])
            ->assertStatus(303)
            ->assertRedirect(route('api-tokens.index'));

        $this->assertSame(['project:update'], $token->fresh()->abilities);
    }

    public function test_deleting_a_token_returns_to_the_token_page(): void
    {
        $token = $this->user->createToken('Test Token', ['project:read'])->accessToken;

        $this->delete("/user/api-tokens/{$token->id}")
            ->assertStatus(303)
            ->assertRedirect(route('api-tokens.index'));

        $this->assertNull($token->fresh());
    }
}
