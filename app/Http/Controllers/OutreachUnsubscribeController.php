<?php

namespace App\Http\Controllers;

use App\Models\Outreach\OutreachDelivery;
use App\Services\Outreach\OutreachEvents;
use Illuminate\Http\Request;

/**
 * Unsubscribe link of an outreach email (signed per delivery, no sign-in). GET asks to confirm
 * (link scanners must not unsubscribe people); POST unsubscribes - from the page, or RFC 8058
 * one-click from the mail client. The address is then suppressed for all outreach, for good.
 */
class OutreachUnsubscribeController extends Controller
{
    public function handle(Request $request, int $delivery, OutreachEvents $events)
    {
        $locale = in_array($request->query('lang'), config('outreach.locales'), true) ? $request->query('lang') : null;
        if (! $request->hasValidSignatureWhileIgnoring(['lang'])) {
            return $this->message('link_expired', 403, $locale);
        }
        $row = OutreachDelivery::with('campaign')->find($delivery);
        if (! $row) {
            return $this->message('link_expired', 404, $locale);
        }
        app()->setLocale($locale ?? ($row->campaign?->locale ?: 'en'));

        if ($request->isMethod('post')) {
            $events->unsubscribe($row, $request->has('confirm') ? 'unsubscribe_link' : 'one_click');

            return $request->has('confirm')
                ? view('engagement.message', ['title' => __('outreach.public.unsubscribed_title'), 'body' => __('outreach.public.unsubscribed_body', ['email' => $row->email]), 'link' => null])
                : response(__('outreach.public.unsubscribed_title'), 200);
        }

        return view('outreach.unsubscribe', ['email' => $row->email, 'action' => $request->fullUrl()]);
    }

    private function message(string $kind, int $status, ?string $locale)
    {
        if ($locale) {
            app()->setLocale($locale);
        }

        return response()->view('engagement.message', ['title' => __("outreach.public.{$kind}_title"), 'body' => __("outreach.public.{$kind}_body"), 'link' => null], $status);
    }
}
