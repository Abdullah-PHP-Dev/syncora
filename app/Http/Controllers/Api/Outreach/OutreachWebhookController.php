<?php

namespace App\Http\Controllers\Api\Outreach;

use App\Http\Controllers\Controller;
use App\Jobs\Outreach\RecordOutreachEvents;
use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\OutreachEvents;
use App\Services\PlatformEngagement\Analytics\SendGridEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * SendGrid Event Webhook for the outreach stream only (its own signing key). The signature is
 * verified against the RAW body; nothing is stored from a request that fails verification.
 */
class OutreachWebhookController extends Controller
{
    private const MAX_EVENTS = 5000;

    public function sendgrid(Request $request, SendGridEvents $sendgrid, OutreachEvents $events)
    {
        $key = config('outreach.webhooks.sendgrid_public_key');
        abort_unless($key && config('outreach.provider') === 'sendgrid', 404);

        $raw = $request->getContent();
        if (! $sendgrid->verify($request->header('X-Twilio-Email-Event-Webhook-Timestamp'), $request->header('X-Twilio-Email-Event-Webhook-Signature'), $raw, $key)) {
            Log::warning('Outreach webhook: signature verification failed.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }
        $payload = json_decode($raw, true);
        if (! is_array($payload) || ! array_is_list($payload) || count($payload) > self::MAX_EVENTS) {
            return response()->json(['message' => 'Invalid payload.'], 422);
        }
        $ours = array_values(array_filter(array_map(fn ($e) => $events->normalize($e), $payload)));
        if ($ours && ContactImporter::queued()) {
            RecordOutreachEvents::dispatch($ours)->onQueue(config('outreach.queue'));
        } else {
            foreach ($ours as $event) {
                $events->record($event); // cron mode: no queue; each event is stored once, so a provider retry is harmless
            }
        }

        return response()->json(['received' => count($payload), 'accepted' => count($ours)], 202);
    }
}
