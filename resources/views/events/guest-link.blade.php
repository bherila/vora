@extends('layouts.app')

@section('content')
  <div id="guest-link"></div>
@endsection

@push('scripts')
  @vite(['resources/js/events/guest-link.tsx'])
@endpush
