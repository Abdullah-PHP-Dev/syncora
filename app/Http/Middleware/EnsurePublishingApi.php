<?php

namespace App\Http\Middleware;

use App\Services\PackageAccessService;
use Closure;
use Illuminate\Http\Request;

/**
 * The MCP API (mcp.socialeaz.com) is the plan module "publishing_api" - Pro and
 * above. Every MCP data endpoint goes through here; the sign-in refuses to issue
 * a token on other plans. Always JSON: the callers are API clients.
 */
class EnsurePublishingApi
{
    public function __construct(private PackageAccessService $access) {}

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! $this->access->allows($user, 'publishing_api', ! $request->isMethodSafe())) {
            return response()->json([
                'message' => __('package_access.denied', ['module' => __(config('package_access.modules.publishing_api.label'))]),
                'code' => 'package_feature_denied', 'feature' => 'publishing_api', 'upgrade_url' => route('admin.subscription.select'),
            ], 403);
        }

        return $next($request);
    }
}
