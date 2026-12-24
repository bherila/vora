@extends('layouts.admin')

@section('page')
  <div id="admin-invites"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/invites.tsx'])
@endpush
