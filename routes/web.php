<?php

use Illuminate\Support\Facades\Route;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRoutes;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use App\Http\Controllers\Admin\AdController;
use App\Http\Controllers\Admin\PostController;
use App\Http\Controllers\Admin\PostAccountController;
use App\Http\Controllers\Admin\SocialAccountController;
use App\Http\Controllers\Admin\ConnectionHubController;
use App\Http\Controllers\Admin\ChatController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\MessageChannelController;
use App\Http\Controllers\Admin\PostCommentController;
use App\Http\Controllers\Admin\ProfileController;
use App\Http\Controllers\Admin\AdminAPIController;
use App\Http\Controllers\Admin\AdCampaignController;
use App\Http\Controllers\Admin\SubscriptionController;
use App\Http\Controllers\Admin\PostCategoryController;
use App\Http\Controllers\Admin\EmailMarketingController;
use App\Http\Controllers\Admin\EmailSetupController;
use App\Http\Controllers\Admin\EmailSegmentController;
use App\Http\Controllers\Admin\EmailListController;
use App\Http\Controllers\Admin\EmailSubscriberController;
use App\Http\Controllers\Admin\EmailTemplateController;
use App\Http\Controllers\Admin\EmailCampaignController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\HelpCenterController;
use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\KnowledgeBaseController;
use App\Http\Controllers\Admin\MediaGalleryController;
use App\Http\Controllers\Admin\CopilotController;
use App\Http\Controllers\Admin\AiCopilotSettingController;
use App\Http\Controllers\Admin\BusinessProfileController;
use App\Http\Controllers\Admin\KnowledgeGapController;
use App\Http\Controllers\Admin\AiCopilotAnalyticsController;

Route::get('/sitemap.xml', [\App\Http\Controllers\SeoController::class, 'sitemap'])->name('seo.sitemap');
Route::get('/robots.txt', [\App\Http\Controllers\SeoController::class, 'robots'])->name('seo.robots');

Route::get('/payments/tamara/return/{order}', [\App\Http\Controllers\Payments\TamaraController::class, 'returned'])
    ->middleware(['auth', 'signed:orderId,status'])->name('payments.tamara.return');

// Email notification links (signed; outside the locale prefix so one link works in every language).
Route::get('/n/{event}/{user}', [\App\Http\Controllers\NotificationLinkController::class, 'go'])
    ->whereNumber(['event', 'user'])->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])->name('notifications.go');
Route::match(['get', 'post'], '/n/unsubscribe', [\App\Http\Controllers\NotificationLinkController::class, 'unsubscribe'])
    ->middleware('throttle:30,1')->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])->name('notifications.unsubscribe');
Route::get('/n/manage', [\App\Http\Controllers\NotificationLinkController::class, 'manage'])
    ->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])->name('notifications.manage');

// Platform Engagement email links (signed, no sign-in, outside the locale prefix). The unsubscribe POST is
// RFC 8058 one-click (CSRF-exempt in bootstrap/app.php). Transactional emails are never affected.
Route::middleware('throttle:engagement-public')->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])->group(function () {
    Route::get('/engagement/preferences/{user}', [\App\Http\Controllers\EngagementPreferenceController::class, 'show'])->whereNumber('user')->name('engagement.preferences');
    Route::post('/engagement/preferences/{user}', [\App\Http\Controllers\EngagementPreferenceController::class, 'save'])->whereNumber('user')->name('engagement.preferences.save');
    Route::match(['get', 'post'], '/engagement/unsubscribe/{user}/{category}', [\App\Http\Controllers\EngagementPreferenceController::class, 'unsubscribe'])
        ->whereNumber('user')->where('category', '[a-z][a-z0-9_]*')->name('engagement.unsubscribe');
});

// External Contacts & Campaigns unsubscribe (signed per email, no sign-in, outside the locale prefix).
// The POST is RFC 8058 one-click (CSRF-exempt in bootstrap/app.php).
Route::middleware('throttle:engagement-public')->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])->group(function () {
    Route::match(['get', 'post'], '/outreach/unsubscribe/{delivery}', [\App\Http\Controllers\OutreachUnsubscribeController::class, 'handle'])
        ->whereNumber('delivery')->name('outreach.unsubscribe');
});

// All providers use the same unlocalized URL, including browser POST returns.
Route::match(['get', 'post'], '/callback/payment', \App\Http\Controllers\Payments\PaymentCallbackController::class)
    ->withoutMiddleware([\App\Http\Middleware\UseSellerWorkspace::class])
    ->middleware('throttle:60,1')->name('payment.callback');
