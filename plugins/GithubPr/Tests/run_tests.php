<?php

declare(strict_types=1);

/**
 * Standalone unit tests for GithubPr Phase 1 core logic (ReferenceParser,
 * PrSyncService::verifySignature, GithubAppClient RS256 JWT + summarizers,
 * and TicketStatusService multi-PR status transition guard).
 *
 * Run with: php plugins/GithubPr/Tests/run_tests.php
 */

require_once __DIR__.'/../Services/GithubAppConfig.php';
require_once __DIR__.'/../Services/ReferenceParser.php';
require_once __DIR__.'/../Services/GithubAppClient.php';
require_once __DIR__.'/../Services/GithubUserClient.php';
require_once __DIR__.'/../Services/TicketStatusService.php';
require_once __DIR__.'/../Services/PrSyncService.php';
require_once __DIR__.'/../Repositories/PrRepository.php';

use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppClient;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use Leantime\Plugins\GithubPr\Services\PrSyncService;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;

$passed = 0;
$failed = 0;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;

        return;
    }

    $failed++;
    fwrite(STDERR, sprintf(
        "FAIL: %s\n  Expected: %s\n  Actual:   %s\n",
        $label,
        var_export($expected, true),
        var_export($actual, true)
    ));
}

// 1. ReferenceParser::extractTicketIds
assertSameValue(
    [88],
    ReferenceParser::extractTicketIds('lt-88-fix-shop-modal', 'Fix shop modal', ''),
    'extracts ticket ID from branch name'
);
assertSameValue(
    [88, 89],
    ReferenceParser::extractTicketIds('feature/LT-88', '[LT-89] File sorting', 'See https://leantime.joseph-yin.com/#/tickets/showTicket/88'),
    'extracts unique ticket IDs from branch, title, and URL'
);
assertSameValue(
    [],
    ReferenceParser::extractTicketIds('fix/issue-88', 'Fixes #88 and PLT-99', 'Ref #123'),
    'ignores bare #88 and prefixed PLT-99'
);

// 2. ReferenceParser::buildBranchName (with type prefix), buildPrTitle, buildPrBody, parsePrUrl & buildCreatePrUrl
assertSameValue(
    'fix/lt-88-admin-fix-shop-modal',
    ReferenceParser::buildBranchName(88, '[Admin] Fix Shop Modal!', '{type}/lt-{id}-{slug}', 'bug'),
    'builds fix/ branch name for bug'
);
assertSameValue(
    'feat/lt-89-file-sorting',
    ReferenceParser::buildBranchName(89, 'File Sorting', '{type}/lt-{id}-{slug}', 'story'),
    'builds feat/ branch name for story'
);
assertSameValue(
    'task/lt-90',
    ReferenceParser::buildBranchName(90, '中文标题无英文', '{type}/lt-{id}-{slug}', 'task'),
    'handles non-ASCII-only headline cleanly with type prefix'
);
assertSameValue(
    'fix: [LT-88] Fix Shop Modal',
    ReferenceParser::buildPrTitle(88, 'Fix Shop Modal', 'bug'),
    'builds fix: PR title prefix for bug'
);
assertSameValue(
    'feat: [LT-89] Add file sorting',
    ReferenceParser::buildPrTitle(89, 'Add file sorting', 'story'),
    'builds feat: PR title prefix for story'
);
$prBody = ReferenceParser::buildPrBody(88, 'bug', 'https://leantime.joseph-yin.com');
assertSameValue(
    true,
    str_contains($prBody, '[LT-88](https://leantime.joseph-yin.com/tickets/showTicket/88)')
        && str_contains($prBody, '**Type:** Bug'),
    'PR body includes clickable Leantime task link and type'
);
assertSameValue(
    ['repo' => 'Hyakunousha/h-musubi', 'number' => 305],
    ReferenceParser::parsePrUrl('https://github.com/Hyakunousha/h-musubi/pull/305/files'),
    'parses GitHub PR URL with trailing /files'
);
assertSameValue(
    null,
    ReferenceParser::parsePrUrl('https://github.com/Hyakunousha/h-musubi/issues/305'),
    'rejects non-PR GitHub issue URL'
);

