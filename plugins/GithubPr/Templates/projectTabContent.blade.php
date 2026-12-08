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
        <div class="col-md-7">
            <h5 style="margin-bottom:10px;">Bound Repositories</h5>
            @if (count($boundRepos) > 0)
                <table class="table table-bordered" style="font-size:13px;">
                    <thead>
                        <tr>
                            <th>Repository</th>
                            <th>Default Branch</th>
                            <th>Role</th>
                            <th style="width:160px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($boundRepos as $repo)
                            <tr>
                                <td><code>{{ $repo['repo_full_name'] }}</code></td>
                                <td><code>{{ $repo['default_branch'] }}</code></td>
                                <td>
                                    @if ($repo['is_default'])
                                        <span class="label label-success">Default</span>
                                    @else
                                        <span class="label label-default">Secondary</span>
                                    @endif
                                </td>
                                <td>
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
                        @endforeach
                    </tbody>
                </table>
            @else
                <p style="color:#6b7280;">No GitHub repositories bound to this project yet.</p>
            @endif
        </div>

        <div class="col-md-5">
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
                    <input type="text" id="githubpr_repo_custom" name="repo_full_name_custom" class="form-control" placeholder="Hyakunousha/h-musubi" style="width:100%;" />
                </div>

                <div class="form-group" style="margin-bottom:10px;">
                    <label for="githubpr_default_branch">Default Base Branch</label>
                    <input type="text" id="githubpr_default_branch" name="default_branch" value="main" class="form-control" style="width:100%;" />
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
                                'on_merge' => 'When ALL Linked PRs Merged',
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
