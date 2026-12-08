<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Db\Db as DbCore;

/**
 * Stores per-user GitHub App OAuth tokens encrypted at rest via Laravel Crypt.
 */
class UserTokenRepository
{
    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * Fetch decrypted GitHub token metadata for a Leantime user, or null if not connected.
     *
     * @return array{
     *     user_id: int,
     *     github_user_id: int,
     *     github_login: string,
     *     access_token: string,
     *     refresh_token: ?string,
     *     token_expires_at: ?string,
     *     updated_at: string
     * }|null
     */
    public function findByUserId(int $userId): ?array
    {
        $row = $this->db->table('zp_github_user_tokens')
            ->where('user_id', $userId)
            ->first();

        if ($row === null) {
            return null;
        }

        try {
            $accessToken = Crypt::decryptString((string) $row->access_token_encrypted);
            $refreshToken = ! empty($row->refresh_token_encrypted)
                ? Crypt::decryptString((string) $row->refresh_token_encrypted)
                : null;
        } catch (\Throwable $e) {
            Log::warning('GithubPr: failed to decrypt user GitHub token', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return [
            'user_id' => (int) $row->user_id,
            'github_user_id' => (int) $row->github_user_id,
            'github_login' => (string) $row->github_login,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_expires_at' => $row->token_expires_at !== null ? (string) $row->token_expires_at : null,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /**
     * Return public connection summary (without decrypting tokens) for profile display.
     *
     * @return array{github_user_id: int, github_login: string, updated_at: string}|null
     */
    public function getConnectionSummary(int $userId): ?array
    {
        $row = $this->db->table('zp_github_user_tokens')
            ->select('github_user_id', 'github_login', 'updated_at')
            ->where('user_id', $userId)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'github_user_id' => (int) $row->github_user_id,
            'github_login' => (string) $row->github_login,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    public function upsert(
        int $userId,
        int $githubUserId,
        string $githubLogin,
        string $accessToken,
        ?string $refreshToken,
        ?int $expiresInSeconds,
    ): void {
        $now = date('Y-m-d H:i:s');
        $expiresAt = $expiresInSeconds !== null && $expiresInSeconds > 0
            ? date('Y-m-d H:i:s', time() + $expiresInSeconds)
            : null;

        $payload = [
            'github_user_id' => $githubUserId,
            'github_login' => $githubLogin,
            'access_token_encrypted' => Crypt::encryptString($accessToken),
            'refresh_token_encrypted' => $refreshToken !== null && $refreshToken !== ''
                ? Crypt::encryptString($refreshToken)
                : null,
            'token_expires_at' => $expiresAt,
            'updated_at' => $now,
        ];

        $existing = $this->db->table('zp_github_user_tokens')
            ->where('user_id', $userId)
            ->exists();

        if ($existing) {
            $this->db->table('zp_github_user_tokens')
                ->where('user_id', $userId)
                ->update($payload);
        } else {
            $this->db->table('zp_github_user_tokens')->insert(array_merge($payload, [
                'user_id' => $userId,
                'created_at' => $now,
            ]));
        }
    }

    public function deleteByUserId(int $userId): void
    {
        $this->db->table('zp_github_user_tokens')
            ->where('user_id', $userId)
            ->delete();
    }
}
