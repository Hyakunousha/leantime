<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\PrSyncService;

/**
 * Public HMAC-authenticated GitHub Webhook receiver (`POST /webhook/githubpr`).
 */
class Webhook
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly PrSyncService $syncService,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = $this->config->getWebhookSecret();
        if ($secret === '') {
            Log::error('GithubPr: webhook received but GITHUB_PR_WEBHOOK_SECRET is not set.');

            return response()->json(['error' => 'Webhook secret not configured'], 503);
        }

        $rawBody = (string) $request->getContent();
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if (! PrSyncService::verifySignature($rawBody, $signature, $secret)) {
            Log::warning('GithubPr: rejected webhook with invalid signature', [
                'delivery' => $request->header('X-GitHub-Delivery'),
                'event' => $request->header('X-GitHub-Event'),
            ]);

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Invalid JSON payload'], 400);
        }

        $eventName = (string) $request->header('X-GitHub-Event', '');
        $deliveryId = (string) $request->header('X-GitHub-Delivery', '');

        try {
            $result = $this->syncService->processWebhook($eventName, $deliveryId, $payload);

            return response()->json($result, 200);
        } catch (\Throwable $e) {
            Log::error('GithubPr: webhook processing error', [
                'event' => $eventName,
                'delivery' => $deliveryId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Webhook processing failed'], 500);
        }
    }
}
