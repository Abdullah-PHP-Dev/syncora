<?php

namespace App\Http\Controllers\Api\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Jobs\PlatformEngagement\RecordEngagementEvents;
use App\Services\PlatformEngagement\Analytics\SendGridEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * SendGrid Event Webhook for the Platform Engagement stream only. The signature is verified
 * against the RAW body (re-encoding parsed JSON changes the signed bytes). Nothing is stored
 * from a request that fails verification - not even its payload.
 */
class EngagementWebhookController extends Controller
{
    private const MAX_EVENTS = 5000;

    public function sendgrid(Request $request, SendGridEvents $sendgrid)
    {
        $key = config('engagement.webhooks.sendgrid_public_key');
        abort_unless($key && config('engagement.provider') === 'sendgrid', 404);

        $raw = $request->getContent();
        if (! $sendgrid->verify($request->header('X-Twilio-Email-Event-Webhook-Timestamp'), $request->header('X-Twilio-Email-Event-Webhook-Signature'), $raw, $key)) {
            Log::warning('Engagement webhook: signature verification failed.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }
        $events = json_decode($raw, true);
        if (! is_array($events) || ! array_is_list($events) || count($events) > self::MAX_EVENTS) {
            return response()->json(['message' => 'Invalid payload.'], 422);
        }
        $ours = array_values(array_filter(array_map(fn ($e) => $sendgrid->normalize($e), $events)));
        if ($ours) {
            RecordEngagementEvents::dispatch($ours)->onQueue(config('engagement.queue'));
        }

        return response()->json(['received' => count($events), 'accepted' => count($ours)], 202);
    }
}
