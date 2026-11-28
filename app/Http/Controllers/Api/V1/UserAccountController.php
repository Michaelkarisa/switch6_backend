<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService as Api;
use App\Services\UserAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own profile and preferences (Settings page). */
class UserAccountController extends Controller
{
    public function __construct(private UserAccountService $account) {}

    /** GET /v1/user/settings */
    public function showSettings(Request $request): JsonResponse
    {
        return Api::success($this->account->settings($request->user()), 'Settings fetched successfully');
    }

    /** PUT /v1/user/settings */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'match_notifications' => ['sometimes', 'boolean'],
            'email_notifications' => ['sometimes', 'boolean'],
            'lineup_auto_save'    => ['sometimes', 'boolean'],
            'theme'               => ['sometimes', 'in:light,dark,night'],
            'language'            => ['sometimes', 'string', 'max:10'],
            'timezone'            => ['sometimes', 'timezone'],
        ]);

        return Api::success($this->account->updateSettings($request->user(), $data), 'Settings saved');
    }

    /** PUT /v1/user/profile */
    public function updateProfile(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $data = $request->validate([
            'name'  => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:100', 'unique:users,email,' . $id],
            'phone' => ['sometimes', 'string', 'max:20', 'unique:users,phone,' . $id],
        ]);

        return Api::success($this->account->updateProfile($request->user(), $data), 'Profile saved');
    }
}