$compareUrl = ReferenceParser::buildCreatePrUrl(
    'Hyakunousha/h-musubi',
    'main',
    'fix/lt-88-fix-shop',
    88,
    'Fix Shop Modal',
    'https://leantime.joseph-yin.com',
    'https://github.com',
    'bug'
);
assertSameValue(
    true,
    str_starts_with($compareUrl, 'https://github.com/Hyakunousha/h-musubi/compare/main...fix/lt-88-fix-shop?')
        && str_contains($compareUrl, 'expand=1')
        && (str_contains($compareUrl, rawurlencode('fix: [LT-88] Fix Shop Modal'))
            || str_contains($compareUrl, urlencode('fix: [LT-88] Fix Shop Modal')))
        && (str_contains($compareUrl, rawurlencode('https://leantime.joseph-yin.com/tickets/showTicket/88'))
            || str_contains($compareUrl, urlencode('https://leantime.joseph-yin.com/tickets/showTicket/88'))),
    'builds pre-filled GitHub compare URL with type prefix and task link'
);

// 3. PrSyncService::verifySignature
$body = '{"action":"opened","number":42}';
$secret = 'super-secret-webhook-key';
$validSig = 'sha256='.hash_hmac('sha256', $body, $secret);
assertSameValue(true, PrSyncService::verifySignature($body, $validSig, $secret), 'accepts valid HMAC-SHA256 signature');
assertSameValue(false, PrSyncService::verifySignature($body.' ', $validSig, $secret), 'rejects tampered body');
assertSameValue(false, PrSyncService::verifySignature($body, 'sha1=deadbeef', $secret), 'rejects non-sha256 prefix');
assertSameValue(false, PrSyncService::verifySignature($body, $validSig, ''), 'rejects empty secret');

// 4. GithubAppClient RS256 JWT generation & OpenSSL verification
$keyResource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$privatePem = '';
openssl_pkey_export($keyResource, $privatePem);
$pubDetails = openssl_pkey_get_details($keyResource);
$publicPem = (string) ($pubDetails['key'] ?? '');

$stubConfig = new class($privatePem) extends GithubAppConfig {
    public function __construct(private string $pem) {}
    public function getAppId(): string { return '999001'; }
    public function getInstallationId(): string { return '12345'; }
    public function getPrivateKeyContents(): string { return $this->pem; }
    public function getGithubApiBaseUrl(): string { return 'https://api.github.com'; }
};

$client = new GithubAppClient($stubConfig);
$jwt = $client->createAppJwt(1700000000);
$parts = explode('.', $jwt);
assertSameValue(3, count($parts), 'JWT has 3 dot-separated segments');
$rawSig = base64_decode(strtr($parts[2], '-_', '+/'));
$verified = openssl_verify($parts[0].'.'.$parts[1], $rawSig, $publicPem, OPENSSL_ALGO_SHA256);
assertSameValue(1, $verified, 'RS256 JWT signature verifies against public key');

// 5. GithubAppClient PR state, review summary & CI aggregation
assertSameValue('merged', GithubAppClient::normalizePrState(['state' => 'closed', 'merged' => true]), 'normalizes merged PR');
assertSameValue('draft', GithubAppClient::normalizePrState(['state' => 'open', 'draft' => true]), 'normalizes draft PR');
assertSameValue('closed', GithubAppClient::normalizePrState(['state' => 'closed', 'merged' => false]), 'normalizes unmerged closed PR');

$reviewSummary = GithubAppClient::summarizeReviews([
    ['user' => ['login' => 'alice'], 'state' => 'APPROVED'],
    ['user' => ['login' => 'bob'], 'state' => 'CHANGES_REQUESTED'],
    ['user' => ['login' => 'bob'], 'state' => 'APPROVED'],
]);
assertSameValue('approved', $reviewSummary['state'], 'latest APPROVED overrides earlier CHANGES_REQUESTED by same reviewer');

$reviewSummaryDismissed = GithubAppClient::summarizeReviews([
    ['user' => ['login' => 'alice'], 'state' => 'APPROVED'],
    ['user' => ['login' => 'alice'], 'state' => 'DISMISSED'],
]);
assertSameValue('pending', $reviewSummaryDismissed['state'], 'DISMISSED removes prior approval');

assertSameValue('failure', GithubAppClient::aggregateCiStates(['success', 'pending', 'failure']), 'CI failure dominates');
assertSameValue('pending', GithubAppClient::aggregateCiStates(['success', 'pending']), 'CI pending dominates success');
assertSameValue('success', GithubAppClient::aggregateCiStates(['success', 'success']), 'CI all success');
assertSameValue('unknown', GithubAppClient::aggregateCiStates([]), 'CI empty is unknown');

