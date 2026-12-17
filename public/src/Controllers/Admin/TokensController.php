<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * API tokens (tokens.manage): made with a name, scopes and an optional expiry, shown once, revoked at once.
 */
final class TokensController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->list([], []);
    }

    public function create(Request $request): Response
    {
        try {
            $made = $this->app->apiTokens()->create(
                $request->input('name'),
                $request->body['scopes'] ?? [],
                $request->input('expires'),
                $this->user()->id,
            );
        } catch (ValidationException $exception) {
            return $this->list($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->audit('token.created', 'token:' . $made['id'], ['name' => $request->input('name')]);

        // Shown in this answer only: the secret is never stored, not even in the session.
        return $this->list([], [], 201, $made['token']);
    }

    /** @param array<string, string> $params */
    public function revoke(Request $request, array $params): Response
    {
        if ($this->app->apiTokens()->revoke((int) $params['id'])) {
            $this->audit('token.revoked', 'token:' . $params['id']);
        }

        return $this->redirectWith('/admin/tokens', 'success', $this->t('The token is revoked.'));
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function list(array $errors, array $old, int $status = 200, ?string $token = null): Response
    {
        return $this->page('admin/tokens', [
            'tokens' => $this->app->apiTokens()->all(),
            'token' => $token,
            'errors' => $errors,
            'old' => $old,
        ], $status);
    }
}
