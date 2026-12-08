<div class="alert {{ $ok ? 'alert-success' : 'alert-danger' }}" style="font-size:13px;">
    <strong>{{ $ok ? 'OK:' : 'Error:' }}</strong> {{ $message }}
    @if ($ok && count($repos) > 0)
        <div style="margin-top:8px;">
            <strong>Accessible repositories:</strong>
            <ul style="margin:6px 0 0 18px; padding:0;">
                @foreach ($repos as $r)
                    <li>
                        <code>{{ $r['full_name'] }}</code>
                        (default: <code>{{ $r['default_branch'] }}</code>{{ $r['private'] ? ', private' : '' }})
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
