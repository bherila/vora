{{-- Full screen on a TV or projector: no site header or footer, and always dark. --}}
<!DOCTYPE html>
<html class="dark" lang="{{ \App\Support\Locales::htmlLang() }}" data-accent="{{ app(\App\Support\SiteFeatures::class)->preference(\App\Enums\SitePreference::Accent) }}">
  <head>
    @viteReactRefresh
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Like layouts.appearance, for one theme: darkening extensions and browsers leave the photos alone. --}}
    <meta name="color-scheme" content="dark">
    <meta name="darkreader-lock">
    <title>{{ __('Slideshow') }} · {{ $event->name }}</title>
    <script id="initial-data" type="application/json" @cspNonce>{!! json_encode($initialData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @vite(['resources/css/app.css', ...\App\Support\Locales::scripts(), 'resources/js/events/slideshow.tsx'])
  </head>
  <body class="bg-black">
    <div id="event-slideshow"></div>
  </body>
</html>
