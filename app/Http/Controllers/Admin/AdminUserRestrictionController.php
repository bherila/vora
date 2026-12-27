<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RestrictionCapability;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRestrictionRequest;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Admin\AdminActivityLog;
use App\Services\Moderation\AccountModeration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AdminUserRestrictionController extends Controller
{
    public function __construct(private readonly AccountModeration $moderation) {}

    public function index(User $user): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $user->restrictions()->latest()->get()->map(
                fn (UserRestriction $restriction): array => $this->present($restriction),
            )->values(),
        ]);
    }

    public function store(StoreUserRestrictionRequest $request, User $user): JsonResponse
    {
        $capability = RestrictionCapability::from($request->validated('capability'));

        return DB::transaction(function () use ($request, $user, $capability): JsonResponse {
            // Restriction history prevents a database uniqueness constraint, so
            // serialize changes for this user before enforcing one active row.
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($user->restrictions()->active()->where('capability', $capability->value)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => __('An active restriction already exists for this capability.'),
                ], Response::HTTP_CONFLICT);
            }

            $this->moderation->beginSanction($user);
            $restriction = $user->restrictions()->create([
                'capability' => $capability,
                'restricted_by_user_id' => $request->user()?->id,
                'reason' => $request->validated('reason'),
                'expires_at' => $request->validated('expires_at'),
            ]);
            app(AdminActivityLog::class)->record($request, AdminActivityLog::RESTRICTION_ADDED, $user, [
                'capability' => $capability->value,
                'expires_at' => $restriction->expires_at?->toIso8601String(),
            ]);

            return response()->json([
                'success' => true,
                'data' => $this->present($restriction),
            ], Response::HTTP_CREATED);
        });
    }

    public function destroy(Request $request, User $user, UserRestriction $restriction): JsonResponse
    {
        if ($restriction->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if ($restriction->lifted_at === null) {
            DB::transaction(function () use ($request, $user, $restriction): void {
                $restriction->forceFill([
                    'lifted_at' => now(),
                    'lifted_by_user_id' => $request->user()?->id,
                ])->save();
                $this->moderation->endSanction($user);
                app(AdminActivityLog::class)->record($request, AdminActivityLog::RESTRICTION_LIFTED, $user, [
                    'capability' => $restriction->capability->value,
                ]);
            });
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($restriction->refresh()),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(UserRestriction $restriction): array
    {
        return [
            'id' => $restriction->id,
            'capability' => $restriction->capability->value,
            'label' => $restriction->capability->label(),
            'reason' => $restriction->reason,
            'expires_at' => $restriction->expires_at?->toIso8601String(),
            'lifted_at' => $restriction->lifted_at?->toIso8601String(),
            'restricted_by_user_id' => $restriction->restricted_by_user_id,
            'lifted_by_user_id' => $restriction->lifted_by_user_id,
            'created_at' => $restriction->created_at?->toIso8601String(),
            'active' => $restriction->isActive(),
        ];
    }
}
