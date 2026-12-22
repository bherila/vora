@extends('layouts.app')

@section('content')
  <div id="hidden-items"></div>
@endsection

@push('scripts')
  @vite(['resources/js/user/hidden-items.tsx'])
@endpush
