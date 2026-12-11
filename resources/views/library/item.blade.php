@extends('layouts.app')

@section('content')
  <div id="library-item"></div>
@endsection

@push('scripts')
  @vite(['resources/js/library/item-page.tsx'])
@endpush
