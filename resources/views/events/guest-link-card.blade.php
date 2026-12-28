@php
  $__event = $initialData['guestLink']['event'];
  $__link = $initialData['guestLink']['link'];
  $__starts = $__event['starts_at'] === null ? null : \Carbon\CarbonImmutable::parse($__event['starts_at'])->setTimezone($__event['timezone']);
@endphp
<!DOCTYPE html>
<html lang="{{ \App\Support\Locales::htmlLang() }}">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $__event['name'] }}</title>
    {{-- Always black on white: it is printed, and cameras read it best. --}}
    @vite(['resources/css/app.css', 'resources/js/events/guest-link-card.ts'])
  </head>
  <body class="flex min-h-screen flex-col bg-white text-black">
    <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4 print:hidden">
      <a href="{{ route('events.guest-link', ['event' => $__event['ulid']], false) }}" class="underline underline-offset-4">{{ __('Back to guest link') }}</a>
      @if ($__link !== null)
        <button type="button" id="print-card" class="inline-flex min-h-11 items-center rounded-md bg-black px-4 font-medium text-white">{{ __('Print') }}</button>
      @endif
    </div>
    <main class="mx-auto flex w-full max-w-xl flex-1 flex-col items-center justify-center gap-10 px-6 py-10 text-center">
      <div class="space-y-3">
        <h1 class="text-5xl font-bold text-balance break-words text-black">{{ $__event['name'] }}</h1>
        @if ($__starts !== null)
          <p class="text-xl text-neutral-700">{{ $__starts->locale(app()->getLocale())->isoFormat('LL') }}</p>
        @endif
      </div>
      @if ($__link === null)
        <p class="text-xl">{{ __('This event has no guest link right now.') }}</p>
      @else
        <div id="qr-code" role="img" aria-label="{{ __('QR code for the guest link') }}" data-url="{{ $__link['url'] }}" class="aspect-square w-80 max-w-full"></div>
        <div class="space-y-3">
          <p class="text-2xl font-semibold text-black">{{ __('Scan to see and share photos') }}</p>
          <p class="text-base break-all text-neutral-700">{{ __('Or go to') }}<br>{{ preg_replace('#^https?://#', '', $__link['url']) }}</p>
        </div>
      @endif
    </main>
  </body>
</html>
