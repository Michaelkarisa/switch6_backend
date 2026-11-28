<?php

namespace App\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin gate.
 *   admin                → any admin role (superadmin, admin_finance, admin_content)
 *   admin:finance        → superadmin or admin_finance
 *   admin:content        → superadmin or admin_content
 *   admin:super          → superadmin only
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $user = $request->user();

        $allowed = $user && match ($scope) {
            null      => $user->isAnyAdmin(),
            'super'   => $user->isSuperAdmin(),
            default   => $user->hasAdminScope($scope),
        };

        if (! $allowed) {
            return response()->json([
                'success' => false,
                'message' => $scope ? "This action needs the {$scope} admin role." : 'Admin access required.',
                'data'    => null,
            ], 403);
        }

        return $next($request);
    }
}
