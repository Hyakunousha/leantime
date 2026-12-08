<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

class WebhookDeliveryRepository
{
    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * Atomically record a GitHub delivery ID. Returns false if already processed.
     */
    public function recordIfNew(string $deliveryId, string $eventName): bool
    {
        $deliveryId = trim($deliveryId);
        if ($deliveryId === '') {
            return true;
        }

        $inserted = $this->db->table('zp_github_webhook_deliveries')->insertOrIgnore([
            'delivery_id' => mb_substr($deliveryId, 0, 64),
            'event_name' => mb_substr($eventName, 0, 50),
            'processed_at' => date('Y-m-d H:i:s'),
        ]);

        return $inserted > 0;
    }

    /**
     * Delete delivery records older than `$retentionDays` days.
     */
    public function pruneOlderThan(int $retentionDays = 30): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));

        return $this->db->table('zp_github_webhook_deliveries')
            ->where('processed_at', '<', $cutoff)
            ->delete();
    }
}
