{{--
    Every admin page: the site's own header, then the shared sidebar beside the
    page, or a menu bar above it on phones and tablets. A page yields `page`.
--}}
@extends('layouts.app')

{{-- Before the page's own scripts, which read it as they load. --}}
@prepend('head')
  @vite(\App\Support\Locales::scripts('admin/'))
@endprepend

@php
  // Counted once per page: /admin passes both, since it shows them itself, and
  // layouts.app reads the counts for the Admin link's total. Null when counting failed.
  if (! array_key_exists('queueCounts', get_defined_vars())) {
    $queueCounts = app(\App\Services\Admin\AdminWorkQueue::class)->countsOrNull(auth()->user());
  }
  $adminSections ??= app(\App\Services\Admin\AdminMenu::class)->sections(request(), $queueCounts);
@endphp

@section('main-class', 'flex flex-col')

{{-- Past the sidebar too. --}}
@section('skip-to', '#ui-content')

@section('content')
  <x-ui::shell class="flex-1" :label="__('Admin')" :menu-label="__('Admin menu')" :count-label="__('waiting for review')" :sections="$adminSections">
    <div class="px-4 py-6 sm:px-6 lg:px-8">
      @yield('page')
    </div>
  </x-ui::shell>
@endsection
