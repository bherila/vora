@extends('layouts.app')

@section('content')
  <div id="your-media"></div>
@endsection

@push('scripts')
  @vite(['resources/js/user/your-media.tsx'])
@endpush
