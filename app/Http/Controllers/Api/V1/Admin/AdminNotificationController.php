<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ApiResponseService as Api;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminNotificationController extends Controller
{
    public function __construct(private NotificationService $notifications) {}

    public function broadcast(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'      => ['required', 'string', 'max:255'],
            'body'       => ['required', 'string'],
            'role'       => ['nullable', 'string'],
            'status'     => ['nullable', 'in:active,suspended'],
            'user_ids'   => ['nullable', 'array'],
            'user_ids.*' => ['uuid', 'exists:users,id'],
        ]);

        $count = $this->notifications->broadcast($data, $data['title'], $data['body']);

        return $count === 0
            ? Api::notFound('No users matched the given filters')
            : Api::success(null, 'Notification broadcast successfully', ['recipient_count' => $count]);
    }
}