// 6. TicketStatusService multi-PR all-merged guard
$autoCfg = ['enabled' => true, 'on_open' => 4, 'on_review' => 2, 'on_changes' => 4, 'on_merge' => 0];
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'open'],
    ]),
    'does NOT transition to Done while another PR is still open'
);
assertSameValue(
    0,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'merged'],
    ]),
    'transitions to Done once ALL linked PRs are merged'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', array_merge($autoCfg, ['enabled' => false]), [['state' => 'merged']]),
    'respects enabled=false toggle'
);
assertSameValue(
    2,
    TicketStatusService::resolveTargetStatus('ready_for_review', $autoCfg, [['state' => 'open']]),
    'transitions on ready_for_review'
);

// 7. GithubUserClient::evaluateMergeGuard (permission + branch protection enforcement)
$cleanPr = [
    'repo_full_name' => 'Hyakunousha/h-musubi',
    'state' => 'open',
    'review_state' => 'approved',
    'ci_state' => 'success',
    'mergeable' => true,
    'mergeable_state' => 'clean',
];
$noPerm = ['can_push' => false, 'can_merge' => false];
$hasPerm = ['can_push' => true, 'can_merge' => true];

$gUnconnected = GithubUserClient::evaluateMergeGuard(false, $noPerm, $cleanPr);
assertSameValue(false, $gUnconnected['allowed'], 'blocks merge when user has not connected GitHub');

$gNoPerm = GithubUserClient::evaluateMergeGuard(true, $noPerm, $cleanPr);
assertSameValue(false, $gNoPerm['allowed'], 'blocks merge when connected user lacks repo write/merge permission');
assertSameValue(true, str_contains((string) $gNoPerm['reason'], 'Hyakunousha/h-musubi'), 'no-perm reason names the repo');

$gDraft = GithubUserClient::evaluateMergeGuard(true, $hasPerm, array_merge($cleanPr, ['state' => 'draft']));
assertSameValue(false, $gDraft['allowed'], 'blocks merge on draft PR');

$gConflict = GithubUserClient::evaluateMergeGuard(true, $hasPerm, array_merge($cleanPr, ['mergeable' => false]));
assertSameValue(false, $gConflict['allowed'], 'blocks merge when merge conflict exists');

$gChanges = GithubUserClient::evaluateMergeGuard(true, $hasPerm, array_merge($cleanPr, ['review_state' => 'changes_requested']));
assertSameValue(false, $gChanges['allowed'], 'blocks merge when reviewer requested changes');

$gProtected = GithubUserClient::evaluateMergeGuard(true, $hasPerm, array_merge($cleanPr, ['mergeable_state' => 'blocked']));
assertSameValue(false, $gProtected['allowed'], 'blocks merge when branch protection blocks PR');

$gCiFail = GithubUserClient::evaluateMergeGuard(true, $hasPerm, array_merge($cleanPr, ['ci_state' => 'failure']));
assertSameValue(false, $gCiFail['allowed'], 'blocks merge when CI checks fail');

$gAllowed = GithubUserClient::evaluateMergeGuard(true, $hasPerm, $cleanPr);
assertSameValue(true, $gAllowed['allowed'], 'allows merge when connected with permission and clean PR');
assertSameValue(null, $gAllowed['reason'], 'clean merge guard has null reason');

// 8. PrRepository::summarizeForKanbanBadge
assertSameValue(null, PrRepository::summarizeForKanbanBadge([]), 'empty PR list yields null Kanban badge');

$bApproved = PrRepository::summarizeForKanbanBadge([
    ['pr_number' => 305, 'state' => 'open', 'review_state' => 'approved', 'ci_state' => 'success', 'mergeable' => true, 'url' => 'https://github.com/Hyakunousha/h-musubi/pull/305'],
]);
assertSameValue('PR #305 · Approved', $bApproved['label'] ?? null, 'single approved PR Kanban badge');
assertSameValue('approved', $bApproved['tone'] ?? null, 'single approved PR Kanban badge tone');

