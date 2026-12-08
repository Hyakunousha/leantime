<?php

use Illuminate\Support\Facades\Route;
use Leantime\Plugins\GithubPr\Controllers\ProjectSettings;
use Leantime\Plugins\GithubPr\Controllers\TicketPanel;
use Leantime\Plugins\GithubPr\Controllers\Webhook;

// Public HMAC-authenticated GitHub Webhook endpoint
Route::post('/webhook/githubpr', [Webhook::class, 'handle'])->name('githubpr.webhook');

// Project Settings -> GitHub repository bindings & automation rules
Route::post('/githubpr/project/{projectId}/repos', [ProjectSettings::class, 'bindRepo'])
    ->whereNumber('projectId')
    ->name('githubpr.project.bind');

Route::post('/githubpr/project/{projectId}/repos/{bindingId}/default', [ProjectSettings::class, 'setDefaultRepo'])
    ->whereNumber(['projectId', 'bindingId'])
    ->name('githubpr.project.default');

Route::post('/githubpr/project/{projectId}/repos/{bindingId}/delete', [ProjectSettings::class, 'removeRepo'])
    ->whereNumber(['projectId', 'bindingId'])
    ->name('githubpr.project.remove');

Route::post('/githubpr/project/{projectId}/automation', [ProjectSettings::class, 'saveAutomation'])
    ->whereNumber('projectId')
    ->name('githubpr.project.automation');

// Task Detail Page HTMX endpoints
Route::get('/githubpr/tickets/{ticketId}/panel', [TicketPanel::class, 'show'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.panel');

Route::post('/githubpr/tickets/{ticketId}/link', [TicketPanel::class, 'linkPr'])
    ->whereNumber('ticketId')
    ->name('githubpr.ticket.link');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/refresh', [TicketPanel::class, 'refreshPr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.refresh');

Route::post('/githubpr/tickets/{ticketId}/prs/{prRowId}/unlink', [TicketPanel::class, 'unlinkPr'])
    ->whereNumber(['ticketId', 'prRowId'])
    ->name('githubpr.ticket.unlink');
