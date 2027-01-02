<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response as AnyResponse;

/**
 * Connects an nmrXiv account with the NMR dataset browser, so that nobody has to copy an API token.
 *
 * The browser sends the person here. Once they agree, they go back with a code that works once and for
 * a short time. The browser's server exchanges it for a token, and has to show the secret (code_verifier)
 * whose hash (code_challenge) came with the person, as in OAuth 2.0 with PKCE.
 */
class ConnectBrowserController extends Controller
{
    private const TOKEN_NAME = 'NMR dataset browser';

    private const SECONDS = 120;

    public function show(Request $request): Response|RedirectResponse
    {
        $given = $this->validated($request);

        if (! $request->user()) {
            redirect()->setIntendedUrl($request->fullUrl());

            return $request->query('via') === 'orcid' ? redirect('/auth/login/orcid') : redirect()->route('login');
        }
        if (! $request->user()->hasVerifiedEmail()) {
            redirect()->setIntendedUrl($request->fullUrl());

            return redirect()->route('verification.notice');
        }

        return Inertia::render('ConnectBrowser', [
            'given' => $given,
            'host' => parse_url($given['redirect_uri'], PHP_URL_HOST),
            'team' => $request->user()->currentTeam?->personal_team ? null : $request->user()->currentTeam?->name,
        ]);
    }

    public function store(Request $request): AnyResponse
    {
        $given = $this->validated($request);
        $code = Str::random(64);
        Cache::put($this->key($code), [
            'user_id' => $request->user()->id,
            'redirect_uri' => $given['redirect_uri'],
            'code_challenge' => $given['code_challenge'],
        ], self::SECONDS);

        return Inertia::location($given['redirect_uri'].'?'.http_build_query(['code' => $code, 'state' => $given['state']]));
    }

    public function token(Request $request): JsonResponse
    {
        $given = $request->validate([
            'code' => ['required', 'string', 'size:64'],
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
            'redirect_uri' => ['required', 'string'],
        ]);
        $agreed = Cache::pull($this->key($given['code']));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $given['code_verifier'], true)), '+/', '-_'), '=');
        $user = $agreed ? config('auth.providers.users.model')::find($agreed['user_id']) : null;

        if (! $user || ! hash_equals($agreed['code_challenge'], $challenge) || $agreed['redirect_uri'] !== $given['redirect_uri']) {
            return response()->json(['error' => 'This code is not valid any more'], 400);
        }

        return response()->json(['token' => $user->createToken(self::TOKEN_NAME)->plainTextToken]);
    }

    /**
     * The browser disconnects: its token stops working. A token that the person made themselves stays.
     */
    public function revoke(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        $ours = $token instanceof PersonalAccessToken && $token->name === self::TOKEN_NAME;
        if ($ours) {
            $token->delete();
        }

        return response()->json(['revoked' => $ours]);
    }

    /**
     * @return array{redirect_uri: string, state: string, code_challenge: string}
     */
    private function validated(Request $request): array
    {
        $given = validator($request->only('redirect_uri', 'state', 'code_challenge'), [
            'redirect_uri' => ['required', 'string'],
            'state' => ['required', 'string', 'max:200'],
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
        ]);
        // No redirect back: the address came from elsewhere, and a person cannot correct it.
        abort_if($given->fails() || ! in_array($request->input('redirect_uri'), config('services.nmr_data.redirects'), true), 400);

        return $given->validated();
    }

    private function key(string $code): string
    {
        return 'connect-browser:'.hash('sha256', $code);
    }
}
