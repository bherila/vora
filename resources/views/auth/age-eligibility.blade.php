@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-3xl space-y-4">
    <h1 class="text-2xl font-semibold">{{ __('Account age requirements') }}</h1>
    @if ($needsBirthDate)
      {{-- Accounts created through provider sign-in never saw the registration form. --}}
      @if ($policy['minimum_age'] !== null)
        <p>{{ __('This site requires account holders to be at least :age years old.', ['age' => $policy['minimum_age']]) }}</p>
      @endif
      <p>{{ __('Enter your birth date. You can only enter it once; contact an administrator if it needs correcting later.') }}</p>
      <form method="POST" action="{{ route('age.birth-date') }}" class="space-y-3">
        @csrf
        <div class="grid max-w-xs gap-1">
          <label for="birth_date" class="text-sm font-medium">{{ __('Birth date') }}</label>
          <input id="birth_date" name="birth_date" type="date" required max="{{ $policy['latest_birth_date'] }}"
            value="{{ old('birth_date') }}" autocomplete="bday" aria-describedby="birth_date_error"
            class="h-10 rounded-md border border-input bg-background px-3 text-sm">
          @error('birth_date')
            <p id="birth_date_error" role="alert" class="text-sm text-destructive">{{ $message }}</p>
          @enderror
        </div>
        <button type="submit"
          class="inline-flex h-10 items-center justify-center rounded-md bg-primary px-5 text-sm font-medium text-primary-foreground hover:bg-primary/90">
          {{ __('Continue') }}
        </button>
      </form>
    @endif
    @if ($reason === 'minimum_age' && ! $needsBirthDate)
      <p>{{ __('This site requires account holders to be at least :age years old.', ['age' => $policy['minimum_age']]) }} {{ __('Your recorded birth date does not yet meet that requirement, or is missing.') }}</p>
    @elseif ($reason !== 'minimum_age')
      <p>{{ __('An administrator must confirm your age before you can access shared content. Contact the organizer to arrange confirmation. Do not upload identity documents here.') }}</p>
    @endif
    <p>{{ __('You can still manage, export, deactivate or delete your account in Settings. Contact an administrator if your recorded birth date is incorrect.') }}</p>
    <div class="flex flex-wrap gap-4">
      <a href="{{ route('age.eligibility') }}" class="underline">{{ __('Check again and continue') }}</a>
      <a href="{{ route('user.settings') }}" class="underline">{{ __('Account settings') }}</a>
    </div>
    <form action="{{ route('logout') }}" method="POST">@csrf<button type="submit" class="underline">{{ __('Log out') }}</button></form>
  </div>
@endsection
