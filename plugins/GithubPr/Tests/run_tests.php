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
require_once __DIR__.'/../Services/RepoResolver.php';
require_once __DIR__.'/../Services/GithubAppClient.php';
require_once __DIR__.'/../Services/GithubUserClient.php';
require_once __DIR__.'/../Services/TicketStatusService.php';
require_once __DIR__.'/../Services/PrSyncService.php';
require_once __DIR__.'/../Repositories/PrRepository.php';
require_once __DIR__.'/../Controllers/Api.php';

use Leantime\Plugins\GithubPr\Controllers\Api as ApiController;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppClient;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use Leantime\Plugins\GithubPr\Services\PrSyncService;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\RepoResolver;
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
    'extracts unique ticket IDs from branch and title'
);
assertSameValue(
    [100],
    ReferenceParser::extractTicketIds(
        'task/lt-100-backend-post-order-freshdesk-survey-push',
        'task: [LT-100] [Backend] Post-Order Freshdesk Survey Push & Frequency Control',
        "Leantime Task: https://leantime.joseph-yin.com/tickets/showTicket/100\n- **FCM Payload Compatibility (with LT-101)**: Updated payload"
    ),
    'ignores incidental cross-task LT-101 mention in PR body when branch/title declare primary task LT-100'
);
assertSameValue(
    [100],
    ReferenceParser::extractTicketIds(
        'hotfix/freshdesk-survey',
        'Fix Freshdesk survey push',
        'Leantime Task: https://leantime.joseph-yin.com/tickets/showTicket/100'
    ),
    'falls back to PR body URL/LT ref when branch and title contain no ticket ID'
);
assertSameValue(
    [91, 92],
    ReferenceParser::extractTicketIds('hotfix/printing', 'fix: [LT-91] [LT-92] Printing & refund', 'Related: LT-99'),
    'extracts multiple primary IDs from title while still ignoring incidental body mentions'
);
assertSameValue(
    100,
    ReferenceParser::resolveBranchOwnerTicketId('task/lt-100-backend-survey', [101, 100]),
    'branch owner prefers ticket ID embedded in branch name so other tickets never steal the branch'
);
assertSameValue(
    91,
    ReferenceParser::resolveBranchOwnerTicketId('hotfix/no-ticket-in-branch', [91, 92]),
    'branch without embedded ticket ID attaches to first primary ticket only'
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

// 12. TicketStatusService adversarial multi-PR + closed/abandoned PR matrix
assertSameValue(
    0,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'closed'],
    ]),
    'merged + abandoned closed PR transitions to Done'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'closed'],
    ]),
    'only closed (unmerged) PR does NOT transition to Done'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'closed'],
        ['state' => 'closed'],
    ]),
    'multiple closed PRs with zero merged does NOT transition to Done'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'draft'],
    ]),
    'merged + draft PR blocks Done transition'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'open'],
        ['state' => 'closed'],
    ]),
    'merged + open + closed PR blocks Done transition while open PR remains'
);
assertSameValue(
    0,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'merged'],
        ['state' => 'closed'],
    ]),
    'all active PRs merged + one closed PR transitions to Done'
);
assertSameValue(
    null,
    TicketStatusService::resolveTargetStatus('merged', $autoCfg, [
        ['state' => 'merged'],
        ['state' => 'unexpected_state'],
    ]),
    'unknown PR state conservatively blocks Done transition'
);

