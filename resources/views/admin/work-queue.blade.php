@extends('layouts.app')

@section('content')
  <section class="mx-auto max-w-2xl space-y-5 px-4 py-8" aria-labelledby="queue-heading">
    <div class="flex items-center justify-between gap-3">
      <h1 id="queue-heading" class="text-2xl font-semibold">Work queue</h1>
      @if ($queueCounts !== null)
        <a href="{{ route('admin.work-queue', [], false) }}" class="text-sm underline underline-offset-4">Refresh</a>
      @endif
    </div>
    @if ($queueCounts === null)
      <p role="alert" class="rounded-lg border p-4">
        Couldn’t load the work queue.
        <a href="{{ route('admin.work-queue', [], false) }}" class="underline underline-offset-4">Try again</a>
      </p>
    @else
      @php
        $labels = [
          'reports' => 'Open abuse reports',
          'users' => 'Accounts awaiting approval',
          'media' => 'Media ready for review',
          'events' => 'Event uploads awaiting review',
          'stories' => 'Stories awaiting review',
          'posts' => 'Posts awaiting review',
        ];
        $hidden = array_diff_key(['events' => 'Event uploads', 'stories' => 'Stories', 'posts' => 'Feed posts'], $queueCounts);
      @endphp
      @if (array_sum($queueCounts) === 0)
        <p class="text-sm text-muted-foreground">You’re all caught up. Nothing is waiting for review.</p>
      @endif
      <ul class="divide-y overflow-hidden rounded-xl border bg-card">
        @foreach ($queueCounts as $key => $count)
          @continue($key === 'users' && $count === 0)
          <li>
            <a href="{{ $key === 'events' ? route('events.index', ['review' => 1], false) : route('admin.'.$key, ['status' => $key === 'reports' ? 'open' : 'pending'], false) }}"
               class="group flex items-center gap-3 px-4 py-4 hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring">
              <span class="flex-1 font-medium group-hover:underline">{{ $labels[$key] }}</span>
              <span @class(['rounded-full px-2.5 py-0.5 text-sm font-semibold tabular-nums', 'bg-primary text-primary-foreground' => $count > 0, 'text-muted-foreground' => $count === 0])>{{ number_format($count) }}</span>
              <span aria-hidden="true" class="text-muted-foreground">→</span>
            </a>
          </li>
        @endforeach
      </ul>
      @if (isset($queueCounts['events']))
        <p class="text-sm text-muted-foreground">Event uploads also appear in Media when their review copies are ready.</p>
      @endif
      @if ($hidden)
        <p class="text-sm text-muted-foreground">Queues hidden by feature settings — {{ implode(', ', $hidden) }}</p>
      @endif
    @endif
  </section>
@endsection
