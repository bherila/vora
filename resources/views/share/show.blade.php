@extends('layouts.app')

@push('head')
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">
  @if ($preview !== null)
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $preview['title'] }}">
    <meta name="twitter:title" content="{{ $preview['title'] }}">
    <meta name="twitter:card" content="{{ $preview['image'] ? 'summary_large_image' : 'summary' }}">
    @if ($preview['image'])
      <meta property="og:image" content="{{ $preview['image'] }}">
      <meta property="og:image:type" content="image/jpeg">
      <meta name="twitter:image" content="{{ $preview['image'] }}">
    @endif
  @endif
@endpush

@section('content')
  <div id="share-view"></div>
@endsection

@push('scripts')
  @vite(['resources/js/share/view.tsx'])
@endpush
