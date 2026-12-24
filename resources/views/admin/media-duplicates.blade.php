@extends('layouts.admin')

@section('page')
  <div id="admin-media-duplicates"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/media-duplicates.tsx'])
@endpush
