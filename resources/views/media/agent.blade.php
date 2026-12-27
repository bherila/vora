@extends('layouts.app')

@section('content')
<main class="mx-auto max-w-3xl space-y-6 px-4 py-8 text-foreground">
    <a class="text-sm underline" href="/upload">{{ __('Back to uploads') }}</a>
    @isset($changes)
        <h1 class="text-2xl font-semibold">{{ trans_choice('Review :count proposed change|Review :count proposed changes', count($changes)) }}</h1>
        <p>{{ __('Check every file and who will have access. Nothing changes until you confirm this entire list. Review requirements still apply.') }}</p>
        <ol class="space-y-4">
            @foreach($changes as $change)
                <li class="rounded-xl border bg-card p-4 [overflow-wrap:anywhere]">
                    <h2 class="font-semibold"><bdi>{{ $change['filename'] }}</bdi></h2>
                    @if($change['source_path'])<p class="whitespace-pre-wrap"><bdi>{{ $change['source_path'] }}</bdi></p>@endif
                    <p class="font-mono text-xs text-muted-foreground">{{ $change['file'] }}</p>
                    <dl class="mt-4 grid grid-cols-[4rem_1fr] gap-2 text-sm">
                        <dt class="font-semibold">{{ __('From') }}</dt><dd><bdi>{{ $change['from'] }}</bdi></dd>
                        <dt class="font-semibold">{{ __('To') }}</dt><dd><bdi>{{ $change['to'] }}</bdi>
                            @if($change['target'])<div class="font-mono text-xs text-muted-foreground">{{ $change['target'] }}</div>@endif
                        </dd>
                    </dl>
                </li>
            @endforeach
        </ol>
        <form method="post" action="{{ route('upload-agent.confirm', $id, false) }}" class="flex flex-wrap items-center gap-5">
            @csrf
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">{{ trans_choice('Confirm :count change|Confirm :count changes', count($changes)) }}</button>
            <a class="underline" href="/uploads/agent">{{ __('Leave without applying') }}</a>
        </form>
    @else
        <h1 class="text-2xl font-semibold">{{ __('Connect an agent') }}</h1>
        @isset($message)<p role="status" class="rounded-lg border p-4">{{ $message }}</p>@endisset
        @isset($connected)
            <p>{{ __('An upload connection can read metadata for your ready uploads, including private folder paths, filenames, capture times, destinations and privacy settings. It can list events and collections and propose changes.') }}</p>
            <p>{{ __('Use a trusted MCP client. Review and confirm changes here yourself. The agent cannot download files or approve changes.') }}</p>
            <div class="space-y-2 rounded-xl border bg-card p-4">
                <h2 class="font-semibold">{{ __('Streamable HTTP server URL') }}</h2>
                <code class="block break-all">{{ config('bherila-auth.oauth_server.resource') }}</code>
                @if(config('bherila-auth.upload_agent.enabled'))
                    <p>{{ __('Paste this URL into your client. Choose OAuth and approve access in your browser. The client can renew access automatically.') }}</p>
                    <a class="block underline" href="{{ rtrim(config('bherila-auth.oauth_server.issuer'), '/') }}/oauth/agents/connections">{{ __('Manage connected agents') }}</a>
                    <p class="text-sm">{{ __('Disconnecting stops renewal. Existing access lasts until the current token expires.') }}</p>
                @endif
            </div>
            <h2 class="font-semibold">{{ __('Code Mode · manual connections') }}</h2>
            <code class="block break-all">{{ url('/api/mcp/code') }}</code>
            <p>{{ __('Use search and execute in a JavaScript sandbox for your selected connection. Review proposals in this browser.') }}</p>
            @if($invitations ?? false)
                <p role="status">{{ __('Invitation access only. Use the Code Mode URL above.') }}</p>
            @endif
            @if($adminPhotos ?? false)
                <p role="status">{{ __('Admin photo access is active for this connection.') }}</p>
            @endif
            <h2 class="font-semibold">{{ __('Manual connection · 30 minutes') }}</h2>
            @isset($token)
                <div class="space-y-3 rounded-xl border bg-card p-4">
                    <label for="agent-token" class="block">{{ __('Bearer token · shown once') }}</label>
                    <input id="agent-token" class="w-full rounded border bg-background p-2 font-mono" readonly value="{{ $token }}">
                    <p class="text-sm">{{ __('Copy it into the client’s private token field. Keep it out of chats and shared configuration.') }}</p>
                </div>
            @endisset
            @if($connected)
                <form method="post" action="/uploads/agent/revoke">@csrf
                    <button class="rounded-lg border px-4 py-3 font-semibold">{{ __('Revoke manual access') }}</button>
                </form>
            @else
                <form method="post" action="/uploads/agent/connect">@csrf
                    <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">{{ __('Create 30-minute connection') }}</button>
                </form>
                <form method="post" action="/uploads/agent/connect" class="space-y-3 rounded-xl border p-4">
                    @csrf
                    <h3 class="font-semibold">{{ __('Invitation access only') }}</h3>
                    <p>{{ __('Share your invite permissions, remaining balance and invitation status history.') }}
                        @if(auth()->user()->isAdmin()) {{ __('This includes all site invitation statuses and the referral tree by user ID.') }} @endif
                        {{ __('History excludes recipient addresses. Only share new addresses with a trusted agent. You must confirm any send, resend or revocation in this browser.') }}</p>
                    <button name="invitations" value="1" class="rounded-lg border px-4 py-3 font-semibold">{{ __('Create 30-minute invitation connection') }}</button>
                </form>
                @if(auth()->user()->isAdmin() && \App\Support\InstanceFeatures::enabled('events'))
                    <form method="post" action="/uploads/agent/connect" class="space-y-3 rounded-xl border p-4">
                        @csrf
                        <h3 class="font-semibold">{{ __('Admin photo access') }}</h3>
                        <p>{{ __('This also shares submitted Event photo metadata across uploaders, including pending photos, filenames, tags, uploader IDs and storage status. The agent can compare photos, check storage and propose edits. Only a signed-in administrator can confirm changes.') }}</p>
                        <button name="admin_photos" value="1" class="rounded-lg border px-4 py-3 font-semibold">{{ __('Create 30-minute admin connection') }}</button>
                    </form>
                @endif
            @endif
        @else
            <a class="block underline" href="/uploads/agent">{{ __('Manage agent access') }}</a>
        @endisset
    @endisset
</main>
@endsection
