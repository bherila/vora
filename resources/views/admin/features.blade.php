@extends('layouts.app')

@section('content')
  <div id="admin-features"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/features.tsx'])
@endpush
