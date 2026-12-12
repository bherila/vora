@extends('layouts.app')

@section('content')
  <div id="persona-followers"></div>
@endsection

@push('scripts')
  @vite(['resources/js/user/persona-followers.tsx'])
@endpush
