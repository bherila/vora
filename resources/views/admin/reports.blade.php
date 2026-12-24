@extends('layouts.admin')

@section('page')
  <div id="admin-reports"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/reports.tsx'])
@endpush
