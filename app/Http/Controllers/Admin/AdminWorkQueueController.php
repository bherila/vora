<?php

namespace App\Http\Controllers\Admin;

use App\Services\Admin\AdminMenu;
use App\Services\Admin\AdminWorkQueue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The admin landing page (/admin): the review queues, then every admin page. */
class AdminWorkQueueController
{
    public function __construct(
        private readonly AdminWorkQueue $queue,
        private readonly AdminMenu $menu,
    ) {}

    public function __invoke(Request $request): Response
    {
        // The layout reuses these for the Admin menu's total.
        $queueCounts = $this->queue->countsOrNull($request->user());

        return response()->view('admin.work-queue', [
            'queueCounts' => $queueCounts,
            'adminSections' => $this->menu->sections(),
        ], $queueCounts === null ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
