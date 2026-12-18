@php
    $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';
    $defaultBinding = $boundRepos[0] ?? null;
    $branchTemplate = (string) ($defaultBinding['branch_template'] ?? '{type}/lt-{id}-{slug}');
    $autoConfig = is_array($defaultBinding['auto_status_config'] ?? null) ? $defaultBinding['auto_status_config'] : [];
    $autoEnabled = ! empty($autoConfig['enabled']);
    $postComments = ! empty($autoConfig['post_comments']);
@endphp

<div id="githubpr">
    <div class="row">
        <div class="col-md-12">
            <h4 class="widgettitle title-light"><span class="fa-brands fa-github"></span> GitHub Repositories &amp; PR Automation</h4>
        </div>
    </div>

    @if (! $isAppConfigured)
        <div class="alert alert-warning" style="margin-bottom:16px;">
            <strong>GitHub App not configured:</strong> Set <code>GITHUB_PR_APP_ID</code>, <code>GITHUB_PR_INSTALLATION_ID</code>,
            <code>GITHUB_PR_WEBHOOK_SECRET</code>, and mount the private key at <code>GITHUB_PR_PRIVATE_KEY_PATH</code> in your environment.
            You can still bind repositories manually below for one-click PR links.
        </div>
    @endif

    <div class="row" style="margin-bottom:24px;">
        <div class="col-md-8">
            <h5 style="margin-bottom:10px;">Bound Repositories</h5>
            @if (count($boundRepos) > 0)
                <p style="font-size:12px; color:#6b7280; margin-bottom:10px;">
                    For multi-repo projects (e.g. separate Backend &amp; Frontend repos under one project/milestone), set a short <strong>Label</strong>
                    and optional <strong>Auto-Match Keywords</strong> so tasks tagged or titled <code>[Frontend]</code> / <code>[Backend]</code> automatically target the right repository.
                </p>
                <table class="table table-bordered" style="font-size:13px;">
                    <thead>
                        <tr>
                            <th>Repository</th>
                            <th>Label</th>
                            <th>Base Branch</th>
                            <th>Auto-Match Keywords</th>
                            <th>Role</th>
                            <th style="width:190px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($boundRepos as $repo)
                            @php
                                $editRowId = 'githubpr-edit-repo-'.$repo['id'];
                                $displayLabel = (string) ($repo['display_label'] ?? '');
                            @endphp
                            <tr>
                                <td><code>{{ $repo['repo_full_name'] }}</code></td>
                                <td>
                                    @if (! empty($repo['repo_label']))
                                        <span class="label label-info">{{ $repo['repo_label'] }}</span>
                                    @else
                                        <span style="color:#6b7280;">{{ $displayLabel }}</span>
                                    @endif
                                </td>
                                <td><code>{{ $repo['default_branch'] }}</code></td>
                                <td>
                                    @if (! empty($repo['match_tags']))
                                        <code style="font-size:11px;">{{ $repo['match_tags'] }}</code>
                                    @else
                                        <span style="color:#9ca3af; font-size:12px;">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($repo['is_default'])
                                        <span class="label label-success">Default</span>
                                    @else
                                        <span class="label label-default">Secondary</span>
                                    @endif
                                </td>
                                <td>
                                    <button type="button"
                                            class="btn btn-xs btn-outline"
                                            onclick="var row = document.getElementById('{{ $editRowId }}'); if (row) { row.style.display = row.style.display === 'none' ? 'table-row' : 'none'; }">
                                        Edit
                                    </button>
                                    @if (! $repo['is_default'])
                                        <form method="post" action="{{ $baseUrl }}/githubpr/project/{{ $projectId }}/repos/{{ $repo['id'] }}/default" style="display:inline;">
                                            <button type="submit" class="btn btn-xs btn-outline">Set Default</button>
                                        </form>
                                    @endif
                                    <form method="post" action="{{ $baseUrl }}/githubpr/project/{{ $projectId }}/repos/{{ $repo['id'] }}/delete" style="display:inline;" onsubmit="return confirm('Unbind {{ $repo['repo_full_name'] }} from this project?');">
                                        <button type="submit" class="btn btn-xs btn-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                            <tr id="{{ $editRowId }}" style="display:none; background:rgba(0,0,0,0.02);">
                                <td colspan="6" style="padding:10px 12px;">
                                    <form method="post" action="{{ $baseUrl }}/githubpr/project/{{ $projectId }}/repos/{{ $repo['id'] }}/update" style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin:0;">
                                        <div style="flex:1 1 130px; min-width:120px;">
                                            <label style="font-size:11px; display:block; margin-bottom:2px;">Short Label</label>
                                            <input type="text" name="repo_label" value="{{ $repo['repo_label'] ?? '' }}" maxlength="50" placeholder="e.g. Backend / Frontend" class="form-control" style="width:100%; font-size:12px; padding:4px 6px; margin:0; height:auto;" />
                                        </div>
                                        <div style="flex:1 1 120px; min-width:110px;">
                                            <label style="font-size:11px; display:block; margin-bottom:2px;">Base Branch</label>
                                            <input type="text" name="default_branch" value="{{ $repo['default_branch'] }}" maxlength="100" placeholder="main" class="form-control" style="width:100%; font-size:12px; padding:4px 6px; margin:0; height:auto;" />
                                        </div>
                                        <div style="flex:2 1 220px; min-width:180px;">
                                            <label style="font-size:11px; display:block; margin-bottom:2px;">Auto-Match Keywords (comma-separated)</label>
                                            <input type="text" name="match_tags" value="{{ $repo['match_tags'] ?? '' }}" maxlength="255" placeholder="e.g. frontend,app,ios,android" class="form-control" style="width:100%; font-size:12px; padding:4px 6px; margin:0; height:auto;" />
                                        </div>
                                        <div style="flex:0 0 auto; display:flex; gap:6px;">
                                            <button type="submit" class="btn btn-primary btn-xs" style="padding:5px 10px;">Save</button>
                                            <button type="button" class="btn btn-outline btn-xs" style="padding:5px 10px;" onclick="document.getElementById('{{ $editRowId }}').style.display='none';">Cancel</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @else
                <p style="color:#6b7280;">No GitHub repositories bound to this project yet.</p>
            @endif
        </div>

        <div class="col-md-4">
            <h5 style="margin-bottom:10px;">Bind Repository</h5>
            <form method="post" action="{{ $baseUrl }}/githubpr/project/{{ $projectId }}/repos" style="border:1px solid var(--main-border-color, #e5e7eb); border-radius:6px; padding:12px;">
                @if (count($availableRepos) > 0)
                    <div class="form-group" style="margin-bottom:10px;">
                        <label for="githubpr_repo_select">Select from GitHub App</label>
                        <select id="githubpr_repo_select" name="repo_full_name" class="form-control" style="width:100%;" onchange="var opt = this.options[this.selectedIndex]; if (opt && opt.dataset.branch) { document.getElementById('githubpr_default_branch').value = opt.dataset.branch; }">
                            <option value="">-- Choose repository --</option>
                            @foreach ($availableRepos as $avail)
                                <option value="{{ $avail['full_name'] }}" data-branch="{{ $avail['default_branch'] }}">
                                    {{ $avail['full_name'] }} ({{ $avail['default_branch'] }}){{ $avail['private'] ? ' [private]' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="form-group" style="margin-bottom:10px;">
                    <label for="githubpr_repo_custom">Or enter <code>owner/repo</code> manually</label>
                    <input type="text" id="githubpr_repo_custom" name="repo_full_name_custom" class="form-control" placeholder="Hyakunousha/CRM_APP_HK" style="width:100%;" />
                </div>

                <div class="form-group" style="margin-bottom:10px;">
                    <label for="githubpr_default_branch">Default Base Branch</label>
                    <input type="text" id="githubpr_default_branch" name="default_branch" value="main" class="form-control" style="width:100%;" />
                </div>

                <div class="form-group" style="margin-bottom:10px;">
                    <label for="githubpr_repo_label">Short Label / Role <small style="color:#6b7280;">(optional)</small></label>
                    <input type="text" id="githubpr_repo_label" name="repo_label" maxlength="50" class="form-control" placeholder="e.g. Backend, Frontend, App, POS" style="width:100%;" />
                </div>

                <div class="form-group" style="margin-bottom:10px;">
                    <label for="githubpr_match_tags">Auto-Match Keywords <small style="color:#6b7280;">(optional)</small></label>
                    <input type="text" id="githubpr_match_tags" name="match_tags" maxlength="255" class="form-control" placeholder="e.g. frontend,app,ios,android" style="width:100%;" />
                    <small style="color:#6b7280; display:block;">Matches ticket tags &amp; headline prefixes like <code>[Frontend]</code>.</small>
                </div>

                <div class="form-group" style="margin-bottom:12px;">
                    <label style="font-weight:normal;">
                        <input type="checkbox" name="is_default" value="1" {{ count($boundRepos) === 0 ? 'checked' : '' }} />
                        Set as default repository for this project
                    </label>
                </div>

                <button type="submit" class="btn btn-primary btn-sm">Bind Repository</button>
            </form>
        </div>
    </div>

    @if (count($boundRepos) > 0)
        <div class="row">
            <div class="col-md-8">
                <h5 style="margin-bottom:10px;">Branch Naming &amp; Status Automation</h5>
                <form method="post" action="{{ $baseUrl }}/githubpr/project/{{ $projectId }}/automation" style="border:1px solid var(--main-border-color, #e5e7eb); border-radius:6px; padding:14px;">
                    <div class="form-group" style="margin-bottom:12px;">
                        <label for="githubpr_branch_template">Branch Name Template</label>
                        <input type="text" id="githubpr_branch_template" name="branch_template" value="{{ $branchTemplate }}" class="form-control" style="width:100%; max-width:360px;" />
                        <small style="color:#6b7280; display:block;">Placeholders: <code>{type}</code> (<code>fix</code> / <code>feat</code> / <code>task</code>), <code>{id}</code>, <code>{slug}</code>. Example: <code>fix/lt-88-fix-shop-modal</code></small>
                    </div>

                    <div class="form-group" style="margin-bottom:12px;">
                        <label style="font-weight:600;">
                            <input type="checkbox" name="auto_enabled" value="1" {{ $autoEnabled ? 'checked' : '' }} />
                            Enable automatic task status transitions on PR webhook events
                        </label>
                    </div>

                    <div class="row" style="margin-bottom:10px;">
                        @php
                            $triggers = [
                                'on_open' => 'When Draft PR Opened',
                                'on_review' => 'When PR Opened / Ready for Review',
                                'on_changes' => 'When Changes Requested',
                                'on_merge' => 'When All Active Linked PRs Merged',
                            ];
                        @endphp
                        @foreach ($triggers as $field => $label)
                            @php
                                $selected = array_key_exists($field, $autoConfig) && $autoConfig[$field] !== null ? (string) $autoConfig[$field] : '';
                            @endphp
                            <div class="col-md-6" style="margin-bottom:10px;">
                                <label for="githubpr_{{ $field }}">{{ $label }}</label>
                                <select id="githubpr_{{ $field }}" name="{{ $field }}" class="form-control" style="width:100%;">
                                    <option value="">-- Do not change status --</option>
                                    @foreach ($statusLabels as $statusId => $statusInfo)
                                        @if ((int) $statusId !== -1)
                                            <option value="{{ $statusId }}" {{ $selected === (string) $statusId ? 'selected' : '' }}>
                                                {{ is_array($statusInfo) ? ($statusInfo['name'] ?? $statusId) : $statusInfo }}
                                            </option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>

                    <div class="form-group" style="margin-bottom:14px;">
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="post_comments" value="1" {{ $postComments ? 'checked' : '' }} />
                            Post brief activity comments on the task when PRs are opened or merged
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm">Save Automation Rules</button>
                </form>
            </div>
        </div>
    @endif
</div>
