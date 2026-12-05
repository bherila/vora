@extends('layouts.app')

@section('content')
  <div id="media-upload"></div>
@endsection

@push('scripts')
  @vite(['resources/js/media/upload-page.tsx'])
@endpush
