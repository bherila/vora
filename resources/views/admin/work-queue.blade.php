@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-3xl space-y-8 px-4 py-8">
  <h1 class="text-2xl font-semibold">Admin</h1>
  <section class="space-y-5" aria-labelledby="queue-heading">
    <div class="flex items-center justify-between gap-3">
      <h2 id="queue-heading" class="text-lg font-semibold">Work queue</h2>
      @if ($queueCounts !== null)
        <a href="{{ route('admin.home', [], false) }}" class="text-sm underline underline-offset-4">Refresh</a>
      @endif
    </div>
    @if ($queueCounts === null)
      <p role="alert" class="rounded-lg border p-4">
        Couldn’t load the work queue.
        <a href="{{ route('admin.home', [], false) }}" class="underline underline-offset-4">Try again</a>
      </p>
    @else
      @php
        $labels = [
          'reports' => 'Open abuse reports',
          'users' => 'Accounts awaiting approval',
          'media' => 'Media ready for review',
          'media_requested' => 'Review requests for hidden media',
          'events' => 'Event uploads awaiting review',
          'stories' => 'Stories awaiting review',
          'posts' => 'Posts awaiting review',
          'interests' => 'Requests for new interests',
        ];
        // Each link opens exactly the list its count is taken from.
        $links = [
          'reports' => route('admin.reports', ['status' => 'open'], false),
          'users' => route('admin.users', ['status' => 'pending'], false),
          'media' => route('admin.media', ['status' => 'pending'] + (isset($queueCounts['events']) ? ['events' => 'hide'] : []), false),
          'media_requested' => route('admin.media', ['status' => 'requested'], false),
          'events' => route('events.index', ['review' => 1], false),
          'stories' => route('admin.stories', ['status' => 'pending'], false),
          'posts' => route('admin.posts', ['status' => 'pending'], false),
          // The page opens with the pending requests; it has no other request list.
          'interests' => route('admin.interests', [], false),
        ];
        $hidden = array_diff_key(['events' => 'Event uploads', 'stories' => 'Stories', 'posts' => 'Feed posts', 'interests' => 'Interest requests'], $queueCounts);
      @endphp
      @if (array_sum($queueCounts) === 0)
        <p class="text-sm text-muted-foreground">You’re all caught up. Nothing is waiting for review.</p>
      @endif
      <ul class="divide-y overflow-hidden rounded-xl border bg-card">
        @foreach ($queueCounts as $key => $count)
          {{-- Rows that are usually empty only show up when there is something to do. --}}
          @continue(in_array($key, ['users', 'media_requested', 'interests'], true) && $count === 0)
          <li>
            <a href="{{ $links[$key] }}"
               class="group flex items-center gap-3 px-4 py-4 hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring">
              <span class="flex-1 font-medium group-hover:underline">{{ $labels[$key] }}</span>
              <span @class(['rounded-full px-2.5 py-0.5 text-sm font-semibold tabular-nums', 'bg-primary text-primary-foreground' => $count > 0, 'text-muted-foreground' => $count === 0])>{{ number_format($count) }}</span>
              <span aria-hidden="true" class="text-muted-foreground">→</span>
            </a>
          </li>
        @endforeach
      </ul>
      @if (isset($queueCounts['events']))
        <p class="text-sm text-muted-foreground">Event uploads are counted only in their own row, not under Media.</p>
      @endif
      @if ($hidden)
        <p class="text-sm text-muted-foreground">Queues hidden by feature settings — {{ implode(', ', $hidden) }}</p>
      @endif
    @endif
  </section>
  <nav aria-label="Admin pages" class="grid gap-6 border-t pt-6 sm:grid-cols-2">
    @foreach ($adminSections as $section => $items)
      <section>
        <h2 class="mb-2 font-semibold">{{ $section }}</h2>
        <ul class="space-y-1">
          @foreach ($items as $item)
            <li><a href="{{ $item['href'] }}" class="inline-block py-1 text-sm underline-offset-4 hover:underline">{{ $item['label'] }}</a></li>
          @endforeach
        </ul>
      </section>
    @endforeach
  </nav>
  </div>
@endsection
