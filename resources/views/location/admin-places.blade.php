@extends('layouts.admin')

@section('page')
  <div id="admin-places"></div>
@endsection

@push('scripts')
  @vite(['resources/js/location/admin-places.tsx'])
@endpush
