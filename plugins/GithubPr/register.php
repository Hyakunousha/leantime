<?php

namespace Leantime\Plugins\GithubPr;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Plugins\GithubPr\Controllers\AdminSettings;
use Leantime\Plugins\GithubPr\Controllers\TicketPanel;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\UserTokenRepository;
use Leantime\Plugins\GithubPr\Repositories\WebhookDeliveryRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppClient;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use Leantime\Plugins\GithubPr\Services\RepoResolver;

// 1. Exempt public webhook route (HMAC-verified inside Webhook controller) and plugin JSON API
// (authenticates legacy x-api-key, Leantime 3.18 Personal Access Token Bearer, or 2FA-verified session inside Api controller).
EventDispatcher::add_filter_listener(
    'leantime.core.middleware.authcheck.__construct.publicActions',
    function (array $publicActions): array {
        foreach (['webhook.githubpr', 'api.githubpr'] as $action) {
            if (! in_array($action, $publicActions, true)) {
                $publicActions[] = $action;
            }
        }

        return $publicActions;
    }
);

// 2. Exempt webhook & OAuth callback paths from browser origin checks
EventDispatcher::add_filter_listener(
    'leantime.core.middleware.verifyrequestorigin.isExemptPath.csrfOriginExemptPaths',
    function (array $exemptPaths): array {
        foreach (['webhook/githubpr', 'githubpr/oauth/callback'] as $path) {
            if (! in_array($path, $exemptPaths, true)) {
                $exemptPaths[] = $path;
            }
        }

        return $exemptPaths;
    }
);

// 3. Inject GitHub PR panel into Task Detail right column (covers BOTH showTicketModal and standalone showTicket)
EventDispatcher::add_event_listener(
    'leantime.domain.tickets.templates.*.beforeEndRightColumn',
    function (array $params): void {
        $ticket = $params['ticket'] ?? null;
        $ticketId = is_object($ticket) ? (int) ($ticket->id ?? 0) : (is_array($ticket) ? (int) ($ticket['id'] ?? 0) : 0);

        if ($ticketId <= 0) {
            return;
        }

        try {
            /** @var TicketPanel $panelController */
            $panelController = app()->make(TicketPanel::class);
            $data = $panelController->buildPanelViewData($ticketId);
            echo app('view')->make('githubpr::ticketPanel', $data)->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render ticket panel', [
                'ticket_id' => $ticketId,
                'error' => $e->getMessage(),
            ]);
        }
    }
);

// 4. Inject GitHub tab button into Project Settings
EventDispatcher::add_event_listener(
    'leantime.domain.projects.templates.showProject.projectTabsList',
    function (): void {
        try {
            echo app('view')->make('githubpr::projectTabLink')->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render project tab link', ['error' => $e->getMessage()]);
        }
    }
);

// 5. Inject GitHub tab content into Project Settings
EventDispatcher::add_event_listener(
    'leantime.domain.projects.templates.showProject.projectTabsContent',
    function (): void {
        try {
            $projectId = (int) (request()->segment(3) ?: session('currentProject', 0));
            if ($projectId <= 0) {
                return;
            }

            /** @var ProjectRepoRepository $projectRepoRepo */
            $projectRepoRepo = app()->make(ProjectRepoRepository::class);
            /** @var GithubAppConfig $config */
            $config = app()->make(GithubAppConfig::class);
            /** @var GithubAppClient $githubClient */
            $githubClient = app()->make(GithubAppClient::class);
            /** @var TicketRepository $ticketRepo */
            $ticketRepo = app()->make(TicketRepository::class);

            $boundRepos = $projectRepoRepo->getByProject($projectId);
            $availableRepos = [];
            if ($config->isAppConfigured()) {
                try {
                    $availableRepos = $githubClient->listInstallationRepositories();
                } catch (\Throwable $e) {
                    Log::warning('GithubPr: could not list installation repos', ['error' => $e->getMessage()]);
                }
            }

            $statusLabels = $ticketRepo->getStateLabels($projectId);

            echo app('view')->make('githubpr::projectTabContent', [
                'projectId' => $projectId,
                'boundRepos' => $boundRepos,
                'availableRepos' => $availableRepos,
                'statusLabels' => $statusLabels,
                'isAppConfigured' => $config->isAppConfigured(),
            ])->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render project tab content', ['error' => $e->getMessage()]);
        }
    }
);

