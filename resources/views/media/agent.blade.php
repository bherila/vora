@extends('layouts.app')

@section('content')
<main class="mx-auto max-w-3xl space-y-6 px-4 py-8 text-foreground">
    <a class="text-sm underline" href="/upload">Back to uploads</a>
    @isset($changes)
        <h1 class="text-2xl font-semibold">Review {{ count($changes) }} proposed {{ Str::plural('change', count($changes)) }}</h1>
        <p>Check every file and who will have access. Nothing changes until you confirm this entire list. Review requirements still apply.</p>
        <ol class="space-y-4">
            @foreach($changes as $change)
                <li class="rounded-xl border bg-card p-4 [overflow-wrap:anywhere]">
                    <h2 class="font-semibold"><bdi>{{ $change['filename'] }}</bdi></h2>
                    @if($change['source_path'])<p class="whitespace-pre-wrap"><bdi>{{ $change['source_path'] }}</bdi></p>@endif
                    <p class="font-mono text-xs text-muted-foreground">{{ $change['file'] }}</p>
                    <dl class="mt-4 grid grid-cols-[4rem_1fr] gap-2 text-sm">
                        <dt class="font-semibold">From</dt><dd><bdi>{{ $change['from'] }}</bdi></dd>
                        <dt class="font-semibold">To</dt><dd><bdi>{{ $change['to'] }}</bdi>
                            @if($change['target'])<div class="font-mono text-xs text-muted-foreground">{{ $change['target'] }}</div>@endif
                        </dd>
                    </dl>
                </li>
            @endforeach
        </ol>
        <form method="post" action="{{ route('upload-agent.confirm', $id, false) }}" class="flex flex-wrap items-center gap-5">
            @csrf
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">Confirm {{ count($changes) }} {{ Str::plural('change', count($changes)) }}</button>
            <a class="underline" href="/uploads/agent">Leave without applying</a>
        </form>
    @else
        <h1 class="text-2xl font-semibold">Organize uploads with an agent</h1>
        @isset($message)<p role="status" class="rounded-lg border p-4">{{ $message }}</p>@endisset
        @isset($connected)
            <p>For 30 minutes, a connected agent can read metadata for your ready uploads, including private folder paths, filenames, capture times, destinations and privacy settings. It can list events and collections and propose changes.</p>
            <p>Use a trusted MCP client. Review and confirm changes here yourself. The agent cannot download files or approve changes.</p>
            @isset($token)
                <div class="space-y-3 rounded-xl border bg-card p-4">
                    <h2 class="font-semibold">Connect with Streamable HTTP</h2>
                    <p>Server URL</p>
                    <code class="block break-all">{{ rtrim(config('app.url'), '/') }}/api/mcp/uploads</code>
                    <label for="agent-token" class="block">Bearer token · shown once</label>
                    <input id="agent-token" class="w-full rounded border bg-background p-2 font-mono" readonly value="{{ $token }}">
                    <p class="text-sm">Copy it into the client’s private token field. Keep it out of chats and shared configuration.</p>
                </div>
            @endisset
            @if($connected)
                <form method="post" action="/uploads/agent/revoke">@csrf
                    <button class="rounded-lg border px-4 py-3 font-semibold">Revoke agent access</button>
                </form>
            @else
                <form method="post" action="/uploads/agent/connect">@csrf
                    <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">Create 30-minute connection</button>
                </form>
            @endif
        @else
            <a class="block underline" href="/uploads/agent">Manage agent access</a>
        @endisset
    @endisset
</main>
@endsection
