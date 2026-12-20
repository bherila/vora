<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaticPageRequest;
use App\Models\StaticPage;
use App\Services\Admin\AdminActivityLog;
use App\Support\DefaultStaticPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        return response()->json([
            'success' => true,
            'data' => $pages,
            // The built-in pages "Add missing default pages" can create.
            'defaults' => array_values(array_map(
                fn (array $page): array => ['slug' => $page['slug'], 'title' => $page['title']],
                DefaultStaticPages::all(),
            )),
        ]);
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

    /**
     * Create the built-in pages whose slug does not exist yet. A page that already exists is never
     * changed, so an administrator's edits (legal text in particular) are never overwritten.
     */
    public function seedDefaults(Request $request): JsonResponse
    {
        [$created, $unchanged] = DB::transaction(function () use ($request): array {
            $created = [];
            $unchanged = [];

            foreach (DefaultStaticPages::all() as $default) {
                $page = StaticPage::query()->firstOrCreate(
                    ['slug' => $default['slug']],
                    array_merge($default, ['variables' => json_encode($default['variables'], JSON_THROW_ON_ERROR)])
                );

                $summary = ['slug' => $page->slug, 'title' => $page->title];
                if ($page->wasRecentlyCreated) {
                    $created[] = $summary;
                } else {
                    $unchanged[] = $summary;
                }
            }

            if ($created !== []) {
                app(AdminActivityLog::class)->record($request, AdminActivityLog::DEFAULT_PAGES_ADDED, null, [
                    'slugs' => array_column($created, 'slug'),
                ]);
            }

            return [$created, $unchanged];
        });

        return response()->json(['success' => true, 'data' => ['created' => $created, 'unchanged' => $unchanged]]);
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
