@if (! empty($ticket))
@php
    $ticketId = (int) $ticket['id'];
    $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';
    $panelId = 'githubpr-ticket-panel-'.$ticketId;
    $linkInputId = 'githubpr-link-url-'.$ticketId;
    $branchBoxId = 'githubpr-branch-box-'.$ticketId;
    $branchRepoId = 'githubpr-branch-repo-'.$ticketId;
    $branchBaseId = 'githubpr-branch-base-'.$ticketId;
    $branchNameId = 'githubpr-branch-name-'.$ticketId;
    $prApiBoxId = 'githubpr-pr-api-box-'.$ticketId;
    $prRepoId = 'githubpr-pr-repo-'.$ticketId;
    $prHeadId = 'githubpr-pr-head-'.$ticketId;
    $prBaseId = 'githubpr-pr-base-'.$ticketId;
    $prTitleId = 'githubpr-pr-title-'.$ticketId;
    $prBodyId = 'githubpr-pr-body-'.$ticketId;
    $prDraftId = 'githubpr-pr-draft-'.$ticketId;
    $activeHeadDefault = ! empty($branches) ? (string) $branches[0]['branch_name'] : $suggestedBranch;
    $gitCmd = ! empty($branches)
        ? 'git fetch origin && git checkout '.$branches[0]['branch_name']
        : 'git checkout -b '.$suggestedBranch;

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

