@extends('layouts.app')

@section('content')
<main class="mx-auto max-w-3xl space-y-5 px-4 py-8 text-foreground">
    @isset($completed)
        <h1 class="text-2xl font-semibold">{{ __('Invitation results') }}</h1>
        <p>{{ $action === 'revoke' ? __(':completed of :total revocations confirmed.', ['completed' => $completed, 'total' => $count]) : __(':completed of :total emails accepted for delivery.', ['completed' => $completed, 'total' => $count]) }}</p>
        @if($completed !== $count)
            <p role="alert">{{ __('Processing stopped. An invitation may already exist. Check its status in Invites before requesting a new review for any remaining changes.') }}</p>
        @endif
    @else
        <h1 class="text-2xl font-semibold">{{ match ($action) {
            'revoke' => trans_choice('Revoke :count invitation|Revoke :count invitations', count($recipients)),
            'resend' => trans_choice('Resend :count invitation|Resend :count invitations', count($recipients)),
            default => trans_choice('Send :count invitation|Send :count invitations', count($recipients)),
        } }}</h1>
        @if($action === 'revoke')
            <p>{{ __('Revoking disables these invitation links. Existing accounts keep their access.') }}</p>
        @else
            <p>{{ __('The identity provider will email these people an invitation to join this site.') }}</p>
            <p>{{ $action === 'resend' ? __('Each new link replaces the previous one.') : __('Each invitation may use one invite from your balance.') }}</p>
        @endif
        <ol class="divide-y rounded-lg border bg-card px-4">
            @foreach($recipients as $email)
                <li class="py-3 [overflow-wrap:anywhere]"><bdi>{{ $email }}</bdi></li>
            @endforeach
        </ol>
        <form method="post" action="{{ route('upload-agent.invitations.apply', $id, false) }}">
            @csrf
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            <button class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground">{{ $action === 'revoke' ? __('Revoke invitations') : ($action === 'resend' ? __('Resend invitations') : __('Send invitations')) }}</button>
        </form>
    @endisset
    <a class="inline-block underline" href="/invitations">{{ __('Back to Invites') }}</a>
</main>
@endsection