// 13. RepoResolver utilities, keyword normalization & multi-repo matching (adversarial matrix)
assertSameValue('CRM_APP_HK', RepoResolver::deriveShortName('Hyakunousha/CRM_APP_HK'), 'derives short repo name');
assertSameValue('Hyakunousha', RepoResolver::deriveOwner('Hyakunousha/CRM_APP_HK'), 'derives repo owner');
assertSameValue(
    'Hyakunousha',
    RepoResolver::resolveSharedOwner([
        ['repo_full_name' => 'Hyakunousha/CRM_backend_HK'],
        ['repo_full_name' => 'hyakunousha/CRM_APP_HK'],
    ]),
    'resolves shared owner case-insensitively'
);
assertSameValue(
    null,
    RepoResolver::resolveSharedOwner([
        ['repo_full_name' => 'Hyakunousha/CRM_backend_HK'],
        ['repo_full_name' => 'OtherOrg/CRM_APP_HK'],
    ]),
    'returns null when bound repos belong to different owners'
);
assertSameValue(
    'frontend,app,ios,android,前端',
    RepoResolver::normalizeMatchTags("  Frontend, APP ， iOS ; android\nfrontend, 前端 , "),
    'normalizes mixed ASCII/Chinese commas, semicolons, newlines, casing, and duplicates'
);
assertSameValue(
    null,
    RepoResolver::sanitizeLabel("   \t  "),
    'whitespace-only repo label sanitizes to null'
);
assertSameValue(
    50,
    mb_strlen((string) RepoResolver::sanitizeLabel(str_repeat('A', 80))),
    'caps repo label length at 50 characters'
);
$longTagsInput = implode(',', array_map(static fn (int $i): string => 'keyword'.$i, range(1, 50)));
$longTagsNorm = RepoResolver::normalizeMatchTags($longTagsInput);
assertSameValue(true, mb_strlen($longTagsNorm) <= 255, 'caps normalized match_tags at 255 chars');
assertSameValue(false, str_ends_with($longTagsNorm, ','), 'token-boundary cap never leaves trailing comma');

$crmRepos = [
    [
        'repo_full_name' => 'Hyakunousha/CRM_backend_HK',
        'repo_label' => 'Backend',
        'match_tags' => 'backend,api,admin,后端',
        'default_branch' => 'uat',
        'is_default' => true,
    ],
    [
        'repo_full_name' => 'Hyakunousha/CRM_APP_HK',
        'repo_label' => 'Frontend',
        'match_tags' => 'frontend,app,ios,android,前端',
        'default_branch' => 'main',
        'is_default' => false,
    ],
];

// Tier 1 (tags) beats incidental mention of other side in headline
$mFrontend = RepoResolver::matchTicketToRepo(
    $crmRepos,
    '[Frontend] Support backend-configured Freshdesk URL override',
    'freshdesk,survey,order-push,frontend'
);
assertSameValue('Hyakunousha/CRM_APP_HK', $mFrontend['repo_full_name'] ?? null, 'Tier 1 frontend tag wins even when headline mentions backend');

// Tier 2 leading bracket prefix `[Backend]` with no tags
$mBackendPrefix = RepoResolver::matchTicketToRepo($crmRepos, '[Backend] Post-Order Freshdesk Survey Push', '');
assertSameValue('Hyakunousha/CRM_backend_HK', $mBackendPrefix['repo_full_name'] ?? null, 'Tier 2 bracket prefix matches Backend repo');

// Tier 1 conflict narrowed by Tier 2 leading prefix
$mNarrowed = RepoResolver::matchTicketToRepo($crmRepos, '[Frontend] Integrate with backend survey API', 'frontend,backend');
assertSameValue('Hyakunousha/CRM_APP_HK', $mNarrowed['repo_full_name'] ?? null, 'ambiguous tags narrowed unambiguously by leading [Frontend] prefix');

// Truly ambiguous tags without distinguishing prefix returns null (no guessing!)
$mAmbiguousTags = RepoResolver::matchTicketToRepo($crmRepos, 'Post-Order Survey Push', 'frontend,backend');
assertSameValue(null, $mAmbiguousTags, 'ambiguous tags without prefix returns null');

// Truly ambiguous headline returns null
$mAmbiguousHeadline = RepoResolver::matchTicketToRepo($crmRepos, 'Sync backend and frontend survey settings', '');
assertSameValue(null, $mAmbiguousHeadline, 'ambiguous headline mentioning both repos returns null');

