@extends('layouts.app')

@section('content')
  <div id="profile-edit"></div>
@endsection

@push('scripts')
  @vite(['resources/js/user/profile-edit.tsx'])
@endpush
