@extends('layouts.admin')

@section('page')
  <div id="admin-stories"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin/stories.tsx'])
@endpush