// Word-boundary anti-false-positive (`app` must NOT match `apple` or `happy`; `api` must NOT match `rapid`)
$mNoFalsePos = RepoResolver::matchTicketToRepo($crmRepos, 'Rapid happy apple discount check', 'happy,rapid');
assertSameValue(null, $mNoFalsePos, 'ASCII keywords enforce alphanumeric boundaries (no substring false positives)');

// Non-ASCII CJK keyword match
$mCjk = RepoResolver::matchTicketToRepo($crmRepos, '【前端】问卷弹窗优化', '');
assertSameValue('Hyakunousha/CRM_APP_HK', $mCjk['repo_full_name'] ?? null, 'matches CJK bracketed keyword cleanly');

// Repo with label only and empty match_tags still matches by label
$labelOnlyRepos = [
    ['repo_full_name' => 'Hyakunousha/OMS', 'repo_label' => 'Backend', 'match_tags' => '', 'default_branch' => 'main', 'is_default' => true],
    ['repo_full_name' => 'Hyakunousha/kds-app', 'repo_label' => 'KDS', 'match_tags' => '', 'default_branch' => 'main', 'is_default' => false],
];
$mLabelOnly = RepoResolver::matchTicketToRepo($labelOnlyRepos, '[KDS] Fix order ready sound', '');
assertSameValue('Hyakunousha/kds-app', $mLabelOnly['repo_full_name'] ?? null, 'repo_label participates in auto-matching when match_tags is empty');

// 14. RepoResolver::resolveTargetRepo precedence truth table
$rExplicit = RepoResolver::resolveTargetRepo(
    $crmRepos,
    'Hyakunousha/CRM_APP_HK',
    [['repo_full_name' => 'Hyakunousha/CRM_backend_HK', 'state' => 'open']],
    [['repo_full_name' => 'Hyakunousha/CRM_backend_HK', 'branch_name' => 'task/lt-100']],
    '[Backend] Task',
    'backend'
);
assertSameValue('Hyakunousha/CRM_APP_HK', $rExplicit['repo']['repo_full_name'] ?? null, 'explicit pinned repo overrides PR, branch, tags, and default');
assertSameValue('explicit', $rExplicit['source'], 'explicit resolution reports source=explicit');

// Stale/unbound explicit repo falls through cleanly
$rStaleExplicit = RepoResolver::resolveTargetRepo(
    $crmRepos,
    'Hyakunousha/REMOVED_REPO',
    [],
    [],
    '[Frontend] App Push Routing',
    'frontend'
);
assertSameValue('Hyakunousha/CRM_APP_HK', $rStaleExplicit['repo']['repo_full_name'] ?? null, 'stale unbound explicit repo falls through to tag_match');
assertSameValue('tag_match', $rStaleExplicit['source'], 'stale explicit fallback reports source=tag_match');

// Active open PR beats older merged PR from another repo
$rPrPriority = RepoResolver::resolveTargetRepo(
    $crmRepos,
    null,
    [
        ['repo_full_name' => 'Hyakunousha/CRM_backend_HK', 'state' => 'merged'],
        ['repo_full_name' => 'Hyakunousha/CRM_APP_HK', 'state' => 'open'],
    ],
    [],
    'Generic task',
    ''
);
assertSameValue('Hyakunousha/CRM_APP_HK', $rPrPriority['repo']['repo_full_name'] ?? null, 'open PR takes priority over merged PR from another repo');
assertSameValue('pr', $rPrPriority['source'], 'PR resolution reports source=pr');

// Case-insensitive repo name match for branch
$rBranchCase = RepoResolver::resolveTargetRepo(
    $crmRepos,
    null,
    [],
    [['repo_full_name' => 'hyakunousha/crm_app_hk', 'branch_name' => 'task/lt-101']],
    'Generic task',
    ''
);
assertSameValue('Hyakunousha/CRM_APP_HK', $rBranchCase['repo']['repo_full_name'] ?? null, 'active branch resolves target repo case-insensitively');
assertSameValue('branch', $rBranchCase['source'], 'branch resolution reports source=branch');

