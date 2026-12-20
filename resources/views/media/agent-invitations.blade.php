@extends('layouts.app')

@section('content')
<main class="mx-auto max-w-3xl space-y-5 px-4 py-8 text-foreground">
    @isset($completed)
        <h1 class="text-2xl font-semibold">Invitation results</h1>
        <p>{{ $completed }} of {{ $count }} {{ $action === 'revoke' ? 'revocations confirmed' : 'emails accepted for delivery' }}.</p>
        @if($completed !== $count)
            <p role="alert">Processing stopped. An invitation may already exist. Check its status in Invites before requesting a new review for any remaining changes.</p>
        @endif
    @else
        <h1 class="text-2xl font-semibold">{{ ucfirst($action) }} {{ count($recipients) }} {{ Str::plural('invitation', count($recipients)) }}</h1>
        @if($action === 'revoke')
            <p>Revoking disables these invitation links. Existing accounts keep their access.</p>
        @else
            <p>The identity provider will email these people an invitation to join this site.</p>
            <p>{{ $action === 'resend' ? 'Each new link replaces the previous one.' : 'Each invitation may use one invite from your balance.' }}</p>
        @endif
        <ol class="divide-y rounded-lg border bg-card px-4">
            @foreach($recipients as $email)
                <li class="py-3 [overflow-wrap:anywhere]"><bdi>{{ $email }}</bdi></li>
            @endforeach
        </ol>
        <form method="post" action="{{ route('upload-agent.invitations.apply', $id, false) }}">
            @csrf
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">{{ $action === 'revoke' ? 'Revoke invitations' : ($action === 'resend' ? 'Resend invitations' : 'Send invitations') }}</button>
        </form>
    @endisset
    <a class="inline-block underline" href="/invitations">Back to Invites</a>
</main>
@endsection
