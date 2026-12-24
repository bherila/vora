<?php

namespace App\Http\Controllers\Admin;

use App\Services\Admin\AdminMenu;
use App\Services\Admin\AdminWorkQueue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The admin landing page (/admin): the review queues, then every admin page on a small screen. */
class AdminWorkQueueController
{
    public function __construct(private readonly AdminWorkQueue $queue, private readonly AdminMenu $menu) {}

    public function __invoke(Request $request): Response
    {
        // The layouts reuse these for the sidebar and the Admin link's total.
        $queueCounts = $this->queue->countsOrNull($request->user());

        return response()->view('admin.work-queue', [
            'queueCounts' => $queueCounts,
            'adminSections' => $this->menu->sections($request, $queueCounts),
        ], $queueCounts === null ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
