@extends('layouts.app')

@push('scripts')
    @vite('resources/js/admin/agent-photos.ts')
@endpush

@section('content')
<main class="mx-auto max-w-4xl space-y-5 px-4 py-8">
    <h1 class="text-2xl font-semibold"><bdi>{{ $title }}</bdi></h1>
    <p>{{ __(':photos across :events.', ['photos' => trans_choice(':count photo|:count photos', $items->count()), 'events' => trans_choice(':count Event|:count Events', $items->pluck('event_id')->unique()->count())]) }}</p>
    @if($action === 'consolidate')
        <p class="rounded-lg border border-destructive p-4">{{ __('This permanently deletes redundant uploads after checking both files byte for byte and checking all references. The full-resolution reviewed copy stays available. Up to :size MiB could be released.', ['size' => \App\Support\Locales::number($items->sum('size_bytes') / 1048576, 1)]) }}</p>
    @endif
    @if($images)
        <p>{{ __('Check every original and its copies before sharing. Approval follows the Event’s existing visibility settings.') }}</p>
    @endif
    <ol class="divide-y rounded-xl border px-4" id="reviewed-photos">
        @foreach($items as $item)
            <li class="space-y-1 py-3 [overflow-wrap:anywhere]">
                <strong><bdi>{{ $item->original_filename }}</bdi></strong>
                <p class="text-sm text-muted-foreground"><bdi>{{ $item->event->name }}</bdi> · {{ __('Uploader #:id', ['id' => $item->user_id]) }} · {{ $item->ulid }}</p>
                @isset($images[$item->id])
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach($images[$item->id] as $variant => $url)
                            <figure><img class="aspect-square w-full object-contain" src="{{ $url }}" alt="{{ $variant }} {{ $item->original_filename }}"><figcaption>{{ $variant }}</figcaption></figure>
                        @endforeach
                    </div>
                @endisset
            </li>
        @endforeach
    </ol>
    <form id="confirm-photos" method="post" action="{{ route('upload-agent.photos.apply', $id, false) }}" data-steps="{{ $steps }}" class="space-y-4">
        @csrf
        <input type="hidden" name="confirmation" value="{{ $confirmation }}">
        <label class="flex gap-2"><input type="checkbox" required>{{ __('I reviewed these photos and authorize this change.') }}</label>
        <p role="status" aria-live="polite">{{ __('Waiting for review…') }}</p>
        <button disabled class="rounded-lg bg-primary px-4 py-3 font-semibold text-primary-foreground disabled:opacity-50">{{ trans_choice('Confirm :count photo|Confirm :count photos', $items->count()) }}</button>
        <a class="ml-3 underline" href="/uploads/agent">{{ __('Back to connections') }}</a>
    </form>
</main>
@endsection
