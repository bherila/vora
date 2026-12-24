<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminAllowRefusedSignInRequest;
use App\Http\Requests\Admin\AdminRefusedSignInIndexRequest;
use App\Models\RefusedSignIn;
use App\Services\Admin\AdminActivityLog;
use App\Support\PaginationMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Provider identities refused sign-in because an administrator purged their
 * account, and the way to allow one again (Admin → Users). A refusal names
 * only the provider and subject: the account and its name are gone.
 */
class AdminRefusedSignInController extends Controller
{
    private const PER_PAGE = 25;

    public function index(AdminRefusedSignInIndexRequest $request): JsonResponse
    {
        $refusals = RefusedSignIn::query()
            ->with('refusedBy:id,name,display_name')
            ->latest('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'success' => true,
            'data' => $refusals->getCollection()->map(fn (RefusedSignIn $refusal): array => [
                'id' => $refusal->id,
                'provider' => $refusal->oauth_provider,
                'subject' => $refusal->oauth_subject,
                'purged_user_id' => $refusal->purged_user_id,
                'refused_by' => $refusal->refusedBy?->display_name ?? $refusal->refusedBy?->name,
                'refused_at' => $refusal->created_at?->toIso8601String(),
            ])->values(),
            'meta' => PaginationMeta::from($refusals),
        ]);
    }

    /** The next sign-in for this identity creates a new, empty account. */
    public function destroy(AdminAllowRefusedSignInRequest $request, RefusedSignIn $refusedSignIn): JsonResponse
    {
        DB::transaction(function () use ($request, $refusedSignIn): void {
            $refusedSignIn->delete();
            app(AdminActivityLog::class)->record($request, AdminActivityLog::REFUSED_SIGN_IN_LIFTED, null, [
                'refused_sign_in_id' => $refusedSignIn->id,
                'purged_user_id' => $refusedSignIn->purged_user_id,
            ]);
        });
        Log::info('Refused sign-in allowed again.', ['refused_sign_in_id' => $refusedSignIn->id,
            'purged_user_id' => $refusedSignIn->purged_user_id, 'admin_id' => $request->user()?->id]);

        return response()->json(['success' => true, 'message' => __('This person can sign in again. They will get a new, empty account.')]);
    }
}
