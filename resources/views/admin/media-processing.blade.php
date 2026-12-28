@extends('layouts.admin')

@section('page')
  <div id="admin-media-processing"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/media-processing.tsx'])
@endpush