// 6. Inject GitHub OAuth tab button & content into User Profile Settings (`users/editOwn`)
EventDispatcher::add_event_listener(
    'leantime.domain.users.templates.editOwn.tabs',
    function (): void {
        try {
            echo app('view')->make('githubpr::userProfileTabLink')->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render user profile tab link', ['error' => $e->getMessage()]);
        }
    }
);

EventDispatcher::add_event_listener(
    'leantime.domain.users.templates.editOwn.tabsContent',
    function (): void {
        try {
            $userId = (int) session('userdata.id');
            if ($userId <= 0) {
                return;
            }

            /** @var UserTokenRepository $userTokenRepo */
            $userTokenRepo = app()->make(UserTokenRepository::class);
            /** @var GithubUserClient $userClient */
            $userClient = app()->make(GithubUserClient::class);

            echo app('view')->make('githubpr::userProfileTabContent', [
                'connection' => $userTokenRepo->getConnectionSummary($userId),
                'isOAuthConfigured' => $userClient->isOAuthConfigured(),
            ])->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render user profile tab content', ['error' => $e->getMessage()]);
        }
    }
);

// 7. Inject batched Kanban card PR badges (1 single JOIN query per board load, covers all cards with or without due dates)
EventDispatcher::add_event_listener(
    'leantime.*.beforeBodyClose',
    function (): void {
        try {
            $path = strtolower((string) request()->path());
            if (! str_contains($path, 'tickets/showkanban')) {
                return;
            }

            $projectId = (int) session('currentProject', 0);
            if ($projectId <= 0) {
                return;
            }

            /** @var PrRepository $prRepo */
            $prRepo = app()->make(PrRepository::class);
            $grouped = $prRepo->getByProject($projectId);
            if ($grouped === []) {
                return;
            }

            /** @var ProjectRepoRepository $projectRepoRepo */
            $projectRepoRepo = app()->make(ProjectRepoRepository::class);
            $projectRepos = $projectRepoRepo->getByProject($projectId);
            $repoLabels = RepoResolver::buildRepoLabelMap($projectRepos);
            $isMultiRepo = count($projectRepos) > 1;

            $badgesByTicket = [];
            foreach ($grouped as $ticketId => $prs) {
                $summary = PrRepository::summarizeForKanbanBadge($prs, $repoLabels, $isMultiRepo);
                if ($summary !== null) {
                    $badgesByTicket[(string) $ticketId] = $summary;
                }
            }

            if ($badgesByTicket !== []) {
                echo app('view')->make('githubpr::kanbanBadgesScript', [
                    'badgesByTicket' => $badgesByTicket,
                ])->render();
            }
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render Kanban PR badges', ['error' => $e->getMessage()]);
        }
    }
);

// 8. Inject GitHub PR diagnostics tab into Company Settings (`setting/editCompanySettings`)
EventDispatcher::add_event_listener(
    'leantime.domain.setting.templates.editCompanySettings.tabs',
    function (): void {
        try {
            echo app('view')->make('githubpr::adminTabLink')->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render admin tab link', ['error' => $e->getMessage()]);
        }
    }
);

EventDispatcher::add_event_listener(
    'leantime.domain.setting.templates.editCompanySettings.tabsContent',
    function (): void {
        try {
            /** @var AdminSettings $adminController */
            $adminController = app()->make(AdminSettings::class);
            echo app('view')->make('githubpr::adminTabContent', $adminController->buildDiagnosticsData())->render();
        } catch (\Throwable $e) {
            Log::error('GithubPr: failed to render admin tab content', ['error' => $e->getMessage()]);
        }
    }
);

// 9. Daily cron cleanup: prune webhook delivery deduplication rows older than 30 days
EventDispatcher::add_event_listener(
    'leantime.core.console.consolekernel.schedule.cron',
    function (array $params): void {
        if (! isset($params['schedule']) || ! ($params['schedule'] instanceof Schedule)) {
            return;
        }

        $params['schedule']->call(function (): void {
            app()->make(WebhookDeliveryRepository::class)->pruneOlderThan(30);
        })->name('githubpr:pruneWebhookDeliveries')->daily();
    }
);
