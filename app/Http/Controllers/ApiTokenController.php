<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Http\Controllers\Inertia\ApiTokenController as JetstreamApiTokenController;

/**
 * Always returns to the API token page after a change.
 *
 * Jetstream uses back(), which needs a Referer header. Our servers send
 * "Referrer-Policy: no-referrer", so back() falls back to the last full page
 * load and the user never sees the new token, which is only shown once.
 */
class ApiTokenController extends JetstreamApiTokenController
{
    /**
     * Create a new API token.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        try {
            return $this->toTokenPage(parent::store($request));
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('api-tokens.index'));
        }
    }

    /**
     * Update the given API token's permissions.
     *
     * @param  string  $tokenId
     *
     * @throws ValidationException
     */
    public function update(Request $request, $tokenId): RedirectResponse
    {
        try {
            return $this->toTokenPage(parent::update($request, $tokenId));
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('api-tokens.index'));
        }
    }

    /**
     * Delete the given API token.
     *
     * @param  string  $tokenId
     */
    public function destroy(Request $request, $tokenId): RedirectResponse
    {
        return $this->toTokenPage(parent::destroy($request, $tokenId));
    }

    private function toTokenPage(RedirectResponse $response): RedirectResponse
    {
        return $response->setTargetUrl(route('api-tokens.index'));
    }
}
