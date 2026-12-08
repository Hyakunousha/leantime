<?php

namespace Leantime\Plugins\GithubPr\Services;

/**
 * Single source of truth for GithubPr plugin environment configuration.
 */
class GithubAppConfig
{
    public function getAppId(): string
    {
        return trim((string) env('GITHUB_PR_APP_ID', ''));
    }

    public function getInstallationId(): string
    {
        return trim((string) env('GITHUB_PR_INSTALLATION_ID', ''));
    }

    public function getClientId(): string
    {
        return trim((string) env('GITHUB_PR_CLIENT_ID', ''));
    }

    public function getClientSecret(): string
    {
        return trim((string) env('GITHUB_PR_CLIENT_SECRET', ''));
    }

    public function getWebhookSecret(): string
    {
        return trim((string) env('GITHUB_PR_WEBHOOK_SECRET', ''));
    }

    public function getPrivateKeyPath(): string
    {
        return trim((string) env('GITHUB_PR_PRIVATE_KEY_PATH', '/run/secrets/github-app-private-key.pem'));
    }

    public function getPrivateKeyContents(): string
    {
        $inline = (string) env('GITHUB_PR_PRIVATE_KEY', '');
        if ($inline !== '') {
            return str_replace('\\n', "\n", $inline);
        }

        $path = $this->getPrivateKeyPath();
        if ($path !== '' && is_readable($path)) {
            $contents = file_get_contents($path);

            return $contents === false ? '' : $contents;
        }

        return '';
    }

    public function getSystemUserId(): int
    {
        $id = (int) env('GITHUB_PR_SYSTEM_USER_ID', 1);

        return $id > 0 ? $id : 1;
    }

    public function getAppBaseUrl(): string
    {
        $url = trim((string) env('LEAN_APP_URL', defined('BASE_URL') ? (string) BASE_URL : ''));

        return rtrim($url, '/');
    }

    public function getGithubApiBaseUrl(): string
    {
        return rtrim((string) env('GITHUB_PR_API_URL', 'https://api.github.com'), '/');
    }

    public function getGithubWebBaseUrl(): string
    {
        return rtrim((string) env('GITHUB_PR_WEB_URL', 'https://github.com'), '/');
    }

    public function isAppConfigured(): bool
    {
        return $this->getAppId() !== ''
            && $this->getInstallationId() !== ''
            && $this->getPrivateKeyContents() !== '';
    }

    public function isWebhookConfigured(): bool
    {
        return $this->getWebhookSecret() !== '';
    }
}
