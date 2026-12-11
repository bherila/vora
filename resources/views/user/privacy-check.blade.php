@extends('layouts.app')

@section('content')
  <div id="privacy-check"></div>
@endsection

@push('scripts')
  @vite(['resources/js/user/privacy-check.tsx'])
@endpush
