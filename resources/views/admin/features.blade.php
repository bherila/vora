@extends('layouts.admin')

@section('page')
  <div id="admin-features"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/features.tsx'])
@endpush
