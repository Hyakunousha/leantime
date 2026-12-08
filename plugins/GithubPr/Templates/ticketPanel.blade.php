@if (! empty($ticket))
@php
    $ticketId = (int) $ticket['id'];
    $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';
    $panelId = 'githubpr-ticket-panel-'.$ticketId;
    $linkInputId = 'githubpr-link-url-'.$ticketId;
    $gitCmd = 'git checkout -b '.$suggestedBranch;

    $stateStyleMap = [
        'draft' => 'background:#6b7280;color:#fff;',
        'open' => 'background:#16a34a;color:#fff;',
        'merged' => 'background:#7c3aed;color:#fff;',
        'closed' => 'background:#dc2626;color:#fff;',
    ];
    $reviewBadgeMap = [
        'approved' => ['label' => 'Approved', 'style' => 'color:#15803d;'],
        'changes_requested' => ['label' => 'Changes Requested', 'style' => 'color:#b91c1c;'],
        'pending' => ['label' => 'Review Pending', 'style' => 'color:#6b7280;'],
    ];
    $ciBadgeMap = [
        'success' => ['label' => 'CI Passed', 'style' => 'color:#15803d;'],
        'failure' => ['label' => 'CI Failed', 'style' => 'color:#b91c1c;'],
        'pending' => ['label' => 'CI Running', 'style' => 'color:#b45309;'],
        'unknown' => ['label' => 'No CI', 'style' => 'color:#6b7280;'],
    ];
@endphp

