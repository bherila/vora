@extends('layouts.app')

@push('head')
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">
@endpush

@section('content')
  <div id="share-view"></div>
@endsection

@push('scripts')
  @vite(['resources/js/share/view.tsx'])
@endpush
