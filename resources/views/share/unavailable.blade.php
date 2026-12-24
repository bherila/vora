@extends('layouts.app')

@push('head')
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">
@endpush

@section('content')
  <div class="flex min-h-[60vh] items-center justify-center px-4" data-test="share-unavailable">
    <div class="max-w-md space-y-4 text-center">
      <h1 class="text-2xl font-semibold">{{ __('This link is not available') }}</h1>
      <p class="text-muted-foreground">
        {{ __('It may have expired or been turned off, or the item is no longer shared.') }}
        @if (! $signedIn)
          {{ __('If you have an account that can see it, sign in to open it.') }}
        @endif
      </p>
      @if (! $signedIn)
        <a href="{{ route('login') }}" class="inline-block rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:bg-primary/90">{{ __('Log in') }}</a>
      @else
        <a href="{{ route('home') }}" class="inline-block rounded-md border px-4 py-2 text-sm font-medium hover:bg-muted">{{ __('Go home') }}</a>
      @endif
    </div>
  </div>
@endsection
