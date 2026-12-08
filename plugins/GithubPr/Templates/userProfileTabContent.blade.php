@php
    $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';
@endphp

<div id="githubpr">
    <div class="row">
        <div class="col-md-8">
            <x-global::elements.section-header icon="fa-brands fa-github">GitHub Account Connection</x-global::elements.section-header>

            <p style="color:#6b7280; margin-bottom:16px;">
                Connect your personal GitHub account to create remote branches, toggle Draft/Ready, merge, or close Pull Requests directly from Leantime tasks.
                All write actions run under <strong>your own GitHub permissions</strong> — GitHub repository roles and Branch Protection Rules are strictly enforced.
            </p>

            @if (! $isOAuthConfigured)
                <div class="alert alert-warning">
                    GitHub OAuth is not configured yet. Ask an administrator to set <code>GITHUB_PR_CLIENT_ID</code> and <code>GITHUB_PR_CLIENT_SECRET</code>.
                </div>
            @elseif ($connection !== null)
                <div style="border:1px solid var(--main-border-color, #e5e7eb); border-radius:6px; padding:14px; margin-bottom:14px; display:flex; align-items:center; justify-content:space-between; gap:12px;">
                    <div>
                        <div style="font-weight:600; font-size:14px;">
                            <i class="fa-brands fa-github" style="margin-right:4px;"></i>
                            Connected as <code>&#64;{{ $connection['github_login'] }}</code>
                        </div>
                        <div style="font-size:12px; color:#6b7280; margin-top:2px;">
                            Last updated: {{ $connection['updated_at'] }}
                        </div>
                    </div>
                    <form method="post" action="{{ $baseUrl }}/githubpr/oauth/disconnect" onsubmit="return confirm('Disconnect your GitHub account from Leantime?');" style="margin:0;">
                        <button type="submit" class="btn btn-danger btn-sm">Disconnect</button>
                    </form>
                </div>
            @else
                <a href="{{ $baseUrl }}/githubpr/oauth/connect" class="btn btn-primary">
                    <i class="fa-brands fa-github" style="margin-right:4px;"></i> Connect GitHub Account
                </a>
            @endif
        </div>
    </div>
</div>
