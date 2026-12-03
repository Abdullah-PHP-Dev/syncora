<?php

namespace App\Http\Controllers;

use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Services\PlatformEngagement\Analytics\EventRecorder;
use App\Models\User;
use App\Services\PlatformEngagement\PreferenceService;
use Illuminate\Http\Request;

/**
 * Public, signed links in Platform Engagement emails - no sign-in needed:
 *  - preference centre: choose which categories to receive (EN / AR);
 *  - unsubscribe: a confirm page (GET) and RFC 8058 one-click (POST, no CSRF token).
 * Transactional emails are not affected by any of these choices.
 */
class EngagementPreferenceController extends Controller
{
    public function __construct(private PreferenceService $preferences, private EventRecorder $recorder) {}

    public function show(Request $request, int $user)
    {
        [$person, $error] = $this->person($request, $user);
        if ($error) {
            return $error;
        }

        return view('engagement.preferences', [
            'person' => $person, 'action' => $request->fullUrl(), 'saved' => false,
            'categories' => $this->categories()->map(fn ($c) => ['category' => $c, 'subscribed' => $this->preferences->allows($person, $c)]),
        ]);
    }

    public function save(Request $request, int $user)
    {
        [$person, $error] = $this->person($request, $user);
        if ($error) {
            return $error;
        }
        $chosen = array_map('strval', (array) $request->input('categories', []));
        $unsubscribeAll = $request->boolean('unsubscribe_all');
        foreach ($this->categories() as $category) {
            $wants = ! $unsubscribeAll && in_array($category->key, $chosen, true);
            if ($wants !== $this->preferences->allows($person, $category)) {
                $this->preferences->set($person, $category, $wants, 'preference_centre');
            }
        }

        return view('engagement.preferences', [
            'person' => $person, 'action' => $request->fullUrl(), 'saved' => true,
            'categories' => $this->categories()->map(fn ($c) => ['category' => $c, 'subscribed' => $this->preferences->allows($person, $c)]),
        ]);
    }

    public function unsubscribe(Request $request, int $user, string $category)
    {
        [$person, $error] = $this->person($request, $user);
        if ($error) {
            return $error;
        }
        $topic = EngagementCategory::where('key', $category)->first();
        if (! $topic) {
            return $this->message('link_expired', 404);
        }
        if ($request->isMethod('post')) {
            $this->preferences->set($person, $topic, false, $request->has('confirm') ? 'unsubscribe_link' : 'one_click');
            // Counted for the campaign the email came from (the signed link names its delivery).
            $delivery = ctype_digit((string) $request->query('d')) ? EngagementDelivery::where('user_id', $person->id)->find((int) $request->query('d')) : null;
            if ($delivery) {
                $this->recorder->appUnsubscribe($delivery);
            }

            return $request->has('confirm')
                ? view('engagement.message', ['title' => __('engagement.public.unsubscribed_title'), 'body' => __('engagement.public.unsubscribed_body', ['category' => $topic->name()]),
                    'link' => PreferenceService::preferencesUrl($person)])
                : response(__('engagement.public.unsubscribed_title'), 200);
        }

        return view('engagement.unsubscribe', ['category' => $topic->name(), 'action' => $request->fullUrl(), 'preferences' => PreferenceService::preferencesUrl($person)]);
    }

    /** @return array{0: ?User, 1: mixed} */
    private function person(Request $request, int $id): array
    {
        // ?lang= switches the page language and is not part of the signature.
        if (! $request->hasValidSignatureWhileIgnoring(['lang'])) {
            return [null, $this->message('link_expired', 403)];
        }
        $person = User::find($id);
        if (! $person) {
            return [null, $this->message('link_expired', 404)];
        }
        $locale = in_array($request->query('lang'), config('engagement.locales'), true) ? $request->query('lang')
            : (in_array($person->locale ?: $person->ui_locale, config('engagement.locales'), true) ? ($person->locale ?: $person->ui_locale) : 'en');
        app()->setLocale($locale);

        return [$person, null];
    }

    private function categories()
    {
        return EngagementCategory::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
    }

    private function message(string $kind, int $status)
    {
        return response()->view('engagement.message', ['title' => __("engagement.public.{$kind}_title"), 'body' => __("engagement.public.{$kind}_body"), 'link' => null], $status);
    }
}
