<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Users\ScopedStaffRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffRoleOptionsController extends Controller
{
    public function __invoke(Request $request, ScopedStaffRoleService $roles): JsonResponse
    {
        abort_unless(config('permission.teams'), 404);
        $roles->authorizeManagement($request->user());
        $data = $request->validate(['gym_id' => ['nullable', 'integer', 'min:1'], 'user_id' => ['nullable', 'integer', 'min:1']]);
        $target = empty($data['user_id']) ? null : User::query()->findOrFail($data['user_id']);

        return response()->json($roles->options($request->user(), isset($data['gym_id']) ? (int) $data['gym_id'] : null, $target));
    }
}
