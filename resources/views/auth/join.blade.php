@extends('layouts.app')

@push('head')
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">
@endpush

@section('content')
  <div class="flex min-h-[60vh] items-center justify-center px-4">
    <div class="max-w-md space-y-4 text-center" data-test="join">
      @if ($providerUrl === null)
        <h1 class="text-2xl font-semibold">This invitation is over</h1>
        <p class="text-muted-foreground">It was already used, cancelled, or has expired. Ask the person who sent it for a new one.</p>
      @else
        <h1 class="text-2xl font-semibold">{{ $inviter }} invited you to {{ config('app.name') }}</h1>
        @if ($signedIn)
          <p class="text-muted-foreground">You already have an account here, so you don't need this link. It still works for someone else.</p>
        @else
          <p class="text-muted-foreground">You'll give your email address and set up your sign-in next. The link works for one person, until {{ $expiresAt->isoFormat('MMMM D') }}.</p>
          <a href="{{ $providerUrl }}" rel="noreferrer" class="inline-block rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:bg-primary/90">Join {{ config('app.name') }}</a>
        @endif
      @endif
      @if ($signedIn)
        <p><a href="{{ route('home') }}" class="inline-block rounded-md border px-4 py-2 text-sm font-medium hover:bg-muted">Go home</a></p>
      @else
        <p class="text-sm text-muted-foreground">Already have an account? <a href="{{ route('login') }}" class="underline underline-offset-4">Log in</a></p>
      @endif
    </div>
  </div>
@endsection