$bMultiPartial = PrRepository::summarizeForKanbanBadge([
    ['pr_number' => 10, 'state' => 'merged', 'review_state' => 'approved', 'ci_state' => 'success', 'mergeable' => true, 'url' => 'https://github.com/a/b/pull/10'],
    ['pr_number' => 11, 'state' => 'open', 'review_state' => 'pending', 'ci_state' => 'failure', 'mergeable' => true, 'url' => 'https://github.com/a/b/pull/11'],
]);
assertSameValue('1/2 PRs Merged', $bMultiPartial['label'] ?? null, 'multi-PR partial merge count label');
assertSameValue('warning', $bMultiPartial['tone'] ?? null, 'multi-PR warning tone when open PR has failing CI');

$bMultiDone = PrRepository::summarizeForKanbanBadge([
    ['pr_number' => 10, 'state' => 'merged', 'url' => 'https://github.com/a/b/pull/10'],
    ['pr_number' => 11, 'state' => 'merged', 'url' => 'https://github.com/a/b/pull/11'],
]);
assertSameValue('2/2 PRs Merged', $bMultiDone['label'] ?? null, 'multi-PR all merged label');
assertSameValue('merged', $bMultiDone['tone'] ?? null, 'multi-PR all merged tone');

// 9. ReferenceParser::buildAiWorkPrompt
$aiPrompt = ReferenceParser::buildAiWorkPrompt(
    89,
    'Hyakunousha/h-musubi',
    'main',
    'feat/lt-89-file-sorting',
    'https://leantime.joseph-yin.com',
    'story',
    'Add file sorting'
);
assertSameValue(true, str_contains($aiPrompt, 'get_ticket(89)'), 'AI prompt references MCP get_ticket');
assertSameValue(true, str_contains($aiPrompt, '`feat/lt-89-file-sorting`'), 'AI prompt includes typed branch name');
assertSameValue(true, str_contains($aiPrompt, '`feat: [LT-89] Add file sorting`'), 'AI prompt includes typed PR title');
assertSameValue(true, str_contains($aiPrompt, '`Hyakunousha/h-musubi`'), 'AI prompt includes bound repo');
assertSameValue(true, str_contains($aiPrompt, 'https://leantime.joseph-yin.com/tickets/showTicket/89'), 'AI prompt includes direct Leantime task URL');

// 10. ReferenceParser::prTextContainsTaskLink & buildBacklinkComment (auto-backlink idempotency)
assertSameValue(true, ReferenceParser::prTextContainsTaskLink('See https://leantime.joseph-yin.com/tickets/showTicket/89', 89), 'detects direct task URL in PR body');
assertSameValue(true, ReferenceParser::prTextContainsTaskLink('See https://leantime.joseph-yin.com/#/tickets/showTicket/89', 89), 'detects hash task URL in PR body');
assertSameValue(false, ReferenceParser::prTextContainsTaskLink('See https://leantime.joseph-yin.com/tickets/showTicket/890', 89), 'does not falsely match 89 inside 890');
assertSameValue(false, ReferenceParser::prTextContainsTaskLink('Ref: LT-89 (no URL)', 89), 'returns false when only LT-89 text without clickable URL');

$backlink = ReferenceParser::buildBacklinkComment(89, '[File Management] Add sorting', 'task', 'https://leantime.joseph-yin.com');
assertSameValue(true, ReferenceParser::prTextContainsTaskLink($backlink, 89), 'generated backlink comment is detected as idempotent');
assertSameValue(true, str_contains($backlink, 'https://leantime.joseph-yin.com/tickets/showTicket/89'), 'backlink comment contains clickable URL');
assertSameValue(true, str_contains($backlink, '(`Task`)'), 'backlink comment contains ticket type label');

// 11. GithubAppClient::formatApiError (extracts 422 errors[] details)
assertSameValue(
    'Validation Failed: No commits between main and task/lt-89-test',
    GithubAppClient::formatApiError([
        'message' => 'Validation Failed',
        'errors' => [['resource' => 'PullRequest', 'code' => 'custom', 'message' => 'No commits between main and task/lt-89-test']],
    ]),
    'formats GitHub 422 custom error message'
);
assertSameValue(
    'Validation Failed: head invalid',
    GithubAppClient::formatApiError([
        'message' => 'Validation Failed',
        'errors' => [['resource' => 'PullRequest', 'field' => 'head', 'code' => 'invalid']],
    ]),
    'formats GitHub 422 field/code error when message is omitted'
);

if ($failed > 0) {
    fwrite(STDERR, sprintf("\nFAILED: %d passed, %d failed\n", $passed, $failed));
    exit(1);
}

echo sprintf("OK: %d assertions passed, 0 failed.\n", $passed);
