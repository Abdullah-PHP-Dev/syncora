<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Services\PlatformEngagement\AiRecommendations;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementSettings;
use App\Services\PlatformEngagement\EngagementTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sending rate, batch size, frequency caps and defaults. The mailer and sender come from the server's .env (read-only here). */
class SettingsController extends Controller
{
    public function show(CampaignRunner $runner, AiRecommendations $ai)
    {
        return view('admin.platform-engagement.settings', [
            'settings' => EngagementSettings::all(),
            'mailer' => config('engagement.mailer') ?: config('mail.default'),
            'dedicated' => (bool) config('engagement.mailer'),
            'sender' => $runner->sender(new \App\Models\PlatformEngagement\EngagementCampaign()),
            'senders' => $runner->allowedSenders(),
            'hosts' => config('engagement.allowed_url_hosts', []),
            'timezones' => timezone_identifiers_list(),
            'aiUsage' => $ai->usage(),
            'aiKey' => (bool) adminSetting('gemini_api_key'),
            'aiModel' => config('engagement.ai.model'),
        ]);
    }

    public function update(Request $request, EngagementTemplates $templates)
    {
        $data = $request->validate([
            'send_rate_per_minute' => ['required', 'integer', 'between:1,1000'],
            'batch_size' => ['required', 'integer', 'between:50,2000'],
            'cap_per_day' => ['required', 'integer', 'between:0,20'],
            'cap_per_week' => ['required', 'integer', 'between:0,50'],
            'fallback_locale' => ['required', Rule::in(config('engagement.locales'))],
            'timezone' => ['required', 'timezone:all'],
            'catch_up_hours' => ['required', 'integer', 'between:0,168'],
            'ai_enabled' => ['nullable', 'boolean'],
            'ai_monthly_limit' => ['required', 'integer', 'between:0,1000000'],
            'ai_input_price' => ['required', 'numeric', 'between:0,1000'],
            'ai_output_price' => ['required', 'numeric', 'between:0,1000'],
        ]);
        $data['ai_enabled'] = (bool) ($data['ai_enabled'] ?? false);
        $data['ai_input_price'] = (float) $data['ai_input_price'];
        $data['ai_output_price'] = (float) $data['ai_output_price'];
        $before = EngagementSettings::all();
        EngagementSettings::save($data);
        $templates->audit($request->user(), null, 'settings_updated', ['from' => array_intersect_key($before, $data), 'to' => $data]);

        return back()->with('success', __('engagement.flash.saved'));
    }
}