Route::group(['prefix' => LaravelLocalization::setLocale(), 'middleware' => [
	'web',
	LaravelLocalizationRoutes::class,
	// No LocaleSessionRedirect/LocaleCookieRedirect: a URL without a locale
	// always opens in the default locale (Arabic), whatever was saved earlier.
	LaravelLocalizationRedirectFilter::class,
	LaravelLocalizationViewPath::class,
]], function () {





	/*
	|--------------------------------------------------------------------------
	| Website
	|--------------------------------------------------------------------------
	*/

	Route::get('/', \App\Http\Controllers\Front\HomeController::class)->name('home');
    Route::get('/home-option-1', [\App\Http\Controllers\Front\HomeController::class, 'optionOne'])->name('home.option-one');
    Route::view('/services', 'front.pages.services')->name('services');
	// Retired homepage designs: they were served as indexable 200 duplicates
	// of the homepage, so send them (and the older /amber alias, in one hop)
	// to the canonical homepage in the same locale. Names kept for old links.
	foreach (['yellow' => 'home.yellow', 'studio' => 'home.studio', 'amber' => 'home.amber'] as $retiredPath => $retiredName) {
		Route::get('/'.$retiredPath, function () {
			return redirect()->route('home', [], 301);
		})->name($retiredName);
	}

    foreach (array_keys(config('marketing-solutions')) as $solutionKey) {
        Route::view('/solutions/'.$solutionKey, 'front.pages.solutions.show', ['solutionKey' => $solutionKey])
            ->name('solutions.'.$solutionKey);
    }

    foreach (array_keys(config('marketing-products')) as $productKey) {
        Route::view('/product/'.$productKey, 'front.pages.products.show', ['productKey' => $productKey])
            ->name('product.'.$productKey);
    }

	// The old "marketplace" product page was retired; it was still indexed,
	// so keep the URL alive as a permanent redirect to the services page.
	Route::get('/product', function () {
		return redirect()->route('services', [], 301);
	})->name('product');


	// These are sections on the homepage itself (no standalone
	// product.ai-copilot / product.channels / product.tools views exist),
	// so route to the matching in-page anchor instead of a 404. Permanent:
	// these are legacy aliases, never link targets.
	Route::get('/ai-copilot', function () {
		return redirect(route('home') . '#ai-copilot', 301);
	})->name('ai-copilot');


	Route::get('/channels', function () {
		return redirect(route('home') . '#channels', 301);
	})->name('channels');


	Route::get('/tools', function () {
		return redirect(route('home') . '#tools', 301);
	})->name('tools');


	/*
	|--------------------------------------------------------------------------
	| Pricing
	|--------------------------------------------------------------------------
	*/

	Route::get('/pricing', \App\Http\Controllers\Front\PricingController::class)->name('pricing');


	/*
	|--------------------------------------------------------------------------
	| Company
	|--------------------------------------------------------------------------
	*/

	Route::get('/about', function () {
		return view('front.pages.about');
	})->name('about');


	Route::get('/contact', function () {
		return view('front.pages.contact');
	})->name('contact');


	/*
	|--------------------------------------------------------------------------
	| Resources
	|--------------------------------------------------------------------------
	*/

	// Legacy alias - link to route('contact') directly.
	Route::get('/help', function () {
		return redirect(route('contact') . '#support-faq', 301);
	})->name('help');


	/*
	|--------------------------------------------------------------------------
	| Legal
	|--------------------------------------------------------------------------
	*/

	Route::view('/privacy', 'front.pages.privacy')->name('privacy');

	Route::view('/terms', 'front.pages.terms')->name('terms');


	/*
	|--------------------------------------------------------------------------
	| Public post share preview - deliberately OUTSIDE the auth group below.
	| Snap's Creative Kit share flow (and any other social share button)
	| fetches this URL's og and snapchat meta tags server-side, with no
	| session cookie - if this required login it would just see a redirect
	| to /login and the share would show no image/caption at all. Only
	| exposes a post's own public-facing content (caption + first media
	| item), nothing account/owner-identifying.
	|--------------------------------------------------------------------------
	*/
	Route::get('share/posts/{post}', [PostController::class, 'sharePreview'])->name('posts.share');


	/*Route::view('/about', 'front.pages.about');
	Route::view('/services', 'front.pages.services');
	Route::get('/r2-upload', [\App\Http\Controllers\R2Controller::class, 'index']);
	Route::post('/r2-upload', [\App\Http\Controllers\R2Controller::class, 'upload'])->name('r2.upload');*/


	// Team invitation links work signed out: a new teammate sets a password on the
	// page itself (the private link proves the email); others sign in to accept.
	Route::prefix('workspaces')->name('seller-workspaces.')->controller(\App\Http\Controllers\Admin\SellerTeamController::class)->group(function () {
		Route::get('invitations/{token}', 'invitation')->name('invitation');
		Route::post('invitations/{token}', 'accept')->name('accept');
		Route::post('invitations/{token}/join', 'join')->middleware(['guest', 'throttle:10,1'])->name('join');
	});

	Route::middleware(['auth', 'active.user'])->group(function () {
        Route::prefix('workspaces')->name('seller-workspaces.')->group(function () {
            Route::get('/', [\App\Http\Controllers\WorkspaceController::class, 'index'])->name('index');
            Route::post('/', [\App\Http\Controllers\WorkspaceController::class, 'store'])->middleware('throttle:20,1')->name('store');
            Route::post('{workspace}/open', [\App\Http\Controllers\WorkspaceController::class, 'open'])->whereNumber('workspace')->name('open');
            Route::patch('{workspace}', [\App\Http\Controllers\WorkspaceController::class, 'update'])->whereNumber('workspace')->middleware('throttle:30,1')->name('update');
            Route::post('invitations/{member}/{action}', [\App\Http\Controllers\WorkspaceController::class, 'respond'])->whereNumber('member')->whereIn('action', ['accept', 'decline'])->name('respond');
        });
        Route::prefix('workspaces')->name('seller-workspaces.')->controller(\App\Http\Controllers\Admin\SellerTeamController::class)->group(function () {
            Route::post('leave', 'leave')->name('leave');
            Route::post('{member}/enter', 'enter')->name('enter');
        });
        // The welcome modal reached the person's screen (WelcomeExperience): it is not shown again.
        Route::post('/welcome/seen', function (\Illuminate\Http\Request $request, \App\Services\Onboarding\WelcomeExperience $welcome) {
            $welcome->seen($request->attributes->get('workspace_actor') ?? $request->user());

            return response()->noContent();
        })->middleware('throttle:20,1')->name('welcome.seen');
        Route::get('/dashboard', [\App\Http\Controllers\Admin\DashboardController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard/overview', [\App\Http\Controllers\Admin\DashboardController::class, 'overview'])->name('dashboard.overview');
        // JSON feeds for the admin subscriptions dashboard.
        Route::middleware('role:admin')->prefix('dashboard/subscriptions')->name('admin.dashboard.')->controller(\App\Http\Controllers\Admin\AdminDashboardController::class)->group(function () {
            Route::get('data', 'data')->name('data');
            Route::get('chart', 'chart')->name('chart');
            Route::get('subscribers', 'subscribers')->name('subscribers');
        });

        Route::middleware('role:admin')->group(function () {
            Route::post('coupons/{coupon}/restore', [\App\Http\Controllers\Team\CouponController::class, 'restore'])->withTrashed()->name('coupons.restore');
            Route::resource('coupons', \App\Http\Controllers\Team\CouponController::class)->except('show')->withTrashed(['edit', 'update']);
            Route::resource('employees', \App\Http\Controllers\Team\EmployeeController::class)->except(['show', 'destroy']);
            Route::resource('plans', \App\Http\Controllers\Team\PlanController::class)->except(['show', 'destroy']);
            Route::resource('package-features', \App\Http\Controllers\Team\PackageFeatureController::class)
                ->parameters(['package-features' => 'feature'])->except(['show', 'destroy']);
        });
        Route::get('/subscribers', [\App\Http\Controllers\Team\SubscriberController::class, 'index'])
            ->middleware('role:admin|customer_support')->name('subscribers.index');
        Route::get('/subscribers/data', [\App\Http\Controllers\Team\SubscriberController::class, 'data'])
            ->middleware('role:admin|customer_support')->name('subscribers.data');
        Route::get('/subscribers/{subscriber}/profile', [\App\Http\Controllers\Team\SubscriberController::class, 'profile'])
            ->whereNumber('subscriber')->middleware('role:admin|customer_support')->name('subscribers.profile');
        Route::get('/subscribers/{subscriber}/activity', [\App\Http\Controllers\Team\SubscriberController::class, 'activity'])
            ->whereNumber('subscriber')->middleware('role:admin|customer_support')->name('subscribers.activity');
        Route::get('/subscribers/{subscriber}/history', [\App\Http\Controllers\Team\SubscriberController::class, 'history'])
            ->whereNumber('subscriber')->middleware('role:admin|customer_support')->name('subscribers.history');
        Route::get('/subscribers/{subscriber}/changes', [\App\Http\Controllers\Team\SubscriberController::class, 'changeLog'])
            ->whereNumber('subscriber')->middleware('role:admin|customer_support')->name('subscribers.changes');
        Route::post('/subscribers/{subscriber}/subscription/code', [\App\Http\Controllers\Team\SubscriberController::class, 'requestChangeCode'])
            ->whereNumber('subscriber')->middleware(['role:admin', 'throttle:10,1'])->name('subscribers.subscription.code');
        Route::put('/subscribers/{subscriber}/subscription', [\App\Http\Controllers\Team\SubscriberController::class, 'updateSubscription'])
            ->whereNumber('subscriber')->middleware(['role:admin', 'throttle:20,1'])->name('subscribers.subscription.update');
        Route::get('/subscribers/{subscriber}', [\App\Http\Controllers\Team\SubscriberController::class, 'show'])
            ->whereNumber('subscriber')->middleware('role:admin|customer_support')->name('subscribers.show');
        // Team\TicketController (SupportTicket model) was a second, fully
        // parallel ticket implementation duplicating Admin\TicketController
        // (Ticket model, routes/web.php's 'support/tickets' group below) -
        // consolidated onto the latter (the audited, tested, actively-used
        // one) rather than maintaining two. A plain redirect covers old
        // bookmarks/muscle memory for the list/create pages; /tickets/{id}
        // and /tickets/{id}/replies are NOT redirected, since SupportTicket
        // and Ticket ids are different, unrelated sequences - a blind id
        // redirect there could point at the wrong ticket entirely.
        Route::redirect('/tickets', '/support/tickets');
        Route::redirect('/tickets/create', '/support/tickets/create');


		/*
		|--------------------------------------------------------------------------
		| DASHBOARD (NO SUBSCRIPTION REQUIRED)
		|--------------------------------------------------------------------------
		*/
		Route::middleware('seller')
			->name('admin.')
			->group(function () {
				/*
		|--------------------------------------------------------------------------
		| SUBSCRIPTION FLOW (ALWAYS ACCESSIBLE)
		|--------------------------------------------------------------------------
		*/
				// Sellers can manage plans without an active subscription.
				Route::get('/subscription/select', [SubscriptionController::class, 'select'])->name('subscription.select');
				Route::get('/subscription/plans', [SubscriptionController::class, 'plans'])->name('subscription.plans');
                Route::post('/subscription/coupon', [SubscriptionController::class, 'coupon'])->middleware('throttle:30,1')->name('subscription.coupon');
				Route::get('/subscription/checkout', [SubscriptionController::class, 'showCheckout'])->name('subscription.checkout');
				Route::post('/subscription/checkout', [SubscriptionController::class, 'checkoutProcess'])->name('subscription.checkout.process');
				Route::get('/subscription/checkout-data', [SubscriptionController::class, 'checkoutData'])->name('subscription.checkout.data');

			/*	Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout'])
					->name('subscription.checkout.process');*/
				Route::post('/subscription/activate', [SubscriptionController::class, 'activate']);
				// Cancel at period end / resume (SubscriptionRenewalService). The plan keeps running until its end date.
				Route::post('/subscription/cancel', [SubscriptionController::class, 'cancel'])->name('subscription.cancel');
				Route::post('/subscription/resume', [SubscriptionController::class, 'resume'])->name('subscription.resume');
                Route::resource('/profiles', ProfileController::class);
                Route::get('/subscription/usage', \App\Http\Controllers\Admin\PackageUsageController::class)->name('subscription.usage');
                Route::resource('seller-team', \App\Http\Controllers\Admin\SellerTeamController::class)
                    ->parameters(['seller-team' => 'member'])->only(['index', 'store', 'update', 'destroy']);

				// The old theme demo ("Customer Ratings") was never a CRM: send it to the real one.
				Route::get('/dashboard/crm', fn () => redirect()->route('admin.crm.overview', [], 301))
					->name('crm-dashboard');

				/*
				|--------------------------------------------------------------------------
				| SUPPORT: HELP CENTER (every seller's read-only window onto System FAQs)
				|--------------------------------------------------------------------------
				| Deliberately outside the ->middleware(['subscription']) group below -
				| a seller whose subscription lapsed should still be able to reach
				| support. See HelpCenterController's docblock.
				*/
				Route::get('help-center', [HelpCenterController::class, 'index'])->name('help-center.index');

				// AI Business Growth Intelligence (docs/growth-intelligence.md): part of onboarding, so no
				// plan or connected account is required.
				Route::prefix('growth-report')->name('growth.')->controller(\App\Http\Controllers\Admin\GrowthReportController::class)->group(function () {
					Route::get('/', 'show')->name('show');
					Route::post('/', 'start')->middleware('throttle:10,1')->name('start');
					Route::get('status', 'status')->middleware('throttle:90,1')->name('status');
				});
				// Level-1 "Ask AI" search over System FAQs - see
				// AiCopilotService::findBestSystemMatch()/HelpCenterController::
				// askAi() docblocks.
				Route::post('help-center/ask-ai', [HelpCenterController::class, 'askAi'])->name('help-center.ask-ai');
			});

		/*
		|--------------------------------------------------------------------------
		| SUPPORT: SYSTEM FAQ MANAGEMENT (admin role only)
		|--------------------------------------------------------------------------
		| Reproduced live: this used to sit inside the 'seller'-only group
		| above. EnsureSeller requires hasRole('seller') && !isTeamMember(),
		| and isTeamMember() = hasRole('admin') || hasRole('customer_support')
		| - so ANY admin account fails EnsureSeller and got a 403 before ever
		| reaching FaqController::authorizeAdmin()'s own (correct)
		| hasRole('admin') check. Net effect: the System FAQ management
		| screens these routes serve were completely unreachable for the
		| only role they're built for, even though the sidebar link
		| (@if(hasRole('admin'))) and the controller's own guard were both
		| already correct in isolation. role:admin here matches the exact
		| pattern already used for Employees/Plans above - the controller's
		| authorizeAdmin() stays in place as defense in depth, this just
		| fixes which requests are even allowed to reach it.
		*/
		Route::middleware('role:admin')
			->name('admin.')
			->group(function () {
				Route::get('faqs', [FaqController::class, 'index'])->name('faqs.index');
				Route::post('faqs', [FaqController::class, 'store'])->name('faqs.store');
				Route::put('faqs/{faq}', [FaqController::class, 'update'])->name('faqs.update');
				Route::delete('faqs/{faq}', [FaqController::class, 'destroy'])->name('faqs.destroy');
				Route::post('faqs/categories', [FaqController::class, 'storeCategory'])->name('faqs.categories.store');

				// Platform-wide API credentials (admin_settings - Gemini key,
				// every platform's client id/secret). Was in the seller +
				// subscription group: any subscribed seller could read/change
				// these global secrets, while admins (team members) were
				// blocked by EnsureSeller. Route names unchanged (admin.apis.*).
				Route::resource('/apis', AdminAPIController::class);

				// COMMUNICATION MANAGEMENT - platform email templates, branding and the
				// email log. Super administrators only (customer_support and sellers never).
				Route::prefix('platform-emails')->name('platform-emails.')->controller(\App\Http\Controllers\Admin\PlatformEmailTemplateController::class)->group(function () {
					Route::get('/', 'index')->name('index');
					Route::get('branding', 'branding')->name('branding');
					Route::put('branding', 'saveBranding')->name('branding.update');
					Route::get('logs', 'logs')->name('logs');
					Route::get('create', 'create')->name('create');
					Route::post('create', 'startCreate')->name('create.start');
					Route::get('{key}/{locale}', 'edit')->where('locale', 'en|ar')->name('edit');
					Route::post('{key}/{locale}/draft', 'saveDraft')->name('draft');
					Route::post('{key}/{locale}/publish', 'publish')->name('publish');
					Route::post('{key}/{locale}/reset', 'reset')->name('reset');
					Route::post('{key}/{locale}/duplicate', 'duplicate')->name('duplicate');
					Route::post('{key}/{locale}/toggle', 'toggle')->name('toggle');
					Route::post('{key}/{locale}/preview', 'preview')->middleware('throttle:platform-email-preview')->name('preview');
					Route::post('{key}/{locale}/test', 'test')->middleware('throttle:platform-email-test')->name('test');
					Route::get('{key}/{locale}/versions', 'versions')->name('versions');
					Route::post('{key}/{locale}/versions/{version}/restore', 'restore')->whereNumber('version')->name('restore');
				});

				// PLATFORM ENGAGEMENT - Socialeaz's own scheduled emails to its subscribers (weekly growth,
				// monthly kickoff, announcements). Platform administrator only: role:admin plus the
				// manage-platform-engagement gate. Separate from transactional emails and customers' Email Marketing.
				Route::prefix('platform-engagement')->name('platform-engagement.')->middleware('can:manage-platform-engagement')->group(function () {
					$E = 'App\\Http\\Controllers\\Admin\\PlatformEngagement\\';
					Route::get('/', $E.'OverviewController')->name('overview');

					Route::get('campaigns', [$E.'CampaignController', 'index'])->name('campaigns.index');
					Route::get('campaigns/create', [$E.'CampaignController', 'create'])->name('campaigns.create');
					Route::post('campaigns', [$E.'CampaignController', 'store'])->name('campaigns.store');
					Route::post('campaigns/estimate', [$E.'CampaignController', 'estimate'])->middleware('throttle:60,1')->name('campaigns.estimate');
					Route::get('campaigns/{campaign}', [$E.'CampaignController', 'show'])->whereNumber('campaign')->name('campaigns.show');
					Route::get('campaigns/{campaign}/edit', [$E.'CampaignController', 'edit'])->whereNumber('campaign')->name('campaigns.edit');
					Route::put('campaigns/{campaign}', [$E.'CampaignController', 'update'])->whereNumber('campaign')->name('campaigns.update');
					Route::delete('campaigns/{campaign}', [$E.'CampaignController', 'destroy'])->whereNumber('campaign')->name('campaigns.destroy');
					foreach (['activate', 'pause', 'archive', 'duplicate'] as $action) {
						Route::post('campaigns/{campaign}/'.$action, [$E.'CampaignController', $action])->whereNumber('campaign')->name('campaigns.'.$action);
					}
					Route::post('campaigns/{campaign}/run-now', [$E.'CampaignController', 'runNow'])->whereNumber('campaign')->name('campaigns.run-now');
					Route::get('campaigns/{campaign}/dry-run', [$E.'CampaignController', 'dryRun'])->whereNumber('campaign')->middleware('throttle:20,1')->name('campaigns.dry-run');
					Route::post('campaigns/{campaign}/test', [$E.'CampaignController', 'test'])->whereNumber('campaign')->middleware('throttle:engagement-test')->name('campaigns.test');

					Route::get('templates', [$E.'TemplateController', 'index'])->name('templates.index');
					Route::post('templates', [$E.'TemplateController', 'store'])->name('templates.store');
					Route::put('templates/{template}', [$E.'TemplateController', 'update'])->whereNumber('template')->name('templates.update');
					Route::post('templates/{template}/copy', [$E.'TemplateController', 'copy'])->whereNumber('template')->name('templates.copy');
					Route::delete('templates/{template}', [$E.'TemplateController', 'destroy'])->whereNumber('template')->name('templates.destroy');
					Route::get('templates/{template}/{locale}', [$E.'TemplateController', 'edit'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.edit');
					Route::post('templates/{template}/{locale}/draft', [$E.'TemplateController', 'saveDraft'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.draft');
					Route::post('templates/{template}/{locale}/publish', [$E.'TemplateController', 'publish'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.publish');
					Route::post('templates/{template}/{locale}/discard', [$E.'TemplateController', 'discard'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.discard');
					Route::post('templates/{template}/{locale}/duplicate', [$E.'TemplateController', 'duplicate'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.duplicate');
					Route::post('templates/{template}/{locale}/preview', [$E.'TemplateController', 'preview'])->whereNumber('template')->where('locale', 'en|ar')->middleware('throttle:platform-email-preview')->name('templates.preview');
					Route::post('templates/{template}/{locale}/test', [$E.'TemplateController', 'test'])->whereNumber('template')->where('locale', 'en|ar')->middleware('throttle:engagement-test')->name('templates.test');
					Route::get('templates/{template}/{locale}/versions', [$E.'TemplateController', 'versions'])->whereNumber('template')->where('locale', 'en|ar')->name('templates.versions');
					Route::post('templates/{template}/{locale}/versions/{version}/restore', [$E.'TemplateController', 'restore'])->whereNumber(['template', 'version'])->where('locale', 'en|ar')->name('templates.restore');

					Route::get('audience', [$E.'AudienceController', 'index'])->name('audience');
					Route::get('segments', [$E.'SegmentController', 'index'])->name('segments.index');
					Route::get('segments/create', [$E.'SegmentController', 'create'])->name('segments.create');
					Route::post('segments', [$E.'SegmentController', 'store'])->name('segments.store');
					Route::get('segments/{segment}/edit', [$E.'SegmentController', 'edit'])->whereNumber('segment')->name('segments.edit');
					Route::put('segments/{segment}', [$E.'SegmentController', 'update'])->whereNumber('segment')->name('segments.update');
					Route::delete('segments/{segment}', [$E.'SegmentController', 'destroy'])->whereNumber('segment')->name('segments.destroy');
					Route::post('audience/categories', [$E.'AudienceController', 'storeCategory'])->name('categories.store');
					Route::put('audience/categories/{category}', [$E.'AudienceController', 'updateCategory'])->whereNumber('category')->name('categories.update');
					Route::post('audience/suppressions', [$E.'AudienceController', 'suppress'])->name('suppressions.store');
					Route::delete('audience/suppressions', [$E.'AudienceController', 'unsuppress'])->name('suppressions.destroy');

					Route::get('executions', [$E.'ExecutionController', 'index'])->name('executions.index');
					Route::get('executions/{execution}', [$E.'ExecutionController', 'show'])->whereNumber('execution')->name('executions.show');

					Route::get('settings', [$E.'SettingsController', 'show'])->name('settings');
					Route::put('settings', [$E.'SettingsController', 'update'])->name('settings.update');
				});

				// EXTERNAL CONTACTS & CAMPAIGNS - business contacts imported from Excel/CSV and the outreach
				// campaigns sent to them. Separate from registered users (Platform Engagement), transactional
				// email and customers' Email Marketing. role:admin plus a granular outreach.* gate per action.
				Route::prefix('outreach')->name('outreach.')->middleware(['can:outreach.view', \App\Http\Middleware\KickOutreachWork::class])->group(function () {
					$O = 'App\\Http\\Controllers\\Admin\\Outreach\\';
					Route::get('/', $O.'OverviewController')->name('overview');

					Route::get('contacts', [$O.'ContactController', 'index'])->name('contacts.index');
					Route::post('contacts', [$O.'ContactController', 'store'])->middleware('can:outreach.manage')->name('contacts.store');
					Route::get('contacts/export', [$O.'ContactController', 'export'])->middleware(['can:outreach.export', 'throttle:10,1'])->name('contacts.export');
					Route::post('contacts/bulk', [$O.'ContactController', 'bulk'])->middleware('can:outreach.manage')->name('contacts.bulk');
					Route::get('contacts/{contact}', [$O.'ContactController', 'show'])->whereNumber('contact')->name('contacts.show');
					Route::put('contacts/{contact}', [$O.'ContactController', 'update'])->whereNumber('contact')->middleware('can:outreach.manage')->name('contacts.update');
					Route::delete('contacts/{contact}', [$O.'ContactController', 'destroy'])->whereNumber('contact')->middleware('can:outreach.manage')->name('contacts.destroy');
					Route::post('contacts/{contact}/suppression', [$O.'ContactController', 'suppression'])->whereNumber('contact')->middleware('can:outreach.manage')->name('contacts.suppression');

					Route::get('lists', [$O.'ListController', 'index'])->name('lists.index');
					Route::post('lists', [$O.'ListController', 'store'])->middleware('can:outreach.manage')->name('lists.store');
					Route::put('lists/{list}', [$O.'ListController', 'update'])->whereNumber('list')->middleware('can:outreach.manage')->name('lists.update');
					Route::delete('lists/{list}', [$O.'ListController', 'destroy'])->whereNumber('list')->middleware('can:outreach.manage')->name('lists.destroy');

					Route::get('imports', [$O.'ImportController', 'index'])->name('imports.index');
					Route::post('imports', [$O.'ImportController', 'store'])->middleware(['can:outreach.import', 'throttle:20,1'])->name('imports.store');
					Route::get('imports/{import}', [$O.'ImportController', 'show'])->whereNumber('import')->name('imports.show');
					Route::get('imports/{import}/status', [$O.'ImportController', 'status'])->whereNumber('import')->name('imports.status');
					Route::get('imports/{import}/report', [$O.'ImportController', 'report'])->whereNumber('import')->middleware('can:outreach.export')->name('imports.report');
					foreach (['remap', 'confirm', 'cancel', 'resume'] as $action) {
						Route::post('imports/{import}/'.$action, [$O.'ImportController', $action])->whereNumber('import')->middleware('can:outreach.import')->name('imports.'.$action);
					}

					Route::get('campaigns', [$O.'CampaignController', 'index'])->name('campaigns.index');
					Route::get('campaigns/create', [$O.'CampaignController', 'create'])->middleware('can:outreach.campaigns')->name('campaigns.create');
					Route::post('campaigns', [$O.'CampaignController', 'store'])->middleware('can:outreach.campaigns')->name('campaigns.store');
					Route::post('campaigns/estimate', [$O.'CampaignController', 'estimate'])->middleware(['can:outreach.campaigns', 'throttle:60,1'])->name('campaigns.estimate');
					Route::get('campaigns/{campaign}', [$O.'CampaignController', 'show'])->whereNumber('campaign')->name('campaigns.show');
					Route::get('campaigns/{campaign}/edit', [$O.'CampaignController', 'edit'])->whereNumber('campaign')->middleware('can:outreach.campaigns')->name('campaigns.edit');
					Route::put('campaigns/{campaign}', [$O.'CampaignController', 'update'])->whereNumber('campaign')->middleware('can:outreach.campaigns')->name('campaigns.update');
					Route::delete('campaigns/{campaign}', [$O.'CampaignController', 'destroy'])->whereNumber('campaign')->middleware('can:outreach.campaigns')->name('campaigns.destroy');
					Route::get('campaigns/{campaign}/preview', [$O.'CampaignController', 'preview'])->whereNumber('campaign')->name('campaigns.preview');
					Route::get('campaigns/{campaign}/status', [$O.'CampaignController', 'status'])->whereNumber('campaign')->name('campaigns.status');
					Route::get('campaigns/{campaign}/recipients', [$O.'CampaignController', 'recipients'])->whereNumber('campaign')->middleware('can:outreach.analytics')->name('campaigns.recipients');
					Route::post('campaigns/{campaign}/test', [$O.'CampaignController', 'test'])->whereNumber('campaign')->middleware(['can:outreach.campaigns', 'throttle:outreach-test'])->name('campaigns.test');
					foreach (['launch', 'unschedule', 'pause', 'resume', 'cancel', 'duplicate'] as $action) {
						Route::post('campaigns/{campaign}/'.$action, [$O.'CampaignController', $action])->whereNumber('campaign')->middleware('can:outreach.campaigns')->name('campaigns.'.$action);
					}
				});
			});

		/*
		|--------------------------------------------------------------------------
		| SUPPORT: SYSTEM A TICKETS (Admin\TicketController) - every seller
		| can file/view their own; admin/customer_support can view and
		| manage all.
		|--------------------------------------------------------------------------
		| Same routing bug as the FAQ group above, reproduced live the same
		| way: sat inside the 'seller'-only group, so no admin/
		| customer_support account could ever reach it even though
		| Admin\TicketController::index()/show()/updateStatus() already
		| correctly branch on hasRole('admin') in code (dead code until
		| now). Moved to the exact role:admin|customer_support|seller
		| pattern already used for Team\TicketController's routes above -
		| the actual per-ticket ownership check
		| (abort_unless($user->hasRole('admin') || $ticket->user_id ===
		| $user->id, 403), in TicketController::show()/storeMessage())
		| still lives in the controller; this only fixes which roles can
		| reach the controller at all.
		|
		| URI deliberately 'support/tickets', not 'tickets' - the plain
		| 'tickets' URI is already claimed by Team\TicketController's
		| resource route above (the separate "file a ticket to Socialeaz
		| support" flow the main seller sidebar also links to via
		| route('tickets.index')) - route names here are unchanged
		| (admin.tickets.index etc), only the middleware moved.
		*/
		/*
		| NOTIFICATIONS - every signed-in person (owners with or without an
		| active plan, teammates, support staff) reads and manages their OWN
		| notifications: billing and support notices must reach people even
		| when their plan lapsed. Items are always scoped to the real person.
		*/
		Route::name('admin.')->group(function () {
				Route::get('notifications', [NotificationController::class, 'index'])
				->name('notifications.index');
			// Unified notification center (platform notifications, config/notifications.php).
			Route::controller(\App\Http\Controllers\Admin\NotificationCenterController::class)->prefix('notifications')->name('notifications.')->group(function () {
				Route::get('center', 'page')->name('center');
				Route::get('feed', 'feed')->name('feed');
				Route::post('read-all', 'readAll')->name('read-all');
				Route::delete('read', 'clearRead')->name('clear-read');
				Route::get('settings', 'settings')->name('settings');
				Route::put('settings', 'saveSettings')->name('settings.update');
				Route::post('verification', 'resendVerification')->middleware('throttle:6,60')->name('verification');
				Route::patch('{userNotification}/read', 'read')->whereNumber('userNotification')->name('read');
				Route::delete('{userNotification}', 'dismiss')->whereNumber('userNotification')->name('dismiss');
				Route::get('{userNotification}/open', 'open')->whereNumber('userNotification')->name('open');
			});
		});

		Route::middleware('role:admin|customer_support|seller')
			->name('admin.')
			->group(function () {
				Route::get('support/tickets', [TicketController::class, 'index'])->name('tickets.index');
				Route::get('support/tickets/create', [TicketController::class, 'create'])->name('tickets.create');
				Route::post('support/tickets', [TicketController::class, 'store'])->name('tickets.store');
				Route::get('support/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
				Route::post('support/tickets/{ticket}/messages', [TicketController::class, 'storeMessage'])->name('tickets.messages.store');
				Route::patch('support/tickets/{ticket}/status', [TicketController::class, 'updateStatus'])->name('tickets.status');
			});


		/*
		|--------------------------------------------------------------------------
		| PROTECTED SAAS MODULES (SUBSCRIPTION REQUIRED)
		|--------------------------------------------------------------------------
		*/
		Route::middleware(['seller', 'subscription', 'package.feature'])
			->name('admin.')
			->group(function () {
				// MEDIA GALLERY - seller's reusable images/videos, shared by
				// the posts composer and the ads campaign forms. The raw
				// file stream (media-gallery.file) is registered outside
				// the localized group at the bottom of this file.
				// Navbar ⌘K search across the seller's own records.
				Route::get('search', \App\Http\Controllers\Admin\GlobalSearchController::class)->name('search');
				Route::get('media-gallery', [MediaGalleryController::class, 'index'])->name('media-gallery.index');
				Route::post('media-gallery', [MediaGalleryController::class, 'store'])->name('media-gallery.store');
				Route::delete('media-gallery/{mediaAsset}', [MediaGalleryController::class, 'destroy'])->name('media-gallery.destroy');

				// ADS
				Route::resource('/platform/ads', AdController::class);
				Route::get('ads/dashboard', [AdController::class, 'dashboard'])
					->name('ads.dashboard');
				// Live spend/results for the dashboard (Google Ads + ChatGPT Ads reporting).
				Route::get('ads/dashboard/performance', [AdController::class, 'performance'])
					->middleware('throttle:30,1')
					->name('ads.dashboard.performance');

				Route::get('ads/{platform}/redirect', [AdController::class, 'redirect'])
					->name('ads.redirect');

				Route::get('ads/{platform}/callback', [AdController::class, 'callback'])->name('ads.platform.callback');

				// Registered ahead of the resource route below so this
				// literal segment isn't swallowed by the resource's
				// GET ads/{platform}/campaigns/{campaign} (show) route,
				// which would otherwise treat "create-new" as a campaign ID.
				Route::get('ads/{platform}/campaigns/create-new', [AdCampaignController::class, 'createNew'])
					->name('ads.campaigns.create_new');

				// Registered before the resource route so "sync" isn't
				// matched as GET/POST campaigns/{campaign}. "Sync Now" on
				// the platform campaigns dashboard.
				Route::post('ads/{platform}/campaigns/sync', [AdCampaignController::class, 'sync'])
					->name('ads.campaigns.sync');
				Route::get('ads/{platform}/campaigns/insights', [AdCampaignController::class, 'insights'])
					->name('ads.campaigns.insights');
				Route::get('ads/{platform}/campaigns/performance', [AdCampaignController::class, 'performance'])
					->name('ads.campaigns.performance');
				// AI insights from the account's Meta insights (POST uses an AI credit - package_access ai_content).
				Route::get('ads/{platform}/campaigns/ai-insights', [AdCampaignController::class, 'aiInsights'])
					->name('ads.campaigns.ai-insights');
				// Performance reports: CSV export (data_export module) and scheduled emails.
				Route::get('ads/{platform}/campaigns/export', [\App\Http\Controllers\Admin\AdReportController::class, 'export'])
					->middleware('throttle:20,1')
					->name('ads.campaigns.export');
				Route::post('ads/{platform}/reports', [\App\Http\Controllers\Admin\AdReportController::class, 'store'])->name('ads.reports.store');
				Route::patch('ads/{platform}/reports/{id}', [\App\Http\Controllers\Admin\AdReportController::class, 'update'])->whereNumber('id')->name('ads.reports.update');
				Route::delete('ads/{platform}/reports/{id}', [\App\Http\Controllers\Admin\AdReportController::class, 'destroy'])->whereNumber('id')->name('ads.reports.destroy');
				Route::post('ads/{platform}/reports/{id}/send', [\App\Http\Controllers\Admin\AdReportController::class, 'send'])->whereNumber('id')
					->middleware('throttle:5,1')
					->name('ads.reports.send');
				Route::post('ads/{platform}/campaigns/ai-insights', [AdCampaignController::class, 'generateAiInsights'])
					->middleware('throttle:10,1')
					->name('ads.campaigns.ai-insights.generate');

				// Facebook campaign builder (FacebookCampaignBuilder): live
				// lookups for the wizard and the idempotent submit. Literal
				// "facebook/builder" segment, so no clash with {platform}.
				Route::prefix('ads/facebook/builder')->name('ads.facebook.builder.')
					->controller(\App\Http\Controllers\Admin\FacebookAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('campaigns', 'campaigns')->name('campaigns');
						Route::get('campaigns/{campaign}/adsets', 'adSets')->name('adsets')->where('campaign', '[0-9]+');
						Route::get('creatives', 'creatives')->name('creatives');
						Route::get('creatives/{creative}/preview', 'creativePreview')->name('creative_preview')->where('creative', '[0-9]+');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('pixels', 'pixels')->name('pixels');
						Route::get('apps', 'apps')->name('apps');
						Route::get('instagram-accounts', 'instagramAccounts')->name('instagram_accounts');
						Route::get('pages/{page}/lead-forms', 'leadForms')->name('lead_forms')->where('page', '[0-9]+');
						Route::get('targeting', 'targetingSearch')->name('targeting');
						Route::get('work', 'workSearch')->name('work');
						Route::get('locations', 'locations')->name('locations');
						Route::get('locales', 'locales')->name('locales');
						Route::post('estimate', 'estimate')->name('estimate')->middleware('throttle:30,1');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
						Route::put('campaigns/{campaign}', 'update')->name('update')->whereNumber('campaign')->middleware('throttle:20,1');
					});

				// TikTok campaign builder (TiktokCampaignBuilder): same pattern
				// as the Facebook builder above.
				Route::prefix('ads/tiktok/builder')->name('ads.tiktok.builder.')
					->controller(\App\Http\Controllers\Admin\TiktokAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('campaigns', 'campaigns')->name('campaigns');
						Route::get('spark-posts', 'sparkPosts')->name('spark_posts');
						Route::get('pixels', 'pixels')->name('pixels');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('apps', 'apps')->name('apps');
						Route::get('lead-forms', 'leadForms')->name('lead_forms');
						Route::get('locations', 'locations')->name('locations');
						Route::get('languages', 'languages')->name('languages');
						Route::get('interests', 'interests')->name('interests');
						Route::get('device-models', 'deviceModels')->name('device_models');
						Route::get('os-versions', 'osVersions')->name('os_versions');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
					});

				// X campaign builder (XCampaignBuilder): same pattern as the
				// Facebook and TikTok builders above.
				Route::prefix('ads/x/builder')->name('ads.x.builder.')
					->controller(\App\Http\Controllers\Admin\XAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('campaigns', 'campaigns')->name('campaigns');
						Route::get('tweets', 'tweets')->name('tweets');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('locations', 'locations')->name('locations');
						Route::get('languages', 'languages')->name('languages');
						Route::get('interests', 'interests')->name('interests');
						Route::get('conversations', 'conversations')->name('conversations');
						Route::get('events', 'events')->name('events');
						Route::get('platforms', 'platforms')->name('platforms');
						Route::get('devices', 'devices')->name('devices');
						Route::get('network-operators', 'networkOperators')->name('network_operators');
						Route::get('app-categories', 'appCategories')->name('app_categories');
						Route::post('users', 'users')->name('users')->middleware('throttle:30,1');
						Route::post('estimate', 'estimate')->name('estimate')->middleware('throttle:30,1');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
					});

				// Snapchat campaign builder (SnapchatCampaignBuilder): same
				// pattern as the builders above.
				Route::prefix('ads/snapchat/builder')->name('ads.snapchat.builder.')
					->controller(\App\Http\Controllers\Admin\SnapchatAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('campaigns', 'campaigns')->name('campaigns');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('countries', 'countries')->name('countries');
						Route::get('regions', 'regions')->name('regions');
						Route::get('languages', 'languages')->name('languages');
						Route::get('options/{type}', 'options')->name('options')->where('type', '[a-z_]+');
						Route::get('advanced-demographics', 'advancedDemographics')->name('advanced_demographics');
						Route::get('interests', 'interests')->name('interests');
						Route::get('os-versions', 'osVersions')->name('os_versions');
						Route::get('connection-types', 'connectionTypes')->name('connection_types');
						Route::post('estimate', 'estimate')->name('estimate')->middleware('throttle:30,1');
						Route::post('bid-estimate', 'bidEstimate')->name('bid_estimate')->middleware('throttle:30,1');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
					});

				// Pinterest campaign builder (PinterestCampaignBuilder): same
				// pattern as the builders above.
				Route::prefix('ads/pinterest/builder')->name('ads.pinterest.builder.')
					->controller(\App\Http\Controllers\Admin\PinterestAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('campaigns', 'campaigns')->name('campaigns');
						Route::get('boards', 'boards')->name('boards');
						Route::get('pins', 'pins')->name('pins');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('countries', 'countries')->name('countries');
						Route::get('options/{type}', 'options')->name('options')->where('type', '[a-z_]+');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
					});

				// Google campaign builder (GoogleCampaignBuilder): Search,
				// Display and Performance Max - same pattern as above.
				Route::prefix('ads/google/builder')->name('ads.google.builder.')
					->controller(\App\Http\Controllers\Admin\GoogleAdBuilderController::class)->group(function () {
						Route::get('bootstrap', 'bootstrap')->name('bootstrap');
						Route::get('locations', 'locations')->name('locations')->middleware('throttle:60,1');
						Route::get('languages', 'languages')->name('languages');
						Route::get('audiences', 'audiences')->name('audiences');
						Route::get('interests', 'interests')->name('interests');
						Route::get('topics', 'topics')->name('topics');
						Route::get('options/{type}', 'options')->name('options')->where('type', '[a-z_]+');
						Route::post('keyword-ideas', 'keywordIdeas')->name('keyword_ideas')->middleware('throttle:20,1');
						Route::post('submit', 'submit')->name('submit')->middleware('throttle:10,1');
						Route::put('campaigns/{campaign}', 'update')->name('update')->whereNumber('campaign')->middleware('throttle:20,1');
					});

				Route::resource('ads/{platform}/campaigns', AdCampaignController::class)
					->names('ads.campaigns');

				Route::post('ads/{platform}/campaigns/{id}/duplicate', [AdCampaignController::class, 'duplicate'])
					->middleware('throttle:10,1')
					->name('ads.campaigns.duplicate');
				Route::patch('ads/{platform}/campaigns/{id}/status', [AdCampaignController::class, 'updateStatus'])
					->name('ads.campaigns.status');

				Route::get('ads/{platform}/identities', [AdCampaignController::class, 'identities'])
					->name('ads.identities');


				// INTEGRATIONS - pixels/analytics/AI/ads services with a
				// pasted ID or API key each (no OAuth - see
				// Integration::getCredentialFieldsAttribute()), scoped per
				// user like everything else here.
				Route::get('integrations', [IntegrationController::class, 'index'])
					->name('integrations.index');
				Route::post('integrations/{integration}', [IntegrationController::class, 'store'])
					->name('integrations.store');
				Route::delete('integrations/connections/{userIntegration}', [IntegrationController::class, 'destroy'])
					->name('integrations.destroy');


				// POSTS
				Route::get('posts/{platform}/redirect', [PostController::class, 'redirect'])
					->name('posts.redirect');
				Route::get('posts/dashboard', [PostController::class, 'dashboard'])->defaults('_config', ['view' => 'admin.posts.dashboard'])->middleware('connected')->name('posts.dashboard');
				Route::get('posts/listing', [PostController::class, 'index_vue'])->middleware('connected')->name('posts.index');
				Route::get('posts/data', [PostController::class, 'index'])->name('posts.data');
				Route::get('posts/{post}/preview/{platform}', [PostController::class, 'preview'])->name('posts.preview');
				Route::post('posts/quick', [PostController::class, 'quickStore'])->name('posts.quick');
				// Post management (PostCapabilities decides what each platform allows).
				Route::post('posts/bulk-delete', [PostController::class, 'bulkDestroy'])->name('posts.bulk-destroy');
				Route::post('posts/{post}/state', [PostController::class, 'changeState'])->whereNumber('post')->middleware('throttle:30,1')->name('posts.state');
				Route::post('posts/sync', [PostController::class, 'syncFromPlatforms'])->middleware('throttle:6,1')->name('posts.sync');
				// New Vue-based Create Post page (PostComposer.vue) -
				// deliberately a separate route from admin.posts.create
				// (still fully intact below via Route::resource) rather
				// than replacing that page's Blade view outright - that
				// page is 2000+ lines with real, working pieces (the
				// WhatsApp Embedded Signup flow, for one) this redesign
				// doesn't attempt to carry over, and silently dropping
				// them wasn't part of what was asked. Submits to the same
				// admin.posts.store PostController::store() the legacy
				// page already uses.
				Route::get('posts/composer', [PostController::class, 'composer'])->middleware('connected')->name('posts.composer');
				Route::get('posts/pinterest/accounts/{account}/boards', [PostController::class, 'pinterestBoards'])->whereNumber('account')->middleware('throttle:30,1')->name('posts.pinterest.boards');
				Route::post('posts/generate-ai-content', [PostController::class, 'generateAiContent'])->name('posts.generate-ai-content');
				Route::post('posts/generate-ai-image', [PostController::class, 'generateAiImage'])->name('posts.generate-ai-image');
					Route::get('posts/{post}/quick-view', [PostController::class, 'quickView'])->name('posts.quick-view');
				Route::post('posts/listing/comments/{comment}/replies', [PostController::class, 'storeReply'])->name('posts.comments.reply');
				Route::post('posts/listing/{post}/comments', [PostController::class, 'storeComment'])->name('posts.comments.store');
				Route::get('posts', [PostController::class, 'dashboard'])->middleware('connected');
				// ->except(['index']) - an unrestricted Route::resource()
				// here auto-generates its own GET posts/index (named
				// posts.index, prefixed admin.posts.index by this group),
				// which is an exact duplicate of the intentional
				// posts.index above (posts/listing, PostController::
				// index_vue - the real Vue posts list page) and also
				// shadows the bare unnamed GET posts route right above
				// this line. Two routes with the identical final name
				// (admin.posts.index) isn't just "wrong one wins" -
				// php artisan route:cache throws a hard LogicException
				// and refuses to run at all with a real duplicate name,
				// confirmed live. create/store/show/edit/update/destroy
				// below are still genuinely used (see the comment near
				// posts/composer above) - only the accidental index
				// action is removed.
				Route::resource('posts', PostController::class)->except(['index']);
				Route::post('post-accounts/whatsapp', [PostAccountController::class, 'storeWhatsApp'])
					->name('post-accounts.whatsapp.store');
				Route::post('post-accounts/whatsapp/embedded', [PostAccountController::class, 'storeWhatsappEmbedded'])
					->name('post-accounts.whatsapp.embedded');

				Route::get('post-accounts/instagram/redirect', [PostAccountController::class, 'redirectInstagram'])
					->name('post-accounts.instagram.redirect');
				Route::get('post-accounts/instagram/callback', [PostAccountController::class, 'callbackInstagram'])
					->name('post-accounts.instagram.callback');
				Route::get('post-accounts/threads/redirect', [PostAccountController::class, 'redirectThreads'])
					->name('post-accounts.threads.redirect');
				Route::get('post-accounts/threads/callback', [PostAccountController::class, 'callbackThreads'])
					->name('post-accounts.threads.callback');
				// Was registered as 'post-accounts/tiktok/redirect' pointing
				// at redirectPinterest() - a copy/paste error. Since Laravel
				// dispatches to the first route matching a given method+URI,
				// and this was registered before the real TikTok redirect
				// route below, actually visiting /post-accounts/tiktok/redirect
				// in a browser silently ran Pinterest's redirect logic
				// instead - route('post-accounts.tiktok.redirect') (used to
				// build links/redirect_uri strings) still resolved correctly
				// by name, which is why this hid rather than erroring.
				Route::get('post-accounts/pinterest/redirect', [PostAccountController::class, 'redirectPinterest'])
					->name('post-accounts.pinterest.redirect');
				Route::get('post-accounts/pinterest/callback', [PostAccountController::class, 'callbackPinterest'])
					->name('post-accounts.pinterest.callback');
				Route::get('post-accounts/x/redirect', [PostAccountController::class, 'redirectX'])
					->name('post-accounts.x.redirect');
				Route::get('post-accounts/x/callback', [PostAccountController::class, 'callbackX'])
					->name('post-accounts.x.callback');
				Route::delete('post-accounts/{account}', [PostAccountController::class, 'destroy'])
					->name('post-accounts.destroy');
				// TikTok's real connect logic lives in SocialAuthService,
				// reached through SocialAccountController::redirect()/
				// callback() (see the "Unified combined-consent connect
				// flow" block below) - PostAccountController has never had
				// redirectTiktok()/callbackTiktok() methods. These two
				// routes were left pointing at those non-existent methods,
				// so hitting either 500'd with "Call to undefined method
				// PostAccountController::callbackTiktok()" - a real
				// production crash, since this callback URI
				// (SocialAuthService::callbackUrl()) is the exact
				// redirect_uri already registered with TikTok's Developer
				// Portal app, so every real TikTok connect attempt landed
				// here. The UI's "Connect TikTok" link already points at
				// admin.social-accounts.redirect directly, so
				// post-accounts.tiktok.redirect is effectively dead, but
				// it's routed correctly too rather than left as a second
				// landmine. Platform is bound via ->defaults() since
				// neither URI has a {platform} wildcard of its own.
				Route::get('post-accounts/tiktok/redirect', [SocialAccountController::class, 'redirect'])
					->name('post-accounts.tiktok.redirect')->defaults('platform', 'tiktok');
				Route::get('post-accounts/tiktok/callback', [SocialAccountController::class, 'callback'])
					->name('post-accounts.tiktok.callback')->defaults('platform', 'tiktok');
				// TikTok comments: account-holder authorization of the TikTok
				// for Business app (Accounts API) - see TiktokCommentsService.
				// The callback URL is registered under "TikTok account holder
				// redirect URL" in that app's developer portal.
				Route::get('post-accounts/tiktok/comments/redirect', [\App\Http\Controllers\Admin\TiktokCommentsController::class, 'redirect'])
					->name('post-accounts.tiktok.comments.redirect');
				Route::get('post-accounts/tiktok/comments/callback', [\App\Http\Controllers\Admin\TiktokCommentsController::class, 'callback'])
					->name('post-accounts.tiktok.comments.callback');
				// Unified combined-consent connect flow (posting + messaging +
				// ads scopes in one redirect) for Facebook, Google, LinkedIn,
				// and TikTok - the platforms whose OAuth model supports
				// requesting all three at once - see SocialAuthService. This
				// is now the ONLY connect route for these four platforms:
				// it replaced their separate post-accounts.*/messaging.auth.*
				// entries (removed below), since every account connected
				// through either used to upsert into the same social_accounts
				// row anyway. Every other platform keeps its existing
				// dedicated route, either because it has no combined-scope
				// option (TikTok Ads has its own separate OAuth app - see
				// ads.redirect) or because it's a genuinely different
				// product (Google Chat vs. YouTube/Business Profile).
				// CONNECTION HUB - connect each platform once for every
				// module (docs/connection-hub-design.md). Steps reuse the
				// callback URLs already registered with each provider.
				Route::get('connections', [ConnectionHubController::class, 'index'])
					->name('connections.index');
				Route::post('connections/wizard', [ConnectionHubController::class, 'startWizard'])
					->name('connections.wizard.start');
				Route::post('connections/wizard/skip', [ConnectionHubController::class, 'skipWizard'])
					->name('connections.wizard.skip');
				Route::delete('connections/wizard', [ConnectionHubController::class, 'finishWizard'])
					->name('connections.wizard.finish');
				Route::post('connections/openai/key', [ConnectionHubController::class, 'connectOpenAi'])
					->name('connections.openai.key');
				// One Google service (config/google_services.php): asks Google for
				// that service's scopes only, then runs the normal connect flow.
				// Registered first so 'google' doesn't fall into {platform}/connect/{step}.
				Route::get('connections/google/services/{service}/connect', [ConnectionHubController::class, 'connectGoogleService'])
					->name('connections.google.connect')
					->middleware('throttle:10,1');
				Route::get('connections/{platform}/connect/{step}', [ConnectionHubController::class, 'connect'])
					->name('connections.connect');
				// Pick capabilities -> planned provider consents, one at a
				// time (docs/connection-capabilities.md).
				Route::post('connections/flow/continue', [\App\Http\Controllers\Admin\ConnectionAuthorizationController::class, 'continueFlow'])
					->name('connections.flow.continue');
				Route::post('connections/flow/skip', [\App\Http\Controllers\Admin\ConnectionAuthorizationController::class, 'skip'])
					->name('connections.flow.skip');
				Route::post('connections/flow/cancel', [\App\Http\Controllers\Admin\ConnectionAuthorizationController::class, 'cancel'])
					->name('connections.flow.cancel');
				Route::post('connections/{platform}/plan', [\App\Http\Controllers\Admin\ConnectionAuthorizationController::class, 'plan'])
					->name('connections.plan')->where('platform', '[a-z]+');
				Route::post('connections/{platform}/authorize', [\App\Http\Controllers\Admin\ConnectionAuthorizationController::class, 'start'])
					->name('connections.authorize')->where('platform', '[a-z]+');
				Route::patch('connections/assets/{socialAccount}', [ConnectionHubController::class, 'updateAsset'])
					->name('connections.assets.update');
				Route::post('connections/{connection}/check', [ConnectionHubController::class, 'check'])
					->name('connections.check');
				Route::delete('connections/{connection}', [ConnectionHubController::class, 'disconnect'])
					->name('connections.disconnect');
				Route::get('social-accounts/{platform}/redirect', [SocialAccountController::class, 'redirect'])
					->name('social-accounts.redirect');
				Route::get('social-accounts/{platform}/callback', [SocialAccountController::class, 'callback'])
					->name('social-accounts.callback');

				// GOOGLE SUITE - Analytics & Insights: GA4 + Search Console
				// reporting on a read-only Google consent (GoogleDriver::ANALYTICS),
				// Google Ads results via the Ads Hub account, and PageSpeed
				// Insights (public API, no sign-in).
				// Gated by the google_analytics package module (package_access).
				Route::prefix('google')->name('google.')->group(function () {
					Route::controller(\App\Http\Controllers\Admin\GoogleSuite\GoogleSuiteController::class)->group(function () {
						Route::get('/', 'overview')->name('overview');
						Route::get('integrations', 'integrations')->name('integrations');
						Route::get('setup', 'setup')->name('setup');
						Route::get('connect', 'connect')->name('connect')->middleware('throttle:10,1');
						Route::get('connection-status', 'status')->name('status');
						Route::get('properties', 'properties')->name('properties');
						Route::get('analytics', 'analytics')->name('analytics');
						Route::get('search-console', 'searchConsole')->name('search-console');
						Route::get('advertising', 'advertising')->name('advertising');
						Route::get('website-performance', 'websitePerformance')->name('website-performance');
						Route::get('business-profile', 'businessProfile')->name('business-profile');
						Route::get('tag-manager', 'tagManager')->name('tag-manager');
						Route::get('reports', 'reports')->name('reports');
						Route::get('preferences', 'preferences')->name('preferences');
						Route::get('health', 'health')->name('health');
						Route::get('settings/{service}', 'settings')->name('settings')->whereIn('service', ['ga4', 'search-console']);
						Route::get('ads', 'ads')->name('ads');
					});
					Route::controller(\App\Http\Controllers\Admin\GoogleSuite\GoogleSuiteDataController::class)->group(function () {
						Route::delete('connection', 'disconnect')->name('disconnect');
						Route::prefix('api')->name('api.')->middleware('throttle:120,1')->group(function () {
							Route::get('overview', 'overview')->name('overview');
							Route::get('ga4', 'ga4')->name('ga4');
							Route::get('ga4/realtime', 'realtime')->name('realtime');
							Route::get('search-console', 'searchConsole')->name('search-console');
							Route::post('search-console/inspect', 'inspect')->name('inspect')->middleware('throttle:20,1');
							Route::get('google-ads', 'googleAds')->name('google-ads');
							Route::get('pagespeed', 'pageSpeed')->name('pagespeed')->middleware('throttle:12,1');
							Route::put('pagespeed/key', 'savePageSpeedKey')->name('pagespeed-key')->middleware('throttle:10,1');
							Route::delete('pagespeed/key', 'deletePageSpeedKey')->name('pagespeed-key.destroy')->middleware('throttle:10,1');
							Route::get('business-profile', 'businessProfile')->name('business-profile');
							Route::get('business-profile/reviews', 'businessProfileReviews')->name('business-profile.reviews');
							Route::post('business-profile/locations/sync', 'businessProfileSync')->name('business-profile.sync')->middleware('throttle:6,1');
							Route::put('business-profile/reply', 'businessProfileReply')->name('business-profile.reply')->middleware('throttle:30,1');
							Route::post('properties/sync', 'discover')->name('properties.sync')->middleware('throttle:10,1');
							Route::put('properties/selection', 'select')->name('properties.select');
							Route::put('preferences', 'preferences')->name('preferences');
							Route::post('refresh', 'refresh')->name('refresh')->middleware('throttle:6,1');
							Route::post('check', 'check')->name('check')->middleware('throttle:10,1');
							Route::get('reports/preview', 'reportPreview')->name('reports.preview');
							Route::get('reports/export', 'reportExport')->name('reports.export')->middleware('throttle:20,1');
						});
					});
				});

				Route::resource('categories', PostCategoryController::class);


				// CHATS - unified messaging inbox (Facebook Messenger,
				// Instagram Direct, WhatsApp, Telegram, X DMs)
				Route::get('chats/dashboard', [ChatController::class, 'dashboard'])
					->middleware('connected')
					->name('chats.dashboard');
				Route::get('platform/chats/{conversation}', [ChatController::class, 'show'])
					->name('chats.show');
				Route::post('platform/chats', [ChatController::class, 'store'])
					->name('chats.store');
				Route::patch('platform/chats/{conversation}/read', [ChatController::class, 'markRead'])
					->name('chats.read');
				Route::delete('platform/chats/{conversation}', [ChatController::class, 'destroy'])
					->name('chats.destroy');
				Route::patch('platform/chats/messages/{message}', [ChatController::class, 'updateMessage'])
					->name('chats.messages.update');
				Route::delete('platform/chats/messages/{message}', [ChatController::class, 'destroyMessage'])
					->name('chats.messages.destroy');

				// AI COPILOT - Phase 3 of the AI Copilot + FAQ + Ticket
				// System BRD. Scores a conversation's latest customer
				// message against the seller's own Knowledge Base - see
				// AiCopilotService/CopilotController docblocks for the
				// "suggests, never auto-sends" scope boundary.
				Route::post('platform/chats/{conversation}/copilot/find-answer', [CopilotController::class, 'findAnswer'])
					->name('chats.copilot.find-answer');
				Route::post('platform/copilot-messages/{copilotMessage}/feedback', [CopilotController::class, 'feedback'])
					->name('chats.copilot.feedback');
				// Hands a conversation back to the automatic AI Copilot
				// after a human agent's reply paused it - see
				// ChatController::store()'s ai_paused_at comment.
				Route::post('platform/chats/{conversation}/resume-ai', [ChatController::class, 'resumeAi'])
					->name('chats.resume-ai');

				// NOTIFICATION CENTER - combined unread Comments + Messages
				// badge/dropdown in the navbar. Conversation-type items reuse
				// chats.read above; comments needed their own mark-read route
				// since PostComment had no read-tracking before this.
				Route::patch('platform/comments/{comment}/read', [NotificationController::class, 'markCommentRead'])
					->name('comments.read');

				// CHATS - connected channel management (separate from the
				// conversations themselves)
				Route::get('chats/channels', [MessageChannelController::class, 'index'])
					->name('chats.channels');
				// Facebook Messenger connects through social-accounts.redirect
				// now (platform=facebook) - see the comment above that route.
				Route::get('messaging/auth/instagram/redirect', [MessageChannelController::class, 'redirectInstagram'])
					->name('messaging.auth.instagram.redirect');
				Route::get('messaging/auth/instagram/callback', [MessageChannelController::class, 'callbackInstagram'])
					->name('messaging.auth.instagram.callback');
				Route::get('messaging/auth/x/redirect', [MessageChannelController::class, 'redirectX'])
					->name('messaging.auth.x.redirect');
				Route::get('messaging/auth/x/callback', [MessageChannelController::class, 'callbackX'])
					->name('messaging.auth.x.callback');
				// TikTok comments callback (TiktokCommentsService): the redirect
				// URL the portal's "TikTok account holder authorization URL"
				// uses, so TikTok accepts it without a new portal entry. Only the
				// path is shared with the removed TikTok DM connect (flow #14).
				Route::get('messaging/auth/tiktok/callback', [\App\Http\Controllers\Admin\TiktokCommentsController::class, 'callback'])
					->name('post-accounts.tiktok.comments.portal-callback');
				// TikTok DM connect (audit flow #14) removed: it never received a
				// messaging scope (docs/connection-hub-design.md §6). TikTok
				// posting + ads connect through the Connection Hub.
				Route::post('messaging/channels/telegram', [MessageChannelController::class, 'storeTelegram'])
					->name('messaging.channels.telegram.store');
				Route::post('messaging/channels/line', [MessageChannelController::class, 'storeLine'])
					->name('messaging.channels.line.store');
				Route::post('messaging/channels/discord', [MessageChannelController::class, 'storeDiscord'])
					->name('messaging.channels.discord.store');
				Route::get('messaging/auth/discord/redirect', [MessageChannelController::class, 'redirectDiscord'])
					->name('messaging.auth.discord.redirect');
				Route::get('messaging/channels/discord', [MessageChannelController::class, 'callbackDiscord'])
					->name('messaging.channels.discord.callback');
				Route::post('messaging/channels/teams', [MessageChannelController::class, 'storeTeams'])
					->name('messaging.channels.teams.store');
				Route::post('messaging/channels/google-chat', [MessageChannelController::class, 'storeGoogleChat'])
					->name('messaging.channels.google_chat.store');
				Route::get('messaging/auth/google-chat/redirect', [MessageChannelController::class, 'redirectGoogleChatOAuth'])
					->name('messaging.auth.google_chat.redirect');
				Route::get('messaging/auth/google-chat/callback', [MessageChannelController::class, 'callbackGoogleChatOAuth'])
					->name('messaging.auth.google_chat.callback');
				Route::post('messaging/channels/matrix', [MessageChannelController::class, 'storeMatrix'])
					->name('messaging.channels.matrix.store');
				Route::post('messaging/auth/zalo/redirect', [MessageChannelController::class, 'redirectZalo'])
					->name('messaging.auth.zalo.redirect');
				Route::get('messaging/auth/zalo/callback', [MessageChannelController::class, 'callbackZalo'])
					->name('messaging.auth.zalo.callback');
				Route::get('messaging/auth/slack/redirect', [MessageChannelController::class, 'redirectSlack'])
					->name('messaging.auth.slack.redirect');
				Route::get('messaging/auth/slack/callback', [MessageChannelController::class, 'callbackSlack'])
					->name('messaging.auth.slack.callback');
				Route::delete('messaging/channels/{channel}', [MessageChannelController::class, 'destroy'])
					->name('messaging.channels.destroy');
				// Encrypted X Chat: the account owner's X Chat PIN, verified via
				// the XDK worker before it's stored (encrypted). See XChatKeyService.
				Route::post('messaging/channels/{channel}/x-chat', [MessageChannelController::class, 'enableXChat'])
					->middleware('throttle:5,1')
					->name('messaging.channels.x-chat.enable');
				Route::delete('messaging/channels/{channel}/x-chat', [MessageChannelController::class, 'disableXChat'])
					->name('messaging.channels.x-chat.disable');


				// COMMENTS
				Route::resource('/platform/comments', PostCommentController::class);
				Route::get('comments/dashboard', [PostCommentController::class, 'dashboard'])
					->middleware('connected')
					->name('comments.dashboard');


				// KNOWLEDGE BASE - seller's own business FAQ (Phase 2 of the
				// AI Copilot + FAQ + Ticket System BRD). Scoped to Auth::id()
				// throughout - see KnowledgeBaseController's docblock.
				Route::get('knowledge-base', [KnowledgeBaseController::class, 'index'])->name('knowledge-base.index');
				Route::post('knowledge-base', [KnowledgeBaseController::class, 'store'])->name('knowledge-base.store');
				Route::put('knowledge-base/{faq}', [KnowledgeBaseController::class, 'update'])->name('knowledge-base.update');
				Route::delete('knowledge-base/{faq}', [KnowledgeBaseController::class, 'destroy'])->name('knowledge-base.destroy');
				Route::post('knowledge-base/categories', [KnowledgeBaseController::class, 'storeCategory'])->name('knowledge-base.categories.store');
				Route::get('knowledge-base/export', [KnowledgeBaseController::class, 'export'])->name('knowledge-base.export');
				Route::post('knowledge-base/import', [KnowledgeBaseController::class, 'import'])->name('knowledge-base.import');
				Route::post('knowledge-base/bulk', [KnowledgeBaseController::class, 'bulk'])->name('knowledge-base.bulk');
				Route::post('knowledge-base/improve', [KnowledgeBaseController::class, 'improve'])->name('knowledge-base.improve');


				// AI COPILOT SETTINGS - per-seller on/off, auto-reply,
				// confidence thresholds, tone (Phase 4 of the AI Copilot +
				// FAQ + Ticket System BRD). See AiCopilotSettingController's
				// docblock.
				Route::get('ai-copilot/settings', [AiCopilotSettingController::class, 'index'])->name('ai-copilot.settings.index');
				Route::put('ai-copilot/settings', [AiCopilotSettingController::class, 'update'])->name('ai-copilot.settings.update');

				// BUSINESS PROFILE - structured facts (hours/policies/
				// contact) the AI Copilot checks before guessing. See
				// BusinessProfileFaqSyncService's docblock for how this
				// actually reaches AiCopilotService::findBestMatch().
				Route::get('ai-copilot/business-profile', [BusinessProfileController::class, 'edit'])->name('ai-copilot.business-profile.edit');
				Route::put('ai-copilot/business-profile', [BusinessProfileController::class, 'update'])->name('ai-copilot.business-profile.update');

				// KNOWLEDGE GAPS - questions the AI Copilot couldn't answer
				// (Phase 5). Populated by ProcessAiCopilotReply, never
				// created directly here. See KnowledgeGapController's
				// docblock for the "convert to FAQ always creates a draft"
				// rule.
				Route::get('ai-copilot/knowledge-gaps', [KnowledgeGapController::class, 'index'])->name('ai-copilot.knowledge-gaps.index');
				Route::post('ai-copilot/knowledge-gaps/{gap}/convert-to-faq', [KnowledgeGapController::class, 'convertToFaq'])->name('ai-copilot.knowledge-gaps.convert-to-faq');
				Route::post('ai-copilot/knowledge-gaps/{gap}/ignore', [KnowledgeGapController::class, 'ignore'])->name('ai-copilot.knowledge-gaps.ignore');
				Route::post('ai-copilot/knowledge-gaps/{gap}/under-review', [KnowledgeGapController::class, 'markUnderReview'])->name('ai-copilot.knowledge-gaps.under-review');
				Route::post('ai-copilot/knowledge-gaps/{gap}/resolve', [KnowledgeGapController::class, 'resolve'])->name('ai-copilot.knowledge-gaps.resolve');

				// AI COPILOT ANALYTICS - KPIs over the existing
				// copilot_messages audit trail, no new tracking.
				Route::get('ai-copilot/analytics', [AiCopilotAnalyticsController::class, 'index'])->name('ai-copilot.analytics.index');

				// CRM - workspace-scoped (App\Models\Crm\Concerns\BelongsToWorkspace).
				// Pages are Blade shells; data is JSON under crm/api. Access: the "crm"
				// package module + team permission (config/package_access.php).
				Route::prefix('crm')->name('crm.')->middleware('crm.workspace')->group(function () {
					Route::controller(\App\Http\Controllers\Admin\Crm\CrmPageController::class)->group(function () {
						Route::get('/', 'overview')->name('overview');
						Route::get('contacts', 'contacts')->name('contacts.index');
						Route::get('contacts/{contact}', 'contact')->whereNumber('contact')->name('contacts.show');
						Route::get('companies', 'companies')->name('companies.index');
						Route::get('companies/{company}', 'company')->whereNumber('company')->name('companies.show');
						Route::get('leads', 'leads')->name('leads.index');
						Route::get('leads/{lead}', 'lead')->whereNumber('lead')->name('leads.show');
						Route::get('deals/{deal}', 'deal')->whereNumber('deal')->name('deals.show');
						Route::get('insights', 'insights')->name('insights.index');
						Route::get('deals', 'deals')->name('deals.index');
						Route::get('activities', 'activities')->name('activities.index');
						Route::get('settings', 'settings')->name('settings.index');
						Route::get('automations', 'automations')->name('automations.index');
						Route::get('reports', 'reports')->name('reports.index');
					});
					Route::get('reports/export', [\App\Http\Controllers\Admin\Crm\ReportController::class, 'export'])->middleware('throttle:10,1,crm-export')->name('reports.export');
					Route::get('contacts/export', [\App\Http\Controllers\Admin\Crm\ContactController::class, 'export'])->middleware('throttle:10,1,crm-export')->name('contacts.export');
					Route::post('ai/contacts/{contact}/brief', [\App\Http\Controllers\Admin\Crm\CrmAiController::class, 'brief'])->whereNumber('contact')->middleware('throttle:10,1,crm-ai')->name('ai.brief');
					Route::post('ai/contacts/{contact}/ask', [\App\Http\Controllers\Admin\Crm\CrmAiController::class, 'askContact'])->whereNumber('contact')->middleware('throttle:10,1,crm-ai')->name('ai.ask-contact');
					Route::post('ai/leads/{lead}/qualify', [\App\Http\Controllers\Admin\Crm\CrmAiController::class, 'qualify'])->whereNumber('lead')->middleware('throttle:10,1,crm-ai')->name('ai.qualify');
					Route::post('ai/ask', [\App\Http\Controllers\Admin\Crm\CrmAiController::class, 'ask'])->middleware('throttle:10,1,crm-ai')->name('ai.ask');

					Route::prefix('api')->name('api.')->middleware('throttle:240,1,crm-api')->group(function () {
						Route::get('overview', [\App\Http\Controllers\Admin\Crm\CrmOverviewController::class, 'overview'])->name('overview');
						Route::get('search', [\App\Http\Controllers\Admin\Crm\CrmOverviewController::class, 'search'])->name('search');
						Route::get('insights', [\App\Http\Controllers\Admin\Crm\CrmOverviewController::class, 'insights'])->name('insights');
						Route::get('notifications', [\App\Http\Controllers\Admin\Crm\CrmOverviewController::class, 'notifications'])->name('notifications');
						Route::patch('notifications/{notification}/read', [\App\Http\Controllers\Admin\Crm\CrmOverviewController::class, 'readNotification'])->whereNumber('notification')->name('notifications.read');

						Route::controller(\App\Http\Controllers\Admin\Crm\ContactController::class)->group(function () {
							Route::get('contacts', 'index')->name('contacts.index');
							Route::post('contacts', 'store')->name('contacts.store');
							Route::get('contacts/duplicates', 'duplicates')->name('contacts.duplicates');
							Route::post('contacts/bulk', 'bulk')->name('contacts.bulk');
							Route::get('contacts/{contact}', 'show')->whereNumber('contact')->name('contacts.show');
							Route::put('contacts/{contact}', 'update')->whereNumber('contact')->name('contacts.update');
							Route::delete('contacts/{contact}', 'destroy')->whereNumber('contact')->name('contacts.destroy');
							Route::post('contacts/{contact}/activities', 'log')->whereNumber('contact')->name('contacts.log');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\CompanyController::class)->group(function () {
							Route::get('companies', 'index')->name('companies.index');
							Route::post('companies', 'store')->name('companies.store');
							Route::get('companies/{company}', 'show')->whereNumber('company')->name('companies.show');
							Route::put('companies/{company}', 'update')->whereNumber('company')->name('companies.update');
							Route::delete('companies/{company}', 'destroy')->whereNumber('company')->name('companies.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\LeadController::class)->group(function () {
							Route::get('leads', 'index')->name('leads.index');
							Route::post('leads', 'store')->name('leads.store');
							Route::post('leads/assign', 'assign')->name('leads.assign');
							Route::get('leads/{lead}', 'show')->whereNumber('lead')->name('leads.show');
							Route::patch('leads/{lead}', 'update')->whereNumber('lead')->name('leads.update');
							Route::post('leads/{lead}/convert', 'convert')->whereNumber('lead')->name('leads.convert');
							Route::post('leads/{lead}/disqualify', 'disqualify')->whereNumber('lead')->name('leads.disqualify');
							Route::delete('leads/{lead}', 'destroy')->whereNumber('lead')->name('leads.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\DealController::class)->group(function () {
							Route::get('deals', 'index')->name('deals.index');
							Route::post('deals', 'store')->name('deals.store');
							Route::get('deals/{deal}', 'show')->whereNumber('deal')->name('deals.show');
							Route::put('deals/{deal}', 'update')->whereNumber('deal')->name('deals.update');
							Route::post('deals/{deal}/move', 'move')->whereNumber('deal')->name('deals.move');
							Route::delete('deals/{deal}', 'destroy')->whereNumber('deal')->name('deals.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\ActivityController::class)->group(function () {
							Route::get('activities', 'index')->name('activities.index');
							Route::get('activities/team', 'team')->name('activities.team');
							Route::post('activities', 'store')->name('activities.store');
							Route::patch('activities/{activity}', 'update')->whereNumber('activity')->name('activities.update');
							Route::delete('activities/{activity}', 'destroy')->whereNumber('activity')->name('activities.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\PipelineController::class)->group(function () {
							Route::get('pipelines', 'index')->name('pipelines.index');
							Route::post('pipelines', 'store')->name('pipelines.store');
							Route::put('pipelines/{pipeline}', 'update')->whereNumber('pipeline')->name('pipelines.update');
							Route::delete('pipelines/{pipeline}', 'destroy')->whereNumber('pipeline')->name('pipelines.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\AutomationController::class)->group(function () {
							Route::get('automations', 'index')->name('automations.index');
							Route::post('automations', 'store')->name('automations.store');
							Route::post('automations/preview', 'preview')->name('automations.preview');
							Route::put('automations/{automation}', 'update')->whereNumber('automation')->name('automations.update');
							Route::post('automations/{automation}/toggle', 'toggle')->whereNumber('automation')->name('automations.toggle');
							Route::delete('automations/{automation}', 'destroy')->whereNumber('automation')->name('automations.destroy');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\ReportController::class)->group(function () {
							Route::get('reports/sales', 'sales')->name('reports.sales');
							Route::get('reports/sources', 'sources')->name('reports.sources');
							Route::get('reports/spend', 'spend')->middleware('throttle:12,1,crm-spend')->name('reports.spend');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\SettingsController::class)->group(function () {
							Route::get('settings', 'show')->name('settings.show');
							Route::put('settings', 'update')->name('settings.update');
							Route::get('settings/scoring', 'scoring')->name('settings.scoring');
							Route::get('settings/notifications', 'notifications')->name('settings.notifications');
							Route::put('settings/notifications', 'saveNotifications')->name('settings.notifications.update');
							Route::post('settings/scoring/rescore', 'rescore')->middleware('throttle:6,1,crm-rescore')->name('settings.rescore');
							Route::post('settings/capture/rotate', 'rotateCapture')->name('settings.capture.rotate');
							Route::post('settings/fields', 'storeField')->name('settings.fields.store');
							Route::put('settings/fields/{field}', 'updateField')->whereNumber('field')->name('settings.fields.update');
							Route::delete('settings/fields/{field}', 'destroyField')->whereNumber('field')->name('settings.fields.destroy');
							Route::post('settings/tags', 'tag')->name('settings.tags');
							Route::post('settings/leads', 'leads')->middleware('throttle:10,1,crm-lead-sync')->name('settings.leads');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\SegmentController::class)->group(function () {
							Route::get('segments', 'index')->name('segments.index');
							Route::post('segments', 'store')->name('segments.store');
							Route::delete('segments/{segment}', 'destroy')->whereNumber('segment')->name('segments.destroy');
							Route::post('segments/{segment}/email-list', 'toEmailList')->whereNumber('segment')->middleware('throttle:10,1,crm-email-list')->name('segments.email-list');
						});
						Route::controller(\App\Http\Controllers\Admin\Crm\ImportController::class)->group(function () {
							Route::post('contacts/import/preview', 'preview')->middleware('throttle:20,1,crm-import-preview')->name('contacts.import.preview');
							Route::post('contacts/import', 'run')->middleware('throttle:10,1,crm-import')->name('contacts.import.run');
							Route::get('contacts/duplicate-groups', 'duplicates')->name('contacts.duplicate-groups');
							Route::post('contacts/merge', 'merge')->name('contacts.merge');
						});
						Route::post('comments/{comment}/lead', [\App\Http\Controllers\Admin\Crm\CrmCommentController::class, 'lead'])->whereNumber('comment')->name('comments.lead');
						Route::controller(\App\Http\Controllers\Admin\Crm\CrmInboxController::class)->group(function () {
							Route::get('inbox/{conversation}', 'show')->whereNumber('conversation')->name('inbox.show');
							Route::post('inbox/{conversation}/link', 'link')->whereNumber('conversation')->name('inbox.link');
							Route::post('inbox/{conversation}/unlink', 'unlink')->whereNumber('conversation')->name('inbox.unlink');
							Route::post('inbox/{conversation}/activities', 'note')->whereNumber('conversation')->name('inbox.note');
						});
					});
				});


				// EMAIL MARKETING
				Route::get('email/dashboard', [EmailMarketingController::class, 'dashboard'])
					->name('email.dashboard');

				// Setup wizard - SendGrid subaccount -> domain -> DNS ->
				// sender -> ready. Plain synchronous forms (see
				// EmailSetupController's docblock for why, over a JS
				// stepper).
				Route::get('email/setup', [EmailSetupController::class, 'index'])->name('email.setup.index');
				Route::post('email/setup/subaccount', [EmailSetupController::class, 'provisionSubaccount'])->name('email.setup.subaccount');
				Route::post('email/setup/domain', [EmailSetupController::class, 'authenticateDomain'])->name('email.setup.domain');
				Route::post('email/setup/domain/{domain}/verify', [EmailSetupController::class, 'verifyDomain'])->name('email.setup.domain.verify');
				Route::post('email/setup/domain/{domain}/configure-dns', [EmailSetupController::class, 'configureDnsAutomatically'])->name('email.setup.domain.configureDns');
				Route::post('email/setup/sender', [EmailSetupController::class, 'createSender'])->name('email.setup.sender');
				Route::post('email/setup/sender/{sender}/refresh', [EmailSetupController::class, 'refreshSenderStatus'])->name('email.setup.sender.refresh');
				Route::post('email/setup/sender/{sender}/resend', [EmailSetupController::class, 'resendSenderVerification'])->name('email.setup.sender.resend');

				Route::resource('email/segments', EmailSegmentController::class)
					->only(['index', 'store', 'destroy'])
					->names('email.segments');

				Route::get('email/lists', [EmailListController::class, 'index'])->name('email.lists.index');
				Route::post('email/lists', [EmailListController::class, 'store'])->name('email.lists.store');
				Route::patch('email/lists/{list}', [EmailListController::class, 'update'])->name('email.lists.update');
				Route::delete('email/lists/{list}', [EmailListController::class, 'destroy'])->name('email.lists.destroy');

				Route::get('email/lists/{list}/subscribers', [EmailSubscriberController::class, 'index'])->name('email.lists.subscribers.index');
				Route::post('email/lists/{list}/subscribers', [EmailSubscriberController::class, 'store'])->name('email.lists.subscribers.store');
				Route::post('email/lists/{list}/subscribers/import', [EmailSubscriberController::class, 'import'])->name('email.lists.subscribers.import');
				Route::delete('email/lists/{list}/subscribers/{subscriber}', [EmailSubscriberController::class, 'destroy'])->name('email.lists.subscribers.destroy');

				Route::resource('email/templates', EmailTemplateController::class)
					->except(['show'])
					->names('email.templates');
				Route::post('email/templates/{template}/versions/{version}/restore', [EmailTemplateController::class, 'restoreVersion'])->name('email.templates.versions.restore');
				Route::post('email/templates/generate-ai', [EmailTemplateController::class, 'generateAiContent'])->name('email.templates.generateAi');
				Route::post('email/templates/upload-media', [EmailTemplateController::class, 'uploadMedia'])->name('email.templates.uploadMedia');
				Route::post('email/templates/upload-video', [EmailTemplateController::class, 'uploadVideo'])->name('email.templates.uploadVideo');
				Route::post('email/templates/{template}/autosave', [EmailTemplateController::class, 'autosave'])->name('email.templates.autosave');
				Route::post('email/templates/{template}/send-test', [EmailTemplateController::class, 'sendTestEmail'])->name('email.templates.sendTest');

				Route::resource('email/campaigns', EmailCampaignController::class)
					->except(['show'])
					->names('email.campaigns');
				Route::get('email/campaigns/{campaign}', [EmailCampaignController::class, 'show'])->name('email.campaigns.show');
				Route::post('email/campaigns/{campaign}/send', [EmailCampaignController::class, 'sendNow'])->name('email.campaigns.send');
				Route::get('email/campaigns/{campaign}/preflight', [EmailCampaignController::class, 'preflight'])->name('email.campaigns.preflight');
				Route::get('email/campaigns/{campaign}/export', [EmailCampaignController::class, 'exportReport'])->name('email.campaigns.export');
				Route::post('email/campaigns/{campaign}/duplicate', [EmailCampaignController::class, 'duplicate'])->name('email.campaigns.duplicate');
				Route::post('email/campaigns/suppression-groups', [EmailCampaignController::class, 'storeSuppressionGroup'])->name('email.campaigns.suppressionGroups.store');



			});
	});
	require __DIR__ . '/auth.php';
});

// Public unsubscribe link embedded in every campaign email - deliberately
// outside the LaravelLocalization group above so its URL is stable and
// never gains/loses a locale prefix depending on app config, since these
// links are baked into emails that may have already been sent. See
// EmailUnsubscribeController and the CSRF exemption in bootstrap/app.php.
// Media Gallery file stream - outside the LaravelLocalization group on
// purpose: LocaleCookieRedirect calls withCookie() on every response, which
// Symfony's StreamedResponse doesn't have. See MediaGalleryController::file().
Route::middleware(['auth', 'active.user', 'seller'])
	->get('media-gallery/{mediaAsset}/file', [MediaGalleryController::class, 'file'])
	->name('admin.media-gallery.file');

Route::get('/email/unsubscribe/{token}', [EmailUnsubscribeController::class, 'show'])->name('email.unsubscribe');
Route::post('/email/unsubscribe/{token}', [EmailUnsubscribeController::class, 'confirm'])->name('email.unsubscribe.confirm');
