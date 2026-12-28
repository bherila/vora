@extends('layouts.app')

@section('content')
  <div id="event-guests"></div>
@endsection

@push('scripts')
  @vite(['resources/js/events/guests.tsx'])
@endpush
