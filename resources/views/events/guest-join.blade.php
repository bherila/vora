@extends('layouts.app')

@push('head')
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">
@endpush

@section('content')
  <div class="mx-auto flex min-h-[60vh] w-full max-w-md flex-col justify-center gap-5" data-test="guest-join">
    @if ($event === null)
      <h1 class="text-2xl font-semibold">{{ __('This guest link is over') }}</h1>
      <p class="text-muted-foreground">{{ __('It was turned off, has expired, or every place is taken. Ask the organizer for a new link.') }}</p>
    @else
      <div class="space-y-2">
        <p class="font-semibold text-primary">{{ __('You’re invited') }}</p>
        <h1 class="text-4xl font-semibold text-balance break-words">{{ $event->name }}</h1>
        @if ($event->starts_at !== null)
          <p class="text-lg text-muted-foreground">{{ $event->starts_at->setTimezone($event->timezone)->locale(app()->getLocale())->isoFormat('LL') }}</p>
        @endif
      </div>
      <p class="text-lg text-muted-foreground">{{ __('See everyone’s photos and videos from the day, and add your own.') }}</p>
      @if ($failed)
        <p role="alert" class="text-sm text-destructive">{{ __('Joining didn’t work just now. Please try again in a moment.') }}</p>
      @endif
      @if ($signedIn)
        <form method="POST" action="{{ $joinUrl }}">
          @csrf
          <button type="submit" class="flex min-h-12 w-full items-center justify-center rounded-md bg-primary px-4 text-lg font-semibold text-primary-foreground hover:bg-primary/90">{{ __('Join this event') }}</button>
        </form>
      @else
        <a href="{{ $providerUrl }}" rel="noreferrer" class="flex min-h-12 w-full items-center justify-center rounded-md bg-primary px-4 text-lg font-semibold text-primary-foreground hover:bg-primary/90">{{ __('Join this event') }}</a>
      @endif
    @endif
    @if ($signedIn)
      @if ($event === null)
        <p><a href="{{ route('home') }}" class="underline underline-offset-4">{{ __('Go home') }}</a></p>
      @endif
    @else
      <p class="text-muted-foreground">{{ __('Already have an account?') }} <a href="{{ route('login') }}" class="font-medium text-foreground underline underline-offset-4">{{ __('Log in') }}</a></p>
    @endif
  </div>
@endsection
