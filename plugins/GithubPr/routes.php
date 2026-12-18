<?php

use Illuminate\Support\Facades\Route;
use Leantime\Plugins\GithubPr\Controllers\AdminSettings;
use Leantime\Plugins\GithubPr\Controllers\Api;
use Leantime\Plugins\GithubPr\Controllers\OAuth;
use Leantime\Plugins\GithubPr\Controllers\ProjectSettings;
use Leantime\Plugins\GithubPr\Controllers\TicketPanel;
use Leantime\Plugins\GithubPr\Controllers\Webhook;

// Admin Global Settings connection diagnostics
Route::post('/githubpr/admin/test-connection', [AdminSettings::class, 'testConnection'])
    ->name('githubpr.admin.testConnection');

// Public HMAC-authenticated GitHub Webhook endpoint
Route::post('/webhook/githubpr', [Webhook::class, 'handle'])->name('githubpr.webhook');

// Per-user GitHub App OAuth connect / callback / disconnect
Route::get('/githubpr/oauth/connect', [OAuth::class, 'connect'])->name('githubpr.oauth.connect');
Route::get('/githubpr/oauth/callback', [OAuth::class, 'callback'])->name('githubpr.oauth.callback');
Route::post('/githubpr/oauth/disconnect', [OAuth::class, 'disconnect'])->name('githubpr.oauth.disconnect');

// Project Settings -> GitHub repository bindings & automation rules
Route::post('/githubpr/project/{projectId}/repos', [ProjectSettings::class, 'bindRepo'])
    ->whereNumber('projectId')
    ->name('githubpr.project.bind');

Route::post('/githubpr/project/{projectId}/repos/{bindingId}/update', [ProjectSettings::class, 'updateRepo'])
    ->whereNumber(['projectId', 'bindingId'])
    ->name('githubpr.project.update');

Route::post('/githubpr/project/{projectId}/repos/{bindingId}/default', [ProjectSettings::class, 'setDefaultRepo'])
    ->whereNumber(['projectId', 'bindingId'])
    ->name('githubpr.project.default');

Route::post('/githubpr/project/{projectId}/repos/{bindingId}/delete', [ProjectSettings::class, 'removeRepo'])
    ->whereNumber(['projectId', 'bindingId'])
    ->name('githubpr.project.remove');

Route::post('/githubpr/project/{projectId}/automation', [ProjectSettings::class, 'saveAutomation'])
    ->whereNumber('projectId')
    ->name('githubpr.project.automation');

// Task Detail Page HTMX endpoints (read + user-OAuth-authenticated write actions)
Route::get('/githubpr/tickets/{ticketId}/panel', [TicketPanel::class, 'show'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.panel');

Route::post('/githubpr/tickets/{ticketId}/target-repo', [TicketPanel::class, 'setTargetRepo'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.targetRepo');

Route::post('/githubpr/tickets/{ticketId}/branches', [TicketPanel::class, 'createBranch'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.createBranch');

Route::post('/githubpr/tickets/{ticketId}/prs', [TicketPanel::class, 'createPr'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.createPr');

Route::post('/githubpr/tickets/{ticketId}/link', [TicketPanel::class, 'linkPr'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.link');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/refresh', [TicketPanel::class, 'refreshPr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.refresh');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/merge', [TicketPanel::class, 'mergePr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.merge');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/draft', [TicketPanel::class, 'toggleDraft'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.draft');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/close', [TicketPanel::class, 'closePr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.close');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/unlink', [TicketPanel::class, 'unlinkPr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.unlink');

// Authenticated JSON API endpoint for MCP (`get_ticket_prs`)
Route::get('/api/githubpr/tickets/{ticketId}/prs', [Api::class, 'ticketPrs'])
    ->whereNumber('ticketId')
    ->name('githubpr.api.ticketPrs');
