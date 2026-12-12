@extends('layouts.app')

@section('content')
  <div id="event-form"></div>
@endsection

@push('scripts')
  @vite(['resources/js/events/form-page.tsx'])
@endpush
