<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /v1/user/notifications (polled every 5 s, no websockets; 10 per page, "Load more" for older). */
class UserNotificationController extends Controller
{
    public function __construct(private UserNotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $r = $this->notifications->page($request->user(), (int) $request->query('page', 1), (int) $request->query('per_page', 10), $request->boolean('unread'));

        return response()->json(['success' => true, 'message' => 'Notifications fetched successfully', 'data' => $r['items'], 'meta' => $r['meta']]);
    }
}
