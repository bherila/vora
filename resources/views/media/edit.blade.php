@extends('layouts.app')

@section('content')
  <div id="media-edit"></div>
@endsection

@push('scripts')
  @vite(['resources/js/media/edit.tsx'])
@endpush
