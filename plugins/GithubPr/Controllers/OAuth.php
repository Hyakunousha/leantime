<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Leantime\Plugins\GithubPr\Repositories\UserTokenRepository;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use RuntimeException;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Handles per-user GitHub App OAuth connect / callback / disconnect flows.
 */
class OAuth
{
    private const SESSION_STATE_KEY = 'githubpr_oauth_state';

    public function __construct(
        private readonly GithubUserClient $userClient,
        private readonly UserTokenRepository $userTokenRepo,
    ) {}

    public function connect(): RedirectResponse
    {
        $userId = (int) session('userdata.id');
        if ($userId <= 0) {
            return $this->redirectProfile('Please log in first.', 'error');
        }

        if (! $this->userClient->isOAuthConfigured()) {
            return $this->redirectProfile('GitHub OAuth is not configured (missing GITHUB_PR_CLIENT_ID / GITHUB_PR_CLIENT_SECRET).', 'error');
        }

        $state = bin2hex(random_bytes(24));
        session([self::SESSION_STATE_KEY => $state]);

        return new RedirectResponse($this->userClient->buildAuthorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $userId = (int) session('userdata.id');
        if ($userId <= 0) {
            return $this->redirectProfile('Session expired. Please log in and reconnect GitHub.', 'error');
        }

        if ($request->filled('error')) {
            $desc = (string) ($request->query('error_description') ?: $request->query('error'));

            return $this->redirectProfile('GitHub authorization cancelled: '.$desc, 'error');
        }

        $expectedState = (string) session(self::SESSION_STATE_KEY, '');
        $returnedState = (string) $request->query('state', '');
        session()->forget(self::SESSION_STATE_KEY);

        if ($expectedState === '' || $returnedState === '' || ! hash_equals($expectedState, $returnedState)) {
            return $this->redirectProfile('Invalid OAuth state. Please try connecting GitHub again.', 'error');
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return $this->redirectProfile('Missing authorization code from GitHub.', 'error');
        }

        try {
            $tokens = $this->userClient->exchangeCodeForToken($code);
            $ghUser = $this->userClient->fetchAuthenticatedUser($tokens['access_token']);

            $this->userTokenRepo->upsert(
                $userId,
                $ghUser['id'],
                $ghUser['login'],
                $tokens['access_token'],
                $tokens['refresh_token'],
                $tokens['expires_in']
            );

            return $this->redirectProfile(sprintf('Connected GitHub account @%s.', $ghUser['login']), 'success');
        } catch (RuntimeException $e) {
            Log::warning('GithubPr: OAuth callback failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return $this->redirectProfile('Failed to connect GitHub: '.$e->getMessage(), 'error');
        }
    }

    public function disconnect(): RedirectResponse
    {
        $userId = (int) session('userdata.id');
        if ($userId <= 0) {
            return $this->redirectProfile('Please log in first.', 'error');
        }

        $this->userTokenRepo->deleteByUserId($userId);

        return $this->redirectProfile('Disconnected your GitHub account.', 'success');
    }

    private function redirectProfile(string $message, string $type): RedirectResponse
    {
        session([
            'notification' => $message,
            'notificationType' => $type,
        ]);

        $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';

        return new RedirectResponse($baseUrl.'/users/editOwn#githubpr');
    }
}