{{-- NOTE: Rendered inside ticketDetails.blade.php which sits inside an outer <form>. Never use nested <form> tags here. --}}
<div id="{{ $panelId }}" class="githubpr-panel" style="margin-top:16px; border:1px solid var(--main-border-color, #e5e7eb); border-radius:6px; padding:12px; background:var(--secondary-background, #fff);">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:10px;">
        <strong style="font-size:13px;">
            <i class="fa-brands fa-github" style="margin-right:4px;"></i> GitHub
        </strong>
        @if ($defaultRepo !== null)
            <span style="font-size:11px; color:#6b7280;" title="Default repository">
                {{ $defaultRepo['repo_full_name'] }}
            </span>
        @endif
    </div>

    @if (! empty($flashMessage))
        <div style="font-size:12px; padding:6px 8px; border-radius:4px; margin-bottom:8px; {{ $flashType === 'error' ? 'background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;' : 'background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;' }}">
            {{ $flashMessage }}
        </div>
    @endif

    @if ($defaultRepo !== null)
        <div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:10px;">
            <a href="{{ $createPrUrl }}"
               target="_blank"
               rel="noopener noreferrer"
               class="btn btn-primary btn-sm"
               style="font-size:12px; padding:4px 8px; text-decoration:none;">
                <i class="fa fa-code-pull-request"></i> Create PR on GitHub
            </a>

            @if ($searchPrsUrl !== null)
                <a href="{{ $searchPrsUrl }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="btn btn-outline btn-sm"
                   style="font-size:12px; padding:4px 8px; text-decoration:none;">
                    <i class="fa fa-search"></i> Search PRs
                </a>
            @endif
        </div>

        <div style="margin-bottom:10px; padding:6px 8px; border-radius:4px; background:rgba(0,0,0,0.03); font-size:11px;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                <code style="word-break:break-all; font-size:11px;">{{ $gitCmd }}</code>
                <button type="button"
                        class="btn btn-xs btn-outline"
                        style="font-size:11px; padding:2px 6px; flex-shrink:0;"
                        onclick="navigator.clipboard && navigator.clipboard.writeText(@js($gitCmd)); this.innerText='Copied'; setTimeout(() => { this.innerText='Copy'; }, 1500);">
                    Copy
                </button>
            </div>
        </div>
    @else
        <p style="font-size:12px; color:#6b7280; margin:0 0 10px 0;">
            No GitHub repository bound to this project yet.
            <a href="{{ $baseUrl }}/projects/showProject/{{ $ticket['projectId'] }}#githubpr">Bind a repo in Project Settings</a>.
        </p>
    @endif

    @if (count($prs) > 0)
        <div style="display:flex; flex-direction:column; gap:8px; margin-bottom:10px;">
            @foreach ($prs as $pr)
                @php
                    $stateStyle = $stateStyleMap[$pr['state']] ?? 'background:#6b7280;color:#fff;';
                    $reviewMeta = $reviewBadgeMap[$pr['review_state']] ?? $reviewBadgeMap['pending'];
                    $ciMeta = $ciBadgeMap[$pr['ci_state']] ?? $ciBadgeMap['unknown'];
                @endphp
                <div style="border:1px solid var(--main-border-color, #e5e7eb); border-radius:5px; padding:8px; font-size:12px;">
                    <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:6px; margin-bottom:4px;">
                        <a href="{{ $pr['url'] }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           style="font-weight:600; word-break:break-word; text-decoration:none;">
                            {{ $pr['repo_full_name'] }}#{{ $pr['pr_number'] }} — {{ $pr['title'] }}
                        </a>
                        <span style="font-size:10px; font-weight:600; text-transform:uppercase; padding:2px 6px; border-radius:10px; flex-shrink:0; {{ $stateStyle }}">
                            {{ $pr['state'] }}
                        </span>
                    </div>

                    <div style="font-size:11px; color:#6b7280; margin-bottom:4px;">
                        <span>{{ $pr['head_branch'] }} &rarr; {{ $pr['base_branch'] }}</span>
                        @if (! empty($pr['author_login']))
                            &middot; <span>&#64;{{ $pr['author_login'] }}</span>
                        @endif
                        &middot; <span style="color:#15803d;">+{{ $pr['additions'] }}</span>
                        <span style="color:#b91c1c;">-{{ $pr['deletions'] }}</span>
                        <span>({{ $pr['changed_files'] }}f)</span>
                    </div>

                    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px; font-size:11px; margin-bottom:6px;">
                        <span style="{{ $reviewMeta['style'] }}">{{ $reviewMeta['label'] }}</span>

                        @if (! empty($pr['ci_url']))
                            <a href="{{ $pr['ci_url'] }}" target="_blank" rel="noopener noreferrer" style="{{ $ciMeta['style'] }} text-decoration:underline;">
                                {{ $ciMeta['label'] }}
                            </a>
                        @else
                            <span style="{{ $ciMeta['style'] }}">{{ $ciMeta['label'] }}</span>
                        @endif

                        @if ($pr['state'] === 'open' || $pr['state'] === 'draft')
                            @if ($pr['mergeable'] === false)
                                <span style="color:#b91c1c; font-weight:600;">Merge Conflict</span>
                            @elseif ($pr['mergeable'] === null)
                                <span style="color:#6b7280;">Checking conflicts&hellip;</span>
                            @endif
                        @endif
                    </div>

                    @if (! empty($pr['reviewers']))
                        <div style="font-size:11px; color:#4b5563; margin-bottom:6px;">
                            @foreach ($pr['reviewers'] as $rev)
                                <span style="margin-right:6px;">
                                    &#64;{{ $rev['login'] }}:
                                    <strong style="{{ ($rev['state'] ?? '') === 'APPROVED' ? 'color:#15803d;' : 'color:#b91c1c;' }}">
                                        {{ ($rev['state'] ?? '') === 'APPROVED' ? 'Approved' : 'Changes' }}
                                    </strong>
                                </span>
                            @endforeach
                        </div>
                    @endif

                    <div style="display:flex; gap:6px; align-items:center;">
                        @if ($isAppConfigured)
                            <button type="button"
                                    class="btn btn-xs btn-outline"
                                    style="font-size:11px; padding:2px 6px;"
                                    hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs/{{ $pr['id'] }}/refresh"
                                    hx-target="#{{ $panelId }}"
                                    hx-swap="outerHTML">
                                <i class="fa fa-sync"></i> Refresh
                            </button>
                        @endif
                        <button type="button"
                                class="btn btn-xs btn-outline"
                                style="font-size:11px; padding:2px 6px; color:#b91c1c;"
                                hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs/{{ $pr['id'] }}/unlink"
                                hx-confirm="Unlink this PR from LT-{{ $ticketId }}?"
                                hx-target="#{{ $panelId }}"
                                hx-swap="outerHTML">
                            Unlink
                        </button>
                    </div>
                </div>
            @endforeach
        </div>
    @else
        <div style="font-size:12px; color:#6b7280; margin-bottom:10px;">
            No linked PRs yet. Reference <code>LT-{{ $ticketId }}</code> in your branch name or PR title to auto-link.
        </div>
    @endif

    @if ($isAppConfigured)
        <div style="display:flex; gap:6px; align-items:center;">
            <input type="url"
                   id="{{ $linkInputId }}"
                   name="pr_url"
                   placeholder="Paste GitHub PR URL to link..."
                   style="flex:1; min-width:0; font-size:12px; padding:4px 6px; margin:0;" />
            <button type="button"
                    class="btn btn-sm btn-outline"
                    style="font-size:12px; padding:4px 8px; flex-shrink:0;"
                    hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/link"
                    hx-include="#{{ $linkInputId }}"
                    hx-target="#{{ $panelId }}"
                    hx-swap="outerHTML">
                Link PR
            </button>
        </div>
    @endif
</div>
@endif
