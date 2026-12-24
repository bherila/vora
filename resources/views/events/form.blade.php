@extends('layouts.admin')

@section('page')
  <div id="event-form"></div>
@endsection

@push('scripts')
  @vite(['resources/js/events/form-page.tsx'])
@endpush