{{-- Rendered inside ticketDetails.blade.php (outer form). Zero nested forms allowed here: use HTMX attributes only. --}}
<div id="{{ $panelId }}" class="githubpr-panel" style="margin-top:16px; border:1px solid var(--main-border-color, #e5e7eb); border-radius:6px; padding:12px; background:var(--secondary-background, #fff); box-sizing:border-box; max-width:100%; overflow:hidden;">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; gap:6px;">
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

            @if ($isOAuthConfigured)
                @if ($canCreateBranch)
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            style="font-size:12px; padding:4px 8px;"
                            onclick="var el = document.getElementById('{{ $branchBoxId }}'); if (el) { el.style.display = el.style.display === 'none' ? 'block' : 'none'; }">
                        <i class="fa fa-code-branch"></i> Create Branch
                    </button>
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            style="font-size:12px; padding:4px 8px;"
                            onclick="var el = document.getElementById('{{ $prApiBoxId }}'); if (el) { el.style.display = el.style.display === 'none' ? 'block' : 'none'; }">
                        <i class="fa fa-plus"></i> Create PR (API)
                    </button>
                @else
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            disabled="disabled"
                            style="font-size:12px; padding:4px 8px; opacity:0.6; cursor:not-allowed;"
                            title="{{ $userGithub === null ? 'Connect your GitHub account in Profile Settings to create remote branches or PRs' : 'You do not have write permission on any bound repository' }}">
                        <i class="fa fa-code-branch"></i> Create Branch
                    </button>
                @endif
            @endif

            @if ($searchPrsUrl !== null)
                <a href="{{ $searchPrsUrl }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="btn btn-outline btn-sm"
                   style="font-size:12px; padding:4px 8px; text-decoration:none;">
                    <i class="fa fa-search"></i> Search PRs
                </a>
            @endif

            @if (! empty($aiPrompt))
                <button type="button"
                        class="btn btn-outline btn-sm"
                        style="font-size:12px; padding:4px 8px;"
                        title="Copy a ready-to-paste prompt for Cursor / Antigravity / Claude Code (uses Leantime MCP + git checkout)"
                        onclick="navigator.clipboard && navigator.clipboard.writeText(@js($aiPrompt)); var orig = this.innerHTML; this.innerText='Prompt Copied'; setTimeout(() => { this.innerHTML = orig; }, 1500);">
                    <i class="fa fa-wand-magic-sparkles"></i> Copy AI Prompt
                </button>
            @endif
        </div>

        @if ($isOAuthConfigured && $canCreateBranch)
            <div id="{{ $branchBoxId }}" style="display:none; border:1px solid var(--main-border-color, #e5e7eb); border-radius:5px; padding:8px; margin-bottom:10px; font-size:12px; background:rgba(0,0,0,0.02);">
                <div style="margin-bottom:6px;">
                    <label for="{{ $branchRepoId }}" style="font-size:11px; display:block; margin-bottom:2px;">Repository</label>
                    <select id="{{ $branchRepoId }}" name="branch_repo" style="width:100%; font-size:12px; padding:4px 28px 4px 8px; margin:0; height:auto; background-position:right 8px center;"
                            onchange="var opt = this.options[this.selectedIndex]; if (opt && opt.dataset.base) { document.getElementById('{{ $branchBaseId }}').value = opt.dataset.base; }">
                        @foreach ($projectRepos as $r)
                            <option value="{{ $r['repo_full_name'] }}" data-base="{{ $r['default_branch'] }}">{{ $r['repo_full_name'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="display:flex; gap:6px; margin-bottom:6px;">
                    <div style="flex:0 0 38%;">
                        <label for="{{ $branchBaseId }}" style="font-size:11px; display:block; margin-bottom:2px;">Base</label>
                        <input type="text" id="{{ $branchBaseId }}" name="branch_base" value="{{ $defaultRepo['default_branch'] }}" style="width:100%; font-size:12px; padding:3px 6px; margin:0;" />
                    </div>
                    <div style="flex:1; min-width:0;">
                        <label for="{{ $branchNameId }}" style="font-size:11px; display:block; margin-bottom:2px;">New Branch</label>
                        <input type="text" id="{{ $branchNameId }}" name="branch_name" value="{{ $suggestedBranch }}" style="width:100%; font-size:12px; padding:3px 6px; margin:0;" />
                    </div>
                </div>
                <button type="button"
                        class="btn btn-primary btn-xs"
                        style="font-size:11px; padding:3px 8px;"
                        hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/branches"
                        hx-include="#{{ $branchRepoId }}, #{{ $branchBaseId }}, #{{ $branchNameId }}"
                        hx-target="#{{ $panelId }}"
                        hx-swap="outerHTML">
                    Create Remote Branch
                </button>
            </div>

            <div id="{{ $prApiBoxId }}" style="display:none; border:1px solid var(--main-border-color, #e5e7eb); border-radius:5px; padding:8px; margin-bottom:10px; font-size:12px; background:rgba(0,0,0,0.02);">
                <div style="margin-bottom:6px;">
                    <label for="{{ $prRepoId }}" style="font-size:11px; display:block; margin-bottom:2px;">Repository</label>
                    <select id="{{ $prRepoId }}" name="pr_repo" style="width:100%; font-size:12px; padding:4px 28px 4px 8px; margin:0; height:auto; background-position:right 8px center;"
                            onchange="var opt = this.options[this.selectedIndex]; if (opt && opt.dataset.base) { document.getElementById('{{ $prBaseId }}').value = opt.dataset.base; }">
                        @foreach ($projectRepos as $r)
                            <option value="{{ $r['repo_full_name'] }}" data-base="{{ $r['default_branch'] }}">{{ $r['repo_full_name'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="display:flex; gap:6px; margin-bottom:6px;">
                    <div style="flex:1; min-width:0;">
                        <label for="{{ $prHeadId }}" style="font-size:11px; display:block; margin-bottom:2px;">Head Branch (pushed)</label>
                        <input type="text" id="{{ $prHeadId }}" name="pr_head" value="{{ $activeHeadDefault }}" style="width:100%; font-size:12px; padding:3px 6px; margin:0;" />
                    </div>
                    <div style="flex:0 0 36%;">
                        <label for="{{ $prBaseId }}" style="font-size:11px; display:block; margin-bottom:2px;">Base Branch</label>
                        <input type="text" id="{{ $prBaseId }}" name="pr_base" value="{{ $defaultRepo['default_branch'] }}" style="width:100%; font-size:12px; padding:3px 6px; margin:0;" />
                    </div>
                </div>
                <div style="margin-bottom:6px;">
                    <label for="{{ $prTitleId }}" style="font-size:11px; display:block; margin-bottom:2px;">PR Title</label>
                    <input type="text" id="{{ $prTitleId }}" name="pr_title" value="{{ $defaultPrTitle ?? '' }}" style="width:100%; font-size:12px; padding:3px 6px; margin:0;" />
                </div>
                <div style="margin-bottom:6px;">
                    <label for="{{ $prBodyId }}" style="font-size:11px; display:block; margin-bottom:2px;">Description</label>
                    <textarea id="{{ $prBodyId }}" name="pr_body" rows="3" style="width:100%; font-size:11px; padding:4px 6px; margin:0;">{{ $defaultPrBody ?? '' }}</textarea>
                </div>
                <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="font-size:11px; margin:0; font-weight:normal;">
                        <input type="checkbox" id="{{ $prDraftId }}" name="pr_draft" value="1" /> Create as Draft
                    </label>
                    <button type="button"
                            class="btn btn-primary btn-xs"
                            style="font-size:11px; padding:3px 8px;"
                            hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs"
                            hx-include="#{{ $prRepoId }}, #{{ $prHeadId }}, #{{ $prBaseId }}, #{{ $prTitleId }}, #{{ $prBodyId }}, #{{ $prDraftId }}"
                            hx-target="#{{ $panelId }}"
                            hx-swap="outerHTML">
                        Create PR
                    </button>
                </div>
            </div>
        @endif

        <div style="margin-bottom:10px; padding:6px 8px; border-radius:4px; background:rgba(0,0,0,0.03); border:1px solid rgba(0,0,0,0.06); font-size:11px; max-width:100%; overflow:hidden;">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:8px; min-width:0;">
                <code style="flex:1; min-width:0; white-space:normal; overflow-wrap:anywhere; word-break:break-word; background:transparent; border:none; padding:0; color:#374151; font-size:11px; line-height:1.45;">{{ $gitCmd }}</code>
                <button type="button"
                        class="btn btn-xs btn-outline"
                        style="font-size:11px; padding:2px 8px; flex-shrink:0; white-space:nowrap;"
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
                    $mergeGuard = $pr['_merge_guard'] ?? ['allowed' => false, 'reason' => 'Unavailable'];
                    $canWrite = ! empty($pr['_can_write']);
                    $isOpenOrDraft = $pr['state'] === 'open' || $pr['state'] === 'draft';
                    $mergeSelectId = 'githubpr-merge-method-'.$ticketId.'-'.$pr['id'];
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

                        @if ($isOpenOrDraft)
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

                    @if ($isOpenOrDraft && $isOAuthConfigured)
                        <div style="display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:6px;">
                            @if ($mergeGuard['allowed'])
                                <select id="{{ $mergeSelectId }}" name="merge_method" style="font-size:11px; padding:4px 28px 4px 10px; margin:0; width:auto; min-width:88px; height:auto; line-height:1.3; background-position:right 8px center;">
                                    <option value="squash">Squash</option>
                                    <option value="merge">Merge</option>
                                    <option value="rebase">Rebase</option>
                                </select>
                                <button type="button"
                                        class="btn btn-xs btn-primary"
                                        style="font-size:11px; padding:2px 7px; background:#7c3aed; border-color:#7c3aed;"
                                        hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs/{{ $pr['id'] }}/merge"
                                        hx-include="#{{ $mergeSelectId }}"
                                        hx-confirm="Merge {{ $pr['repo_full_name'] }}#{{ $pr['pr_number'] }} using your GitHub account (@{{ $userGithub['github_login'] }})?"
                                        hx-target="#{{ $panelId }}"
                                        hx-swap="outerHTML">
                                    Merge PR
                                </button>
                            @else
                                <button type="button"
                                        class="btn btn-xs btn-outline"
                                        disabled="disabled"
                                        style="font-size:11px; padding:2px 7px; opacity:0.55; cursor:not-allowed;"
                                        title="{{ $mergeGuard['reason'] }}">
                                    Merge PR
                                </button>
                            @endif

                            @if ($canWrite)
                                <button type="button"
                                        class="btn btn-xs btn-outline"
                                        style="font-size:11px; padding:2px 6px;"
                                        hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs/{{ $pr['id'] }}/draft"
                                        hx-vals='{"draft": {{ $pr['state'] === 'draft' ? '0' : '1' }}}'
                                        hx-target="#{{ $panelId }}"
                                        hx-swap="outerHTML">
                                    {{ $pr['state'] === 'draft' ? 'Ready for Review' : 'Convert to Draft' }}
                                </button>

                                <button type="button"
                                        class="btn btn-xs btn-outline"
                                        style="font-size:11px; padding:2px 6px; color:#b91c1c;"
                                        hx-post="{{ $baseUrl }}/githubpr/tickets/{{ $ticketId }}/prs/{{ $pr['id'] }}/close"
                                        hx-confirm="Close {{ $pr['repo_full_name'] }}#{{ $pr['pr_number'] }} on GitHub?"
                                        hx-target="#{{ $panelId }}"
                                        hx-swap="outerHTML">
                                    Close PR
                                </button>
                            @endif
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
                                style="font-size:11px; padding:2px 6px; color:#6b7280;"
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
        <div style="display:flex; gap:6px; align-items:center; margin-bottom:8px;">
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

    @if ($isOAuthConfigured)
        <div style="font-size:11px; color:#6b7280; border-top:1px solid rgba(0,0,0,0.06); padding-top:6px;">
            @if ($userGithub !== null)
                Connected as <code>&#64;{{ $userGithub['github_login'] }}</code> &middot;
                <a href="{{ $baseUrl }}/users/editOwn#githubpr">Manage</a>
            @else
                <a href="{{ $baseUrl }}/users/editOwn#githubpr">Connect GitHub</a> to create remote branches or merge PRs.
            @endif
        </div>
    @endif
</div>
@endif