// Default fallback when nothing matches
$rDefault = RepoResolver::resolveTargetRepo($crmRepos, null, [], [], 'Unclassified ticket', '');
assertSameValue('Hyakunousha/CRM_backend_HK', $rDefault['repo']['repo_full_name'] ?? null, 'unmatched ticket falls back to project default repo');
assertSameValue('default', $rDefault['source'], 'default fallback reports source=default');

// Empty project repos
$rEmpty = RepoResolver::resolveTargetRepo([], 'Hyakunousha/CRM_APP_HK', [], [], 'Anything', '');
assertSameValue(null, $rEmpty['repo'], 'empty projectRepos yields null repo');
assertSameValue('none', $rEmpty['source'], 'empty projectRepos yields source=none');

// 15. Multi-repo Kanban badges (PrRepository::summarizeForKanbanBadge)
$crmLabels = RepoResolver::buildRepoLabelMap($crmRepos);
$bMultiSingle = PrRepository::summarizeForKanbanBadge(
    [['repo_full_name' => 'hyakunousha/crm_app_hk', 'pr_number' => 12, 'title' => 'Push routing', 'state' => 'open', 'review_state' => 'approved', 'ci_state' => 'success', 'mergeable' => true, 'url' => 'https://github.com/Hyakunousha/CRM_APP_HK/pull/12']],
    $crmLabels,
    true
);
assertSameValue('[Frontend] #12 · Approved', $bMultiSingle['label'] ?? null, 'multi-repo single PR badge prefixes repo label case-insensitively');
assertSameValue(1, count($bMultiSingle['pills'] ?? []), 'multi-repo single PR badge emits 1 clickable pill');

$bMultiTwo = PrRepository::summarizeForKanbanBadge(
    [
        ['repo_full_name' => 'Hyakunousha/CRM_backend_HK', 'pr_number' => 10, 'title' => 'BE', 'state' => 'merged', 'review_state' => 'approved', 'ci_state' => 'success', 'mergeable' => true, 'url' => 'https://github.com/Hyakunousha/CRM_backend_HK/pull/10'],
        ['repo_full_name' => 'Hyakunousha/CRM_APP_HK', 'pr_number' => 11, 'title' => 'FE', 'state' => 'open', 'review_state' => 'pending', 'ci_state' => 'failure', 'mergeable' => true, 'url' => 'https://github.com/Hyakunousha/CRM_APP_HK/pull/11'],
        ['repo_full_name' => 'Hyakunousha/CRM_APP_HK', 'pr_number' => 9, 'title' => 'Old abandoned FE', 'state' => 'closed', 'review_state' => 'pending', 'ci_state' => 'unknown', 'mergeable' => null, 'url' => 'https://github.com/Hyakunousha/CRM_APP_HK/pull/9'],
    ],
    $crmLabels,
    true
);
assertSameValue('[Backend] Merged · [Frontend] CI Failed', $bMultiTwo['label'] ?? null, 'multi-repo Kanban badge filters closed PR and shows per-repo states');
assertSameValue('warning', $bMultiTwo['tone'] ?? null, 'multi-repo Kanban badge flags warning when FE CI fails');
assertSameValue(2, count($bMultiTwo['pills'] ?? []), 'multi-repo Kanban badge emits 2 clickable pills (excluding closed)');
assertSameValue('https://github.com/Hyakunousha/CRM_APP_HK/pull/11', $bMultiTwo['pills'][1]['url'] ?? null, 'second Kanban pill links directly to Frontend PR');

