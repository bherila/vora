<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MediaTagRequest;
use App\Models\MediaTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class MediaTagController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => MediaTag::query()->orderBy('name')->get()]);
    }

    public function store(MediaTagRequest $request): JsonResponse
    {
        abort_if(MediaTag::count() >= 100, 422, 'Remove an unused tag before creating another.');

        return response()->json(['data' => MediaTag::create($request->validated())], 201);
    }

    public function update(MediaTagRequest $request, MediaTag $mediaTag): JsonResponse
    {
        abort_if($mediaTag->slug === MediaTag::OFFICIAL, 403);
        $mediaTag->update($request->validated());

        return response()->json(['data' => $mediaTag]);
    }

    public function destroy(MediaTag $mediaTag): JsonResponse
    {
        DB::transaction(function () use ($mediaTag): void {
            $locked = MediaTag::query()->lockForUpdate()->findOrFail($mediaTag->id);
            abort_if($locked->slug === MediaTag::OFFICIAL, 403);
            abort_if(DB::table('media_tag_assignments')->where('media_tag_id', $locked->id)->exists(), 409, 'Remove this tag from its uploads before deleting it.');
            $locked->delete();
        });

        return response()->json(['success' => true]);
    }
}
