@extends('layouts.admin')

@section('page')
  @php
    $home = route('admin.home', [], false);
    $total = array_sum($queueCounts ?? []);
  @endphp
  <div class="max-w-3xl space-y-6">
    <x-ui::page-header :title="__('Work queue')" :description="$queueCounts === null || $total === 0 ? null : trans_choice(':count thing is waiting for you|:count things are waiting for you', $total, ['count' => \App\Support\Locales::number($total)])">
      @if ($queueCounts !== null)
        <x-slot:actions>
          <a href="{{ $home }}" class="inline-flex min-h-9 items-center gap-2 rounded-lg bg-ui-tint px-3 text-sm font-medium text-ui-tint-fg hover:no-underline"><x-ui::icon name="refresh-cw" class="size-4" />{{ __('Refresh') }}</a>
        </x-slot:actions>
      @endif
    </x-ui::page-header>
    @if ($queueCounts === null)
      <p role="alert" class="rounded-xl bg-ui-alert-tint p-4 text-ui-alert">
        {{ __('Couldn’t load the work queue.') }}
        <a href="{{ $home }}" class="font-medium text-ui-alert underline underline-offset-4">{{ __('Try again') }}</a>
      </p>
    @else
      @php
        // What each queue is called, how its row explains it, its icon, and a
        // link that opens exactly the list its count is taken from.
        $queues = [
          'reports' => [__('Abuse reports'), __('Open abuse reports'), __('Someone reported a person or something they shared'), 'flag', route('admin.reports', ['status' => 'open'], false)],
          'users' => [__('Accounts'), __('Accounts awaiting approval'), __('New people who can’t use the site yet'), 'user-check', route('admin.users', ['status' => 'pending'], false)],
          'appeals' => [__('Appeals'), __('Appeals to answer'), __('A suspended or restricted person asked for another look'), 'mail', route('admin.users', ['status' => 'appeals'], false)],
          'media' => [__('Media'), __('Media ready for review'), isset($queueCounts['events']) ? __('New photos and videos, apart from Event uploads') : __('New photos and videos'), 'image', route('admin.media', ['status' => 'pending'] + (isset($queueCounts['events']) ? ['events' => 'hide'] : []), false)],
          'media_requested' => [__('Hidden media'), __('Review requests for hidden media'), __('An owner asked for another look at something an admin hid'), 'eye-off', route('admin.media', ['status' => 'requested'], false)],
          'processing' => [__('Media processing'), __('Uploads that are stuck'), __('Videos and photos that won’t become viewable by themselves'), 'images', route('admin.media-processing', [], false)],
          'events' => [__('Event uploads'), __('Event uploads awaiting review'), __('New photos and videos added to Events'), 'calendar-check', route('events.index', ['review' => 1], false)],
          'stories' => [__('Stories'), __('Stories awaiting review'), __('New or changed stories'), 'book-open', route('admin.stories', ['status' => 'pending'], false)],
          'posts' => [__('Posts'), __('Posts awaiting review'), __('New feed posts'), 'message-square-text', route('admin.posts', ['status' => 'pending'], false)],
          // The page opens with the pending requests; it has no other request list.
          'interests' => [__('Interest requests'), __('Requests for new interests'), __('Members asked to add an interest to the list'), 'heart', route('admin.interests', [], false)],
        ];
        $waiting = array_filter($queueCounts);
        // Usually empty, so they are only worth a mention when something waits.
        $clear = array_diff_key($queueCounts, $waiting, ['users' => 0, 'appeals' => 0, 'media_requested' => 0, 'processing' => 0, 'interests' => 0]);
        $hidden = array_diff_key(['events' => __('Event uploads'), 'stories' => __('Stories'), 'posts' => __('Feed posts'), 'interests' => __('Interest requests')], $queueCounts);
      @endphp
      @if ($waiting === [])
        <div class="flex flex-col items-center gap-3 rounded-xl bg-ui-panel px-6 py-10 text-center">
          <x-ui::icon-tile name="circle-check" tone="ok" />
          <h2 class="ui-heading">{{ __('You’re all caught up') }}</h2>
          <p class="text-sm">{{ __('Nothing is waiting for review.') }}</p>
        </div>
      @else
        <x-ui::rows>
          @foreach ($waiting as $key => $count)
            @php([, $label, $description, $icon, $href] = $queues[$key])
            <x-ui::row-link :href="$href" :label="$label" :description="$description" :icon="$icon" :tone="$key === 'reports' ? 'alert' : 'accent'" :count="$count" :count-label="$key === 'processing' ? __('stuck') : __('waiting for review')" />
          @endforeach
        </x-ui::rows>
      @endif
      <div class="space-y-2 text-sm">
        @if ($clear !== [])
          <p class="flex gap-2">
            <x-ui::icon name="circle-check" class="mt-0.5 size-4" />
            <span>{{ __('Nothing waiting in') }} @foreach (array_keys($clear) as $key)<a href="{{ $queues[$key][4] }}" class="underline underline-offset-4">{{ $queues[$key][0] }}</a>{{ $loop->last ? '.' : ', ' }}@endforeach</span>
          </p>
        @endif
        @if ($hidden !== [])
          <p class="flex gap-2">
            <x-ui::icon name="eye-off" class="mt-0.5 size-4" />
            <span>{{ __('Hidden because the feature is off: :names.', ['names' => implode(', ', $hidden)]) }} <a href="{{ route('admin.features', [], false) }}" class="underline underline-offset-4">{{ __('Change features') }}</a></span>
          </p>
        @endif
      </div>
    @endif
    {{-- The sidebar's links, where there is no room for the sidebar. --}}
    <div class="border-t border-ui-line pt-6 lg:hidden">
      <x-ui::nav :label="__('Admin pages')" :count-label="__('waiting for review')" :sections="array_slice($adminSections, 1)" />
    </div>
  </div>
@endsection
