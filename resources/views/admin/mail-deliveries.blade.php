@extends('layouts.admin')

@section('page')
  <div id="admin-mail-deliveries"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/mail-deliveries.tsx'])
@endpush
