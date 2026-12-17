<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FacebookConnection;
use App\Services\ApiResponseService as Api;
use App\Services\FacebookViewsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FacebookConnectionController extends Controller
{
    public function __construct(private FacebookViewsService $service)
    {
    }

    /** The signed-in broadcaster's connected Pages (tokens are never returned). */
    public function index(Request $request): JsonResponse
    {
        $rows = FacebookConnection::where('user_id', $request->user()->id)
            ->get(['id', 'page_id', 'page_name', 'status', 'last_error', 'last_polled_at', 'created_at']);

        return Api::success($rows, 'Facebook Pages fetched successfully');
    }

    /** Returns the Facebook login URL; the app opens it in a browser. */
    public function connect(Request $request): JsonResponse
    {
        if (! config('services.facebook.app_id') || ! config('services.facebook.redirect_uri')) {
            return response()->json(['success' => false, 'message' => 'Facebook is not configured on the server.'], 503);
        }

        return Api::success(['url' => $this->service->loginUrl($request->user())], 'Facebook login URL');
    }

    /** Facebook redirects the browser here. Public: identity comes from the signed state. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim(config('services.facebook.frontend_url'), '/') . '/dashboard/settings';

        if ($request->filled('error') || ! $request->filled('code') || ! $request->filled('state')) {
            return redirect($back . '?facebook=cancelled');
        }

        try {
            $count = $this->service->handleCallback((string) $request->input("code"), (string) $request->input("state"));

            return redirect($back . '?facebook=connected&pages=' . $count);
        } catch (\Throwable $e) {
            Log::warning('Facebook connect failed', ['error' => $e->getMessage()]);

            return redirect($back . '?facebook=error');
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $deleted = FacebookConnection::where('user_id', $request->user()->id)->where('id', $id)->delete();

        return $deleted
            ? Api::success(null, 'Facebook Page disconnected')
            : response()->json(['success' => false, 'message' => 'Not found'], 404);
    }
}
