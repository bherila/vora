@extends('layouts.admin')

@section('page')
  <div id="admin-media-stats"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/media-stats.tsx'])
@endpush
