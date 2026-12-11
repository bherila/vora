@extends('layouts.app')

@section('content')
  <div id="admin-media-thumbnails"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/media-thumbnails.tsx'])
@endpush
