<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdminAccountService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Super admin only. Validates and answers; AdminAccountService does the work. */
class AdminAccountController extends Controller
{
    public function __construct(private AdminAccountService $admins) {}

    /** GET /v1/admin/admins?role=&q= */
    public function index(Request $request): JsonResponse
    {
        return Api::paginated($this->admins->paginate($request->query('role'), $request->query('q'), (int) $request->query('per_page', 20)), 'Admins fetched successfully');
    }

    public function roles(): JsonResponse
    {
        return Api::success($this->admins->roles(), 'Admin roles fetched successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'unique:users,email'],
            'phone'    => ['required', 'string', 'max:20', 'unique:users,phone'],
            'role'     => ['required', 'in:' . implode(',', User::ADMIN_ROLES)],
            'password' => ['nullable', 'string', 'min:8'],
        ]);

        $r = $this->admins->create($data, $request->user());

        return Api::created($r['admin'], 'Admin created successfully', $r['temporary_password'] ? ['temporary_password' => $r['temporary_password']] : []);
    }

    public function update(Request $request, string $admin): JsonResponse
    {
        $data = $request->validate([
            'name'  => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'unique:users,email,' . $admin],
            'phone' => ['sometimes', 'string', 'max:20', 'unique:users,phone,' . $admin],
            'role'  => ['sometimes', 'in:' . implode(',', User::ADMIN_ROLES)],
        ]);

        return Api::success($this->admins->update($admin, $data, $request->user()), 'Admin updated successfully');
    }

    public function suspend(Request $request, string $admin): JsonResponse
    {
        return Api::success($this->admins->suspend($admin, $request->user()), 'Admin suspended');
    }

    public function activate(Request $request, string $admin): JsonResponse
    {
        return Api::success($this->admins->activate($admin, $request->user()), 'Admin activated');
    }

    public function resetPassword(Request $request, string $admin): JsonResponse
    {
        $r = $this->admins->resetPassword($admin, $request->user());

        return Api::success($r['admin'], 'Password reset', ['temporary_password' => $r['temporary_password']]);
    }

    public function destroy(Request $request, string $admin): JsonResponse
    {
        $this->admins->delete($admin, $request->user());

        return Api::success(null, 'Admin removed');
    }
}
