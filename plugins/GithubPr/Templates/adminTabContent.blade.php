@php
    $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';
@endphp

<div id="githubpr">
    <div class="row">
        <div class="col-md-10">
            <x-global::elements.section-header icon="fa-brands fa-github">GitHub PR Integration Diagnostics</x-global::elements.section-header>

            <p style="color:#6b7280; margin-bottom:16px;">
                Credentials are managed via server environment variables (<code>.env</code>) and a read-only mounted GitHub App private key.
                Use this panel to verify your GitHub App setup and copy the required URLs into your Organization GitHub App settings.
            </p>

            <table class="table table-bordered" style="font-size:13px; margin-bottom:16px;">
                <tbody>
                    <tr>
                        <th style="width:260px;">GitHub App ID (<code>GITHUB_PR_APP_ID</code>)</th>
                        <td>
                            @if ($appId !== '')
                                <code>{{ $appId }}</code> <span class="label label-success">Configured</span>
                            @else
                                <span class="label label-danger">Missing</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Installation ID (<code>GITHUB_PR_INSTALLATION_ID</code>)</th>
                        <td>
                            @if ($installationId !== '')
                                <code>{{ $installationId }}</code> <span class="label label-success">Configured</span>
                            @else
                                <span class="label label-danger">Missing</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Private Key PEM (<code>GITHUB_PR_PRIVATE_KEY_PATH</code>)</th>
                        <td>
                            <code>{{ $privateKeyPath }}</code>
                            @if ($hasPrivateKey)
                                <span class="label label-success">Readable</span>
                            @else
                                <span class="label label-danger">Not readable / Missing</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Webhook Secret (<code>GITHUB_PR_WEBHOOK_SECRET</code>)</th>
                        <td>
                            @if ($isWebhookConfigured)
                                <span class="label label-success">Configured</span>
                            @else
                                <span class="label label-danger">Missing</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>User OAuth (<code>GITHUB_PR_CLIENT_ID</code> / <code>SECRET</code>)</th>
                        <td>
                            @if ($isOAuthConfigured)
                                <span class="label label-success">Configured</span>
                            @else
                                <span class="label label-warning">Not configured (in-page write actions disabled)</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Webhook URL (paste into GitHub App)</th>
                        <td><code>{{ $webhookUrl }}</code></td>
                    </tr>
                    <tr>
                        <th>User OAuth Callback URL (paste into GitHub App)</th>
                        <td><code>{{ $oauthCallbackUrl }}</code></td>
                    </tr>
                    <tr>
                        <th>System Comment User ID (<code>GITHUB_PR_SYSTEM_USER_ID</code>)</th>
                        <td><code>{{ $systemUserId }}</code></td>
                    </tr>
                </tbody>
            </table>

            <div style="margin-bottom:14px;">
                <button type="button"
                        class="btn btn-primary btn-sm"
                        hx-post="{{ $baseUrl }}/githubpr/admin/test-connection"
                        hx-target="#githubpr-admin-test-result"
                        hx-swap="innerHTML">
                    <i class="fa fa-plug"></i> Test GitHub App Connection
                </button>
            </div>

            <div id="githubpr-admin-test-result"></div>
        </div>
    </div>
</div>
