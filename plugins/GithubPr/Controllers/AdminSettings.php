<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\Response;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Plugins\GithubPr\Services\GithubAppClient;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use RuntimeException;

/**
 * Admin Global Settings & GitHub App connection diagnostics (`Company Settings -> GitHub PR`).
 */
class AdminSettings
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly GithubAppClient $appClient,
        private readonly GithubUserClient $userClient,
    ) {}

    /**
     * Build shared configuration status data for the Company Settings tab.
     *
     * @return array<string, mixed>
     */
    public function buildDiagnosticsData(): array
    {
        $baseUrl = $this->config->getAppBaseUrl();
        $privateKeyPath = $this->config->getPrivateKeyPath();
        $hasKey = $this->config->getPrivateKeyContents() !== '';

        return [
            'appId' => $this->config->getAppId(),
            'installationId' => $this->config->getInstallationId(),
            'privateKeyPath' => $privateKeyPath,
            'hasPrivateKey' => $hasKey,
            'isAppConfigured' => $this->config->isAppConfigured(),
            'isOAuthConfigured' => $this->userClient->isOAuthConfigured(),
            'isWebhookConfigured' => $this->config->isWebhookConfigured(),
            'systemUserId' => $this->config->getSystemUserId(),
            'webhookUrl' => $baseUrl.'/webhook/githubpr',
            'oauthCallbackUrl' => $this->userClient->getCallbackUrl(),
        ];
    }

    /**
     * HTMX action (`POST /githubpr/admin/test-connection`): live-tests JWT signing,
     * Installation Token minting, and repository listing against GitHub API.
     */
    public function testConnection(): Response
    {
        if (! $this->isAdmin()) {
            return new Response('Forbidden', 403);
        }

        if (! $this->config->isAppConfigured()) {
            return $this->renderResult(false, 'GitHub App environment variables or private key are missing.', []);
        }

        try {
            $this->appClient->getInstallationToken(forceRefresh: true);
            $repos = $this->appClient->listInstallationRepositories(forceRefresh: true);

            return $this->renderResult(
                true,
                sprintf('Connected to GitHub App successfully. %d repository(ies) accessible.', count($repos)),
                $repos
            );
        } catch (RuntimeException $e) {
            return $this->renderResult(false, 'Connection failed: '.$e->getMessage(), []);
        }
    }

    /**
     * @param  array<int, array{full_name: string, default_branch: string, private: bool}>  $repos
     */
    private function renderResult(bool $ok, string $message, array $repos): Response
    {
        $html = app('view')->make('githubpr::adminConnectionResult', [
            'ok' => $ok,
            'message' => $message,
            'repos' => $repos,
        ])->render();

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function isAdmin(): bool
    {
        $role = (string) session('userdata.role');

        return in_array($role, [Roles::$admin, Roles::$owner], true);
    }
}
