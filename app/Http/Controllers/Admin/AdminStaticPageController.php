<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaticPageRequest;
use App\Models\StaticPage;
use App\Services\Admin\AdminActivityLog;
use App\Support\DefaultStaticPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminStaticPageController extends Controller
{
    public function index(): View
    {
        return view('admin.static-pages');
    }

    public function apiIndex(): JsonResponse
    {
        $pages = StaticPage::query()->orderBy('sort_order')->orderBy('title')->get();

        return response()->json(['success' => true, 'data' => $pages]);
    }

    public function store(StaticPageRequest $request): JsonResponse
    {
        $page = DB::transaction(function () use ($request): StaticPage {
            $page = StaticPage::query()->create($this->payload($request));
            app(AdminActivityLog::class)->record($request, AdminActivityLog::STATIC_PAGE_SAVED, null, ['slug' => $page->slug, 'created' => true]);

            return $page;
        });

        return response()->json(['success' => true, 'data' => $page], 201);
    }

    public function update(StaticPageRequest $request, StaticPage $staticPage): JsonResponse
    {
        DB::transaction(function () use ($request, $staticPage): void {
            $staticPage->fill($this->payload($request));
            $changed = array_keys($staticPage->getDirty());
            $staticPage->save();
            app(AdminActivityLog::class)->record($request, AdminActivityLog::STATIC_PAGE_SAVED, null, [
                'slug' => $staticPage->slug,
                'created' => false,
                'fields' => array_values(array_intersect(['slug', 'title', 'body_markdown', 'variables', 'is_published', 'show_in_footer', 'footer_label', 'sort_order'], $changed)),
            ]);
        });

        return response()->json(['success' => true, 'data' => $staticPage]);
    }

    public function seedDefaults(): JsonResponse
    {
        foreach (DefaultStaticPages::all() as $page) {
            StaticPage::query()->updateOrCreate(
                ['slug' => $page['slug']],
                array_merge($page, ['variables' => json_encode($page['variables'], JSON_THROW_ON_ERROR)])
            );
        }

        return response()->json(['success' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(StaticPageRequest $request): array
    {
        $data = $request->validated();
        $data['variables'] = json_encode($data['variables'] ?? [], JSON_THROW_ON_ERROR);

        return $data;
    }
}
