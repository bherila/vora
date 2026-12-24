@extends('layouts.admin')

@section('page')
  <div id="admin-static-pages"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/static-pages.tsx'])
@endpush