// Single-repo abandoned closed PR filtered when active/merged exists
$bSingleWithClosed = PrRepository::summarizeForKanbanBadge([
    ['repo_full_name' => 'Hyakunousha/OMS', 'pr_number' => 7, 'state' => 'merged', 'url' => 'https://github.com/Hyakunousha/OMS/pull/7'],
    ['repo_full_name' => 'Hyakunousha/OMS', 'pr_number' => 5, 'state' => 'closed', 'url' => 'https://github.com/Hyakunousha/OMS/pull/5'],
]);
assertSameValue('PR #7 · Merged', $bSingleWithClosed['label'] ?? null, 'single-repo badge ignores abandoned closed PR when merged PR exists');

// All-closed PRs with historical CI failures must stay tone=closed (not warning)
$bAllClosedSingle = PrRepository::summarizeForKanbanBadge([
    ['repo_full_name' => 'Hyakunousha/OMS', 'pr_number' => 5, 'state' => 'closed', 'ci_state' => 'failure', 'url' => 'https://github.com/Hyakunousha/OMS/pull/5'],
    ['repo_full_name' => 'Hyakunousha/OMS', 'pr_number' => 6, 'state' => 'closed', 'review_state' => 'changes_requested', 'url' => 'https://github.com/Hyakunousha/OMS/pull/6'],
]);
assertSameValue('2/2 PRs Closed', $bAllClosedSingle['label'] ?? null, 'all-closed single-repo badge shows Closed count');
assertSameValue('closed', $bAllClosedSingle['tone'] ?? null, 'all-closed PRs never show warning tone for old CI failure');

$bAllClosedMulti = PrRepository::summarizeForKanbanBadge(
    [
        ['repo_full_name' => 'Hyakunousha/CRM_backend_HK', 'pr_number' => 5, 'state' => 'closed', 'ci_state' => 'failure', 'url' => 'https://github.com/Hyakunousha/CRM_backend_HK/pull/5'],
        ['repo_full_name' => 'Hyakunousha/CRM_APP_HK', 'pr_number' => 6, 'state' => 'closed', 'mergeable' => false, 'url' => 'https://github.com/Hyakunousha/CRM_APP_HK/pull/6'],
    ],
    $crmLabels,
    true
);
assertSameValue('[Backend] Closed · [Frontend] Closed', $bAllClosedMulti['label'] ?? null, 'all-closed multi-repo badge labels both closed');
assertSameValue('closed', $bAllClosedMulti['tone'] ?? null, 'all-closed multi-repo badge uses closed tone');

// 16. ReferenceParser::isValidBranchName, buildOrgSearchPrsUrl & buildGitCheckoutCommand
assertSameValue(true, ReferenceParser::isValidBranchName('main'), 'accepts main branch');
assertSameValue(true, ReferenceParser::isValidBranchName('release/v2.1_hotfix-1'), 'accepts slash/dot/underscore/hyphen branch');
assertSameValue(false, ReferenceParser::isValidBranchName('main; rm -rf /'), 'rejects shell injection chars in branch name');
assertSameValue(false, ReferenceParser::isValidBranchName('feat/..evil'), 'rejects double-dot traversal in branch name');
assertSameValue(false, ReferenceParser::isValidBranchName('-leading-dash'), 'rejects leading dash in branch name');
assertSameValue(false, ReferenceParser::isValidBranchName('/leading-slash'), 'rejects leading slash in branch name');
assertSameValue(false, ReferenceParser::isValidBranchName('trailing-slash/'), 'rejects trailing slash in branch name');
assertSameValue(false, ReferenceParser::isValidBranchName(''), 'rejects empty branch name');
assertSameValue(false, ReferenceParser::isValidBranchName(str_repeat('a', 256)), 'rejects >255 char branch name');

