<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PinterestAdBuilderRequest;
use App\Services\AdServices\PinterestCampaignBuilder as B;
use App\Support\Ads\PinterestApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * JSON endpoints behind the Pinterest campaign builder
 * (PinterestCampaignBuilder.vue). Everything is scoped to the signed-in
 * seller's selected Pinterest ad account; the OAuth tokens stay on the
 * server.
 */
class PinterestAdBuilderController extends Controller
{
    private ?B $builder = null;

    private function builder(): B
    {
        $this->builder ??= B::forUser((int) Auth::id());
        abort_unless($this->builder, 409, __('pinterest_builder.server.connect_first'));

        return $this->builder;
    }

    /** Runs a lookup; Pinterest errors become a readable 422. */
    private function respond(callable $call): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $call($this->builder())]);
        } catch (PinterestApiException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'reconnect' => $e instanceof PinterestApiException && $e->isAuthError()], 422);
        }
    }

    public function bootstrap(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->bootstrap());
    }

    public function campaigns(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->campaigns());
    }

    public function boards(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->boards());
    }

    public function pins(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->pins());
    }

    public function audiences(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->audiences());
    }

    public function countries(): JsonResponse
    {
        return $this->respond(fn ($b) => $b->countries());
    }

    /** Languages (LOCALE) or interests (INTEREST). */
    public function options(string $type): JsonResponse
    {
        $type = strtoupper($type);
        abort_unless(isset(B::OPTION_TYPES[$type]), 404);

        return $this->respond(fn ($b) => $b->optionList($type));
    }

    public function submit(PinterestAdBuilderRequest $request): JsonResponse
    {
        $result = $this->builder()->submit($request->builderInput(), $request->string('idempotency_key')->value());
        $status = $result['success'] ? 200 : ($result['status'] ?? 422);

        if ($result['success']) {
            $result['redirect_url'] = route('admin.ads.campaigns.index', ['platform' => 'pinterest']);
        }

        return response()->json($result, $status);
    }
}
