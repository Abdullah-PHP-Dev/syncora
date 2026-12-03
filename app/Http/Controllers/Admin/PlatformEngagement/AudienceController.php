<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Models\Notifications\EmailSuppression;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementPreference;
use App\Services\PlatformEngagement\EngagementTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Categories (each with its own consent rule and unsubscribe) and the suppression list. */
class AudienceController extends Controller
{
    public function __construct(private EngagementTemplates $templates) {}

    public function index(Request $request)
    {
        $q = (string) ($request->validate(['q' => ['nullable', 'string', 'max:191']])['q'] ?? '');
        $choices = EngagementPreference::selectRaw('engagement_category_id, subscribed, COUNT(*) as n')->groupBy('engagement_category_id', 'subscribed')->get()
            ->groupBy('engagement_category_id');

        return view('admin.platform-engagement.audience', [
            'categories' => EngagementCategory::orderBy('sort_order')->orderBy('id')->get(),
            'choices' => $choices,
            'suppressions' => EmailSuppression::when($q, fn ($query) => $query->where('email', 'like', '%'.addcslashes(mb_strtolower($q), '%_\\').'%'))
                ->latest('updated_at')->paginate(25)->withQueryString(),
            'q' => $q,
        ]);
    }

    public function storeCategory(Request $request)
    {
        $data = $this->categoryData($request, true);
        $category = EngagementCategory::create($data);
        $this->templates->audit($request->user(), $category, 'category_created', $data);

        return back()->with('success', __('engagement.flash.saved'));
    }

    public function updateCategory(Request $request, EngagementCategory $category)
    {
        $data = $this->categoryData($request, false);
        $before = $category->only(array_keys($data));
        $category->update($data);
        $this->templates->audit($request->user(), $category, 'category_updated', ['from' => $before, 'to' => $data]);

        return back()->with('success', __('engagement.flash.saved'));
    }

    public function suppress(Request $request)
    {
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email:rfc', 'max:191']])['email']));
        EmailSuppression::add($email, 'manual', 'platform_engagement_admin');
        $this->templates->audit($request->user(), null, 'suppression_added', ['email' => $email]);

        return back()->with('success', __('engagement.flash.suppressed'));
    }

    public function unsuppress(Request $request)
    {
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email:rfc', 'max:191']])['email']));
        EmailSuppression::where('email', $email)->delete();
        $this->templates->audit($request->user(), null, 'suppression_removed', ['email' => $email]);

        return back()->with('success', __('engagement.flash.unsuppressed'));
    }

    private function categoryData(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'key' => $creating ? ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('engagement_categories', 'key')] : ['prohibited'],
            'name_en' => ['required', 'string', 'max:120'], 'name_ar' => ['required', 'string', 'max:120'],
            'description_en' => ['nullable', 'string', 'max:255'], 'description_ar' => ['nullable', 'string', 'max:255'],
            'consent_basis' => ['required', Rule::in([EngagementCategory::OPT_IN, EngagementCategory::OPT_OUT])],
            'is_active' => ['nullable', 'boolean'], 'sort_order' => ['nullable', 'integer', 'between:0,999'],
        ]);

        return ['is_active' => (bool) ($data['is_active'] ?? false), 'sort_order' => (int) ($data['sort_order'] ?? 0)] + $data;
    }
}
