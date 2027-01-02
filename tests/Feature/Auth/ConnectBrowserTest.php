<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Connecting an account with the NMR dataset browser instead of copying an API token.
 */
class ConnectBrowserTest extends TestCase
{
    use RefreshDatabase;

    private const BACK = 'https://nmr-data.nmrxiv.org/api/uploads/account/return';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function test_a_guest_signs_in_first_and_comes_back(): void
    {
        $this->get($this->address())->assertRedirect(route('login'));
        $this->assertSame($this->address(), urldecode(session('url.intended')));
        $this->get($this->address(['via' => 'orcid']))->assertRedirect('/auth/login/orcid');
    }

    public function test_the_person_agrees_and_the_server_gets_a_token(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user)->get($this->address())->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ConnectBrowser', false)->where('host', 'nmr-data.nmrxiv.org')->where('given.state', 'abc'));

        $code = $this->agree($user);
        $token = $this->exchange($code)->assertOk()->json('token');
        $this->assertTrue(PersonalAccessToken::findToken($token)->tokenable->is($user));
        $this->exchange($code)->assertStatus(400); // it works once

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->deleteJson('/api/v1/nmr-data/token')->assertOk()->assertJson(['revoked' => true]);
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_a_code_is_worth_nothing_without_the_secret_or_when_it_is_old(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->exchange($this->agree($user), ['code_verifier' => str_repeat('x', 43)])->assertStatus(400);
        $code = $this->agree($user);
        $this->travel(3)->minutes();
        $this->exchange($code)->assertStatus(400);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_nobody_is_sent_to_an_unknown_address(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user)->get($this->address(['redirect_uri' => 'https://example.com/']))->assertStatus(400);
        $this->actingAs($user)->post('/connect/nmr-data', $this->given(['redirect_uri' => self::BACK.'/../x']))->assertStatus(400);
        $this->actingAs($user)->get($this->address(['code_challenge' => 'short']))->assertStatus(400);
    }

    public function test_an_account_needs_a_verified_email_address(): void
    {
        $user = User::factory()->withPersonalTeam()->unverified()->create();
        $this->actingAs($user)->get($this->address())->assertRedirect(route('verification.notice'));
        $this->actingAs($user)->post('/connect/nmr-data', $this->given())->assertRedirect(route('verification.notice'));
    }

    public function test_a_token_that_the_person_made_stays(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $token = $user->createToken('mine')->plainTextToken;
        $this->withToken($token)->deleteJson('/api/v1/nmr-data/token')->assertOk()->assertJson(['revoked' => false]);
        $this->assertNotNull(PersonalAccessToken::findToken($token));
    }

    private function agree(User $user): string
    {
        $address = $this->actingAs($user)->post('/connect/nmr-data', $this->given(), ['X-Inertia' => 'true'])
            ->assertStatus(409)->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith(self::BACK.'?', $address);
        parse_str(parse_url($address, PHP_URL_QUERY), $back);
        $this->assertSame('abc', $back['state']);

        return $back['code'];
    }

    private function exchange(string $code, array $other = [])
    {
        return $this->postJson('/api/v1/nmr-data/token', ['code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::BACK, ...$other]);
    }

    private function given(array $other = []): array
    {
        return ['redirect_uri' => self::BACK, 'state' => 'abc', 'code_challenge' => self::CHALLENGE, ...$other];
    }

    private function address(array $other = []): string
    {
        // In the order of Request::fullUrl(), which sorts.
        $given = $this->given($other);
        ksort($given);

        return url('/connect/nmr-data').'?'.urldecode(http_build_query($given));
    }
}