$orgSearch = ReferenceParser::buildOrgSearchPrsUrl('Hyakunousha', 101);
assertSameValue(
    true,
    str_starts_with($orgSearch, 'https://github.com/pulls?')
        && (str_contains($orgSearch, 'org%3AHyakunousha') || str_contains($orgSearch, 'org:Hyakunousha'))
        && str_contains($orgSearch, 'LT-101'),
    'builds org-wide GitHub PR search URL for multi-repo projects'
);
assertSameValue(
    'git fetch origin && git checkout feat/lt-101-push',
    ReferenceParser::buildGitCheckoutCommand('feat/lt-101-push', 'task/lt-101-fallback', 'uat'),
    'checkout command uses existing remote branch when present'
);
assertSameValue(
    'git fetch origin && git checkout -b task/lt-101-push origin/uat',
    ReferenceParser::buildGitCheckoutCommand(null, 'task/lt-101-push', 'uat'),
    'new branch checkout command cuts cleanly from origin/<baseBranch>'
);

// 17. Api::extractCredentialCandidates (dedup, case-insensitive Bearer, rejects Basic)
assertSameValue(
    ['pat_secret_123'],
    ApiController::extractCredentialCandidates('pat_secret_123', 'Bearer pat_secret_123', 'pat_secret_123'),
    'deduplicates identical credential sent in both x-api-key and Bearer headers'
);
assertSameValue(
    ['lt_key_1', 'pat_token_2'],
    ApiController::extractCredentialCandidates('  lt_key_1  ', 'bearer   pat_token_2  '),
    'extracts both distinct x-api-key and case-insensitive Bearer tokens'
);
assertSameValue(
    [],
    ApiController::extractCredentialCandidates('', 'Basic dXNlcjpwYXNz'),
    'ignores non-Bearer Basic Authorization header'
);

// 18. Regression checks on Blade templates (Blade escape bug, nested forms, hx-vals JSON safety)
$templateDir = __DIR__.'/../Templates';
foreach (glob($templateDir.'/*.blade.php') ?: [] as $tplPath) {
    $tplContent = (string) file_get_contents($tplPath);
    assertSameValue(
        false,
        str_contains($tplContent, '@{{'),
        sprintf('%s contains no accidental Blade @{{ escape sequences', basename($tplPath))
    );
}
$ticketPanelTpl = (string) file_get_contents($templateDir.'/ticketPanel.blade.php');
assertSameValue(
    false,
    (bool) preg_match('/<form\b/i', $ticketPanelTpl),
    'ticketPanel.blade.php contains zero nested <form> tags'
);
assertSameValue(
    true,
    str_contains($ticketPanelTpl, '&#64;{{ $userGithub[\'github_login\'] ?? \'\' }}'),
    'ticketPanel.blade.php merge confirm escapes @ with &#64; so Blade evaluates github_login'
);
assertSameValue(
    false,
    str_contains($ticketPanelTpl, "hx-vals='@json("),
    'ticketPanel.blade.php does not use @json inside hx-vals (JSON_HEX_QUOT breaks JSON.parse)'
);
assertSameValue(
    false,
    str_contains($ticketPanelTpl, 'hx-disabled-elt="closest .githubpr-repo-switcher button"'),
    'ticketPanel.blade.php does not use broken closest-descendant selector in hx-disabled-elt'
);
assertSameValue(
    true,
    str_contains($ticketPanelTpl, 'hx-disabled-elt="#{{ $switcherId }} button"'),
    'ticketPanel.blade.php disables all repo switcher buttons via unique container ID selector'
);
assertSameValue(
    true,
    str_contains($ticketPanelTpl, 'white-space:normal; overflow-wrap:anywhere; word-break:break-word; background:transparent; border:none; padding:0; font-size:11px; color:#111827;'),
    'Linked Branches code element wraps cleanly without overlapping the Copy button'
);
$apiControllerSrc = (string) file_get_contents(__DIR__.'/../Controllers/Api.php');
assertSameValue(
    false,
    str_contains($apiControllerSrc, 'setApiUserSession'),
    'Api controller token auth stays stateless and never writes PAT to persistent cookie session'
);

if ($failed > 0) {
    fwrite(STDERR, sprintf("\nFAILED: %d passed, %d failed\n", $passed, $failed));
    exit(1);
}

echo sprintf("OK: %d assertions passed, 0 failed.\n", $passed);
