<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use App\Http\Requests\Admin\PostRequest;
use App\Models\Post;
use App\Services\PostServices\MetaPostService;
use App\Services\PostServices\InstagramPostService;
use App\Services\PostServices\GooglePostService;
use App\Services\PostServices\YoutubePostService;
use App\Services\PostServices\TiktokPostService;
use App\Services\PostServices\XPostService;
use App\Services\PostServices\LinkedInPostService;
use App\Services\PostServices\WhatsAppPostService;
use App\Services\PostServices\ThreadsPostService;
use App\Services\PostServices\PinterestPostService;
use App\Models\PostCategory;
use App\Models\SocialAccount;
use App\Models\MediaAsset;
use App\Services\MediaAssetService;
use App\Models\PostMedia;
use App\Models\PostComment;
use App\Models\Messaging\Message;
use Illuminate\Support\Facades\DB;
use App\Models\Messaging\Conversation;
use App\Support\Gemini\RetryPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\PostServices\PostManager;
use App\Support\PostCapabilities;

class PostController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */

    protected $metaService, $instagramService, $googleService, $_config, $youtubeService, $tiktokService, $xService, $linkedinService, $whatsappService, $threadsService, $pinterestService, $nanoBananaAI;

    public function __construct(MetaPostService $metaService, InstagramPostService $instagramService, GooglePostService $googleService, YoutubePostService $youtubeService, TiktokPostService $tiktokService, XPostService $xService, LinkedInPostService $linkedinService, WhatsAppPostService $whatsappService, ThreadsPostService $threadsService, PinterestPostService $pinterestService)
    {
    //     session(['platform' => request()->platform ?? session('platform')]);

        $this->metaService = $metaService;
        $this->instagramService = $instagramService;
        $this->googleService = $googleService;
        $this->youtubeService = $youtubeService;
        $this->tiktokService = $tiktokService;
        $this->xService = $xService;
        $this->linkedinService = $linkedinService;
        $this->whatsappService = $whatsappService;
        $this->threadsService = $threadsService;
        $this->pinterestService = $pinterestService;
    //     $this->nanoBananaAI = $nanoBananaAI;
        $this->_config = request('_config');
     }
    /**
     * Display a listing of the resource.
     */
    public function dashboard(Request $request)
    {
        $userId = Auth::id();

        // ---- Date range filter (applies to posts/engagement below;
        // defaults to all-time when not provided) ----
        $dateFrom = $request->filled('from') ? \Carbon\Carbon::parse($request->query('from'))->startOfDay() : null;
        $dateTo   = $request->filled('to') ? \Carbon\Carbon::parse($request->query('to'))->endOfDay() : null;

        // ---- Accounts ----
        $accounts = SocialAccount::whereUserId($userId)->with('postDetails')->get();
        $accountsByPlatform = $accounts->groupBy('platform')->map->count();
        $totalFollowers = (int) $accounts->sum('followers_count');
        $totalAccountLikes = (int) $accounts->sum('likes_count');
        $totalMedia = (int) $accounts->sum(fn ($account) => (int) $account->media_count);

        // ---- Posts Query ----
        $postQuery = Post::where('user_id', $userId);
        if ($dateFrom && $dateTo) {
            $postQuery->whereBetween('created_at', [$dateFrom, $dateTo]);
        }
        // Status counts and engagement totals in one pass (was eleven queries;
        // same filters, and the same column collation for the status matches).
        $totals = (clone $postQuery)->toBase()->selectRaw(
            "COUNT(*) AS total,
            SUM(CASE WHEN status = 'published' THEN 1 END) AS published,
            SUM(CASE WHEN status = 'scheduled' THEN 1 END) AS scheduled,
            SUM(CASE WHEN status IN ('pending', 'PROCESSING', 'IN_PROGRESS') THEN 1 END) AS pending,
            SUM(CASE WHEN status = 'failed' THEN 1 END) AS failed,
            SUM(CASE WHEN status = 'draft' THEN 1 END) AS draft,
            SUM(likes) AS likes, SUM(shares) AS shares, SUM(views) AS views,
            SUM(impressions) AS impressions, SUM(reach) AS reach"
        )->first();
        $totalPosts     = (int) $totals->total;
        $publishedPosts = (int) $totals->published;
        $scheduledPosts = (int) $totals->scheduled;
        $pendingPosts   = (int) $totals->pending;
        $failedPosts    = (int) $totals->failed;
        $draftPosts     = (int) $totals->draft;

        // Engagement totals
        $totalLikes    = (int) $totals->likes;
        $totalComments = PostComment::whereHas('post', function($q) use ($userId) {
            $q->where('user_id', $userId);
        })->count();
        $totalShares      = (int) $totals->shares;
        $totalViews       = (int) $totals->views;
        $totalImpressions = (int) $totals->impressions;
        $totalReach       = (int) $totals->reach;

        // Chart series in one query per chart instead of one per bucket and
        // metric. Each bucket is a [start, end) created_at range, which matches
        // the whereMonth/whereYear and whereDate filters it replaces exactly
        // and stays portable (no YEAR()/DATE() functions) and index-friendly.
        $bucketTotals = function ($query, array $buckets, array $metrics): array {
            $select = [];
            $bindings = [];
            foreach ($buckets as $i => [$start, $end]) {
                foreach ($metrics as $alias => $expression) {
                    $select[] = "SUM(CASE WHEN created_at >= ? AND created_at < ? THEN {$expression} END) AS {$alias}_{$i}";
                    array_push($bindings, $start, $end);
                }
            }

            $row = (array) $query->toBase()->where('created_at', '>=', $buckets[0][0])
                ->selectRaw(implode(', ', $select), $bindings)->first();

            $aliases = array_keys($metrics);

            return array_map(
                fn ($i) => array_combine($aliases, array_map(fn ($alias) => (int) ($row["{$alias}_{$i}"] ?? 0), $aliases)),
                array_keys($buckets)
            );
        };
        $totalEngagement = $totalLikes + $totalComments + $totalShares + $totalViews;

        // ---- Categories with post counts ----
        $categories = PostCategory::where('user_id', $userId)
            ->withCount(['posts' => function ($q) {
                $q->where('status', 'published');
            }])
            ->orderBy('id', 'desc')
            ->get();
        // ---- Monthly data for charts (last 7 months) ----
        $months = [];
        $monthlyPostCounts = [];
        $monthlyLikes = [];
        $monthlyViews = [];
        $monthlyImpressions = [];
        $monthBuckets = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = now()->subMonths($i);
            $months[] = $date->format('M');
            $start = $date->copy()->startOfMonth();
            $monthBuckets[] = [$start, $start->copy()->addMonthNoOverflow()];
        }
        foreach ($bucketTotals(clone $postQuery, $monthBuckets, ['posts' => '1', 'likes' => 'likes', 'views' => 'views', 'impressions' => 'impressions']) as $month) {
            $monthlyPostCounts[]  = $month['posts'];
            $monthlyLikes[]       = $month['likes'];
            $monthlyViews[]       = $month['views'];
            $monthlyImpressions[] = $month['impressions'];
        }

        // Compute month-over-month growth for the "Growth" card
        $growthPercent = 0;
        if (count($monthlyPostCounts) >= 2) {
            $prev = $monthlyPostCounts[count($monthlyPostCounts) - 2];
            $curr = $monthlyPostCounts[count($monthlyPostCounts) - 1];
            $growthPercent = $prev > 0 ? round((($curr - $prev) / $prev) * 100, 1) : 0;
        }
    
        // ---- Recent comments (for Transactions list) ----
        $recentComments = PostComment::where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->limit(6)
            ->get();
    
        // ---- Additional: total comments count (for Payments card) ----
        $totalCommentsAll = PostComment::where('user_id', $userId)->count();

        // ---- Comments grouped by platform ----
        $commentsByPlatform = PostComment::where('user_id', $userId)
            ->selectRaw('platform, count(*) as total')
            ->groupBy('platform')
            ->pluck('total', 'platform');

        // ---- Latest inbound DMs across all connected channels ----
        $latestMessages = Message::whereHas('conversation.channel', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            })
            ->where('direction', 'inbound')
            ->with('conversation')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get();

        $totalMessages = Message::whereHas('conversation.channel', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        })->count();

        // ---- Engagement rate: (likes+comments+shares) / reach ----
        // Reach under 50 makes the ratio meaningless (a handful of test
        // engagements against near-zero reach produces absurd percentages
        // like 4000%+) - show it as unavailable rather than a misleading number.
        $engagementRate = $totalReach >= 50
            ? round((($totalLikes + $totalComments + $totalShares) / $totalReach) * 100, 2)
            : null;

        // ---- Upcoming scheduled posts ----
        // Every post is written with status 'pending' when queued (see
        // MetaPostService::store() etc.) and only flips to 'completed'/
        // 'failed' once social:publish-posts runs it - there is no
        // 'scheduled' status literal anywhere in the write path, so a
        // pending post with a future schedule_at IS the "scheduled" one.
        $upcomingPosts = Post::where('user_id', $userId)
            ->where('status', 'pending')
            ->whereNotNull('schedule_at')
            ->where('schedule_at', '>=', now())
            ->with(['socialAccount', 'media'])
            ->orderBy('schedule_at')
            ->limit(4)
            ->get();

        // ---- Last 7 days daily performance (for the tabbed chart) ----
        $dailyLabels = [];
        $dailyReach = [];
        $dailyEngagement = [];
        $dailyClicks = [];
        $dayBuckets = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $dailyLabels[] = $day->format('M d');
            $start = $day->copy()->startOfDay();
            $dayBuckets[] = [$start, $start->copy()->addDay()];
        }
        foreach ($bucketTotals(Post::where('user_id', $userId), $dayBuckets, ['reach' => 'reach', 'engagement' => 'likes + comments + shares', 'clicks' => 'clicks']) as $day) {
            $dailyReach[]      = $day['reach'];
            $dailyEngagement[] = $day['engagement'];
            $dailyClicks[]     = $day['clicks'];
        }

        // ---- Recent + top performing posts (for the two-column feed) ----
        $recentPosts = (clone $postQuery)->with(['socialAccount', 'media'])->latest()->limit(4)->get();
        $topPosts = (clone $postQuery)->with(['socialAccount', 'media'])
            ->orderByRaw('(likes + shares + comments + reach) DESC')
            ->limit(4)
            ->get();

        // ---- Content calendar (Monday-start month grid) ----
        $calendarMonth = $request->filled('cal')
            ? \Carbon\Carbon::createFromFormat('Y-m', $request->query('cal'))->startOfMonth()
            : now()->startOfMonth();
        // The grid shows whole weeks, so the trailing days of last month and
        // the leading days of next month are real, clickable cells too.
        $calendarGridStart = $calendarMonth->copy()->startOfWeek(\Carbon\Carbon::MONDAY);
        $calendarGridEnd = $calendarMonth->copy()->endOfMonth()->endOfWeek(\Carbon\Carbon::SUNDAY);

        // A content calendar has to key posts by the day they're actually
        // scheduled for, not the day the DB row was created - scheduling
        // something today for next Friday must show up on Friday's cell.
        // (published_at is listed in Post::$fillable but isn't a real
        // column, so "already published/no schedule" falls back to
        // created_at.)
        $calendarEffectiveDate = fn ($p) => $p->schedule_mode && $p->schedule_at
            ? $p->schedule_at
            : $p->created_at;

        // Every post is written as 'pending' when queued and flips to
        // 'completed'/'failed' once social:publish-posts runs it, so the
        // calendar buckets the raw statuses into the four legend states.
        $calendarStatusKey = fn ($status) => match (strtolower((string) $status)) {
            'completed', 'published' => 'published',
            'failed' => 'failed',
            // Not going out until approved: shown with drafts, never as scheduled.
            'draft', \App\Support\PostApproval::STATUS => 'draft',
            default => 'scheduled',
        };

        // Posts whose effective date falls in [$from, $to], with posts that
        // share a group_id (one quickStore() submission fanned out across
        // several platforms) collapsed into a single entry - the same
        // COALESCE(group_id, id) grouping buildPostsQuery() uses for the
        // main posts listing.
        $calendarEntriesBetween = function (\Carbon\Carbon $from, \Carbon\Carbon $to) use ($userId, $calendarEffectiveDate, $calendarStatusKey) {
            return Post::where('user_id', $userId)
                ->where(fn ($q) => $q->whereBetween('schedule_at', [$from, $to])->orWhereBetween('created_at', [$from, $to]))
                ->with('media', 'socialAccount')
                ->get()
                ->filter(fn ($p) => $calendarEffectiveDate($p)?->between($from, $to))
                ->sortBy($calendarEffectiveDate)
                ->groupBy(fn ($p) => $p->group_id ?? $p->id)
                ->map(function ($members) use ($calendarEffectiveDate, $calendarStatusKey) {
                    $post = $members->first();
                    $when = $calendarEffectiveDate($post);
                    $preview = dash_media_preview($post->media->first());

                    return [
                        'id' => $post->id,
                        'platform' => $post->platform,
                        'title' => $post->title ?: Str::limit(trim((string) $post->content) ?: __('admin.dashboard_page.no_caption'), 40),
                        'content' => Str::limit((string) $post->content, 160),
                        'status' => $calendarStatusKey($post->status),
                        'platforms' => $members->map(fn ($m) => [
                            'platform' => $m->platform,
                            'status' => $m->status,
                            'post_id' => $m->id,
                        ])->values()->all(),
                        'date' => $when->format('Y-m-d'),
                        'datetime' => $when->toIso8601String(),
                        'time' => $when->format('h:i A'),
                        'date_label' => $when->format('M d, Y'),
                        'thumb' => $preview && $preview['kind'] !== 'file' ? $preview['url'] : null,
                        'is_video' => ($preview['kind'] ?? null) === 'video',
                        'account_name' => $post->socialAccount->name ?? $post->socialAccount->username ?? null,
                        'engagement' => (int) $members->sum(fn ($m) => $m->likes + $m->comments + $m->shares),
                        'show_url' => route('admin.posts.show', $post->id),
                    ];
                })
                ->values();
        };

        $calendarEntries = $calendarEntriesBetween($calendarGridStart, $calendarGridEnd);
        $calendarPostsByDate = $calendarEntries->groupBy('date');

        // Month-over-month stat cards above the grid.
        $calendarMonthEntries = $calendarEntries->filter(fn ($e) => str_starts_with($e['date'], $calendarMonth->format('Y-m')))->values();
        $calendarPrevMonth = $calendarMonth->copy()->subMonthNoOverflow();
        $calendarPrevEntries = $calendarEntriesBetween($calendarPrevMonth->copy()->startOfMonth(), $calendarPrevMonth->copy()->endOfMonth());
        $calendarMetrics = fn ($entries) => [
            'total' => $entries->count(),
            'published' => $entries->where('status', 'published')->count(),
            'scheduled' => $entries->where('status', 'scheduled')->count(),
            'engagement' => (int) $entries->sum('engagement'),
        ];
        $calendarCurr = $calendarMetrics($calendarMonthEntries);
        $calendarPrev = $calendarMetrics($calendarPrevEntries);
        $calendarStats = collect($calendarCurr)->map(fn ($value, $key) => [
            'value' => $value,
            // null when there's nothing to compare against, rather than a
            // fabricated +100%.
            'change' => $calendarPrev[$key] > 0 ? round((($value - $calendarPrev[$key]) / $calendarPrev[$key]) * 100) : null,
        ])->all();

        // Right-hand panel tabs: this month's scheduled (soonest first) and
        // published (latest first) posts.
        $calendarScheduled = $calendarMonthEntries->where('status', 'scheduled')->values();

        // Hero chips: relative to today, not to the month the calendar shows.
        $heroNextWeek = $calendarEntriesBetween(now(), now()->addDays(7))->where('status', 'scheduled')->count();
        $heroFailed = $calendarEntriesBetween(now()->startOfMonth(), now()->endOfMonth())->where('status', 'failed')->count();
        $calendarPublished = $calendarMonthEntries->where('status', 'published')->sortByDesc('datetime')->values();

        // Posting-permitted accounts, for the calendar's "quick post" modal
        // platform picker - same has_posting_permission gate as the main
        // create page, so an ad-only account can't be selected here either.
        $postingAccounts = SocialAccount::where('user_id', $userId)
            ->usableFor('posting')
            ->get();

        // ---- Unread inbox count, for the header notification bell ----
        $totalUnreadMessages = Conversation::whereHas('channel', function ($q) use ($userId) {
            $q->where('user_id', $userId)->enabledFor('messaging');
        })->sum('unread_count');

        // ---- Week-over-week reach/engagement trend (real previous-7-days
        // comparison, not a fabricated percentage) - used on the stat cards ----
        $prevWeekReach = (int) Post::where('user_id', $userId)
            ->whereBetween('created_at', [now()->subDays(13), now()->subDays(7)])
            ->sum('reach');
        $prevWeekEngagement = (int) Post::where('user_id', $userId)
            ->whereBetween('created_at', [now()->subDays(13), now()->subDays(7)])
            ->sum(DB::raw('likes + comments + shares'));
        $currWeekReach = array_sum($dailyReach);
        $currWeekEngagement = array_sum($dailyEngagement);
        $reachChangePercent = $prevWeekReach > 0
            ? round((($currWeekReach - $prevWeekReach) / $prevWeekReach) * 100, 1)
            : null;
        $engagementChangePercent = $prevWeekEngagement > 0
            ? round((($currWeekEngagement - $prevWeekEngagement) / $prevWeekEngagement) * 100, 1)
            : null;

        return view($this->_config['view'], compact(
            'accountsByPlatform',
            'totalFollowers',
            'totalAccountLikes',
            'totalMedia',
            'totalPosts',
            'publishedPosts',
            'scheduledPosts',
            'pendingPosts',
            'failedPosts',
            'draftPosts',
            'totalLikes',
            'totalComments',
            'totalShares',
            'totalViews',
            'totalImpressions',
            'totalReach',
            'totalEngagement',
            'categories',
            'months',
            'monthlyPostCounts',
            'monthlyLikes',
            'monthlyViews',
            'monthlyImpressions',
            'growthPercent',
            'recentComments',
            'totalCommentsAll',
            'commentsByPlatform',
            'latestMessages',
            'totalMessages',
            'dateFrom',
            'dateTo',
            'engagementRate',
            'upcomingPosts',
            'dailyLabels',
            'dailyReach',
            'dailyEngagement',
            'dailyClicks',
            'calendarMonth',
            'calendarGridStart',
            'calendarGridEnd',
            'calendarEntries',
            'calendarPostsByDate',
            'calendarStats',
            'calendarScheduled',
            'calendarPublished',
            'heroNextWeek',
            'heroFailed',
            'recentPosts',
            'topPosts',
            'totalUnreadMessages',
            'reachChangePercent',
            'engagementChangePercent',
            'postingAccounts'
        ));
    }
    /**
     * JSON endpoint used by the posts dashboard for paginated/filtered listing.
     */
    public function index(Request $request)
    {
        $userId = Auth::id();
        $perPage = min((int) $request->input('per_page', 6), 50) ?: 6;

        $posts = $this->buildPostsQuery($request, $userId)->paginate($perPage);
        $platformsByPostId = $this->platformsForGroups($posts->getCollection(), $userId);

        $posts->through(fn ($post) => $this->formatPostSummary($post, $platformsByPostId[$post->id] ?? null));

        return response()->json([
            'data' => $posts->items(),
            'current_page' => $posts->currentPage(),
            'last_page' => $posts->lastPage(),
            'per_page' => $posts->perPage(),
            'total' => $posts->total(),
            'from' => $posts->firstItem(),
            'to' => $posts->lastItem(),
            'platform_counts' => $this->platformCounts($userId),
        ]);
    }

	public function index_vue(Request $request)
    {
        $userId = Auth::id();

        $platform = strtolower($request->platform) ?? 'facebook';
        if ($request->platform === null) {
            $platform = session('platform');
        }

        $platform = $platform ?? 'facebook';

        $posts = $this->buildPostsQuery($request, $userId)->paginate(6);
        $platformsByPostId = $this->platformsForGroups($posts->getCollection(), $userId);

        $posts->through(fn ($post) => $this->formatPostSummary($post, $platformsByPostId[$post->id] ?? null));

        $platformCounts = $this->platformCounts($userId);

        // Real connected accounts (name, username, avatar_url, platform)
        // for the "Create post" modal's picker, so it shows the actual
        // Page/Profile you're posting as instead of a bare platform logo.
        $postingAccounts = SocialAccount::where('user_id', $userId)
            ->usableFor('posting')
            ->get(['id', 'platform', 'name', 'username', 'avatar_url'])
            ->values();

        return view('admin.posts.index_vue', compact('posts', 'platform', 'platformCounts', 'postingAccounts'));
    }

    /**
     * Apply search/status/platform/sort filters shared by the listing
     * endpoints, and collapse every Post row sharing a group_id (one
     * PostController::quickStore() submission fanned out across several
     * platforms) down to a single representative row - the earliest one
     * created. COALESCE(group_id, id) treats every ungrouped post (created
     * before this grouping existed, or via the full composer's store(),
     * which doesn't set group_id) as its own group of one, so nothing
     * outside quick-post's multi-platform case changes shape. The other
     * posts in each group are re-attached afterwards by platformsForGroups().
     */
    private function buildPostsQuery(Request $request, int $userId)
    {
        $query = Post::with(['socialAccount.connection', 'media', 'user'])
            ->where('user_id', $userId)
            ->whereIn('id', function ($sub) use ($userId) {
                $sub->selectRaw('MIN(id)')
                    ->from('posts')
                    ->where('user_id', $userId)
                    ->groupBy(DB::raw('COALESCE(group_id, id)'));
            });

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%");
            });
        }

        // Filter by what the listing shows (PostCapabilities::state()), not raw
        // statuses: published posts are stored as 'completed', scheduled ones
        // as 'pending' with a future time.
        if ($status = strtolower((string) $request->input('status'))) {
            match ($status) {
                'published' => $query->whereIn('status', ['completed', 'published']),
                'scheduled' => $query->whereIn('status', ['pending', 'scheduled'])->where('schedule_mode', 1)->where('schedule_at', '>', now()),
                'pending' => $query->whereIn('status', ['pending', 'scheduled'])->where(fn ($q) => $q->where('schedule_mode', 0)->orWhereNull('schedule_at')->orWhere('schedule_at', '<=', now())),
                'processing' => $query->whereIn('status', ['processing', 'in_progress', 'PROCESSING', 'IN_PROGRESS']),
                default => $query->where('status', $status),
            };
        }

        if ($platform = $request->input('platform')) {
            $platform = strtolower($platform);

            // A grouped card should match if ANY platform in its batch was
            // published to the filtered platform, not just its
            // representative row.
            $query->where(function ($q) use ($platform, $userId) {
                $q->where('platform', $platform)
                    ->orWhereIn(DB::raw('COALESCE(group_id, id)'), function ($sub) use ($platform, $userId) {
                        $sub->select(DB::raw('COALESCE(group_id, id)'))
                            ->from('posts')
                            ->where('user_id', $userId)
                            ->where('platform', $platform);
                    });
            });
        }

        match ($request->input('sort')) {
            'oldest' => $query->orderBy('created_at', 'asc'),
            // Next to go out first; posts without a time after them.
            'schedule' => $query->orderByRaw('schedule_at IS NULL')->orderBy('schedule_at'),
            default => $query->orderBy('created_at', 'desc'),
        };

        return $query;
    }

    /**
     * For a page of representative Post rows, fetch every sibling post
     * sharing the same COALESCE(group_id, id) key (i.e. every platform a
     * single quick-post submission was published to), keyed by the
     * representative post's own id so formatPostSummary() can attach them.
     */
    private function platformsForGroups($posts, int $userId): array
    {
        $groupKeys = $posts->pluck('id')
            ->merge($posts->pluck('group_id')->filter())
            ->unique()
            ->values();

        if ($groupKeys->isEmpty()) {
            return [];
        }

        $siblings = Post::with('socialAccount.connection')
            ->where('user_id', $userId)
            ->where(function ($q) use ($groupKeys) {
                $q->whereIn('group_id', $groupKeys)
                    ->orWhereIn('id', $groupKeys);
            })
            ->get(['id', 'group_id', 'platform', 'status', 'post_url', 'post_id', 'social_account_id', 'schedule_mode', 'schedule_at', 'created_at', 'title', 'content']);

        $map = [];

        foreach ($posts as $post) {
            $key = $post->group_id ?? $post->id;

            $map[$post->id] = $siblings
                ->filter(fn ($sibling) => ($sibling->group_id ?? $sibling->id) === $key)
                ->map(fn ($sibling) => [
                    'platform_key'     => $sibling->platform,
                    'status'           => ucfirst($sibling->status ?? 'draft'),
                    'post_id'          => $sibling->id,
                    'post_url'         => $sibling->post_url,
                    // The actual connected Page/Profile this platform entry
                    // was published as - shown instead of a bare platform
                    // logo, same identity data the calendar's account
                    // picker uses.
                    'account_name'     => $sibling->socialAccount->name ?? $sibling->socialAccount->username ?? null,
                    'account_username' => $sibling->socialAccount->username ?? null,
                    'account_avatar'   => $sibling->socialAccount->avatar_url ?? null,
                ] + $this->managementFields($sibling))
                ->values()
                ->all();
        }

        return $map;
    }

    /**
     * Post counts per platform (plus a total) for the listing's platform tabs.
     * Intentionally ignores search/status/platform filters, matching the tabs'
     * job of showing totals across the whole account.
     */
    private function platformCounts(int $userId): array
    {
        $counts = Post::where('user_id', $userId)
            ->select('platform', DB::raw('count(*) as count'))
            ->groupBy('platform')
            ->pluck('count', 'platform');

        return [
            'all' => $counts->sum(),
            ...$counts->toArray(),
        ];
    }

    /**
     * Show a dedicated per-platform preview of a post, with a sidebar
     * to switch between the other connected platforms for the same post.
     * "Same post" = every Post row sharing this one's group_id (one
     * PostController::quickStore() submission fanned out across
     * platforms) - see buildPostsQuery()'s docblock for the same
     * COALESCE(group_id, id) grouping used by the listing. Every member is
     * sent to the view so PostPreview.vue can switch between platforms
     * instantly client-side with no reload/refetch.
     */
    public function preview($postId, $platform)
    {
        $post = $this->postWithPreviewRelations()
            ->where('user_id', Auth::id())
            ->find($postId);

        if (!$post) {
            return view('admin.posts.preview', [
                'postId' => $postId,
                'platform' => $platform,
                'post' => null,
                'groupPosts' => [],
            ]);
        }

        $this->refreshFacebookEngagementIfNeeded($post);
        $this->refreshInstagramCommentsIfNeeded($post);
        $this->refreshThreadsRepliesIfNeeded($post);
        $this->refreshTiktokCommentsIfNeeded($post);

        $groupKey = $post->group_id ?? $post->id;

        $groupPosts = $this->postWithPreviewRelations()
            ->where('user_id', Auth::id())
            ->where(function ($query) use ($groupKey) {
                $query->where('group_id', $groupKey)->orWhere('id', $groupKey);
            })
            ->get()
            ->each(function ($member) {
                $this->refreshFacebookEngagementIfNeeded($member);
                $this->refreshInstagramCommentsIfNeeded($member);
                $this->refreshThreadsRepliesIfNeeded($member);
                $this->refreshTiktokCommentsIfNeeded($member);
            })
            ->map(fn ($member) => $this->formatPostForPreview($member))
            ->values();

        return view('admin.posts.preview', [
            'postId' => $postId,
            'platform' => $platform,
            'post' => $this->formatPostForPreview($post),
            'groupPosts' => $groupPosts,
        ]);
    }

    /**
     * Public, unauthenticated share-preview page for a single post -
     * routes/web.php registers this OUTSIDE the auth middleware
     * deliberately. Snap's Creative Kit "Share to Snapchat" button (see
     * resources/js/components/posts/PostsDashboard.vue and
     * dashboard.blade.php's quick-post modal) points its data-share-url
     * here so Snap's servers can fetch og:image/og:title without a
     * session - the same reason any social share button needs a public
     * URL rather than the real admin.posts.show page. Deliberately
     * exposes only this one post's own public-facing content (caption +
     * first media item) - no owner/account data - and only for posts
     * that are public (Post::scopeShareable); anything else is a 404.
     * noindex: share-button crawlers ignore it, search engines must not
     * index a page per post.
     */
    public function sharePreview(int $postId)
    {
        $post = Post::with('media')->shareable()->findOrFail($postId);

        return response()->view('share.post', [
            'title' => Str::limit($post->content ?: 'SocialEaz post', 90),
            'description' => Str::limit($post->content ?: '', 200),
            'media' => $post->media->first(),
        ])->header('X-Robots-Tag', 'noindex');
    }

    /**
     * The relation set every preview() query needs, factored out so the
     * "requested post" lookup and the "rest of its group" lookup can't
     * silently drift apart.
     */
    private function postWithPreviewRelations()
    {
        return Post::with([
            'user',
            'socialAccount.connection',
            'media',
            'postComments' => function ($query) {
                $query->topLevel()->with('replies');
            },
        ]);
    }

    /**
     * Instagram's comment count often arrives before the comments
     * themselves are fetched/stored, so the preview backfills them lazily
     * the first time a given Instagram post is actually opened.
     */
    /**
     * Facebook sends no webhook for shares to people's own timelines,
     * TikTok none for counts at all and Instagram none for insights
     * (views, reach, saves, shares), so opening a published post's preview
     * re-reads its counts - at most every 5 minutes per post
     * (posts:sync-engagement covers the rest).
     */
    private function refreshFacebookEngagementIfNeeded(Post $post): void
    {
        $syncedAt = $post->platform_metadata['engagement_synced_at'] ?? null;

        $service = match (strtolower($post->platform)) {
            'facebook' => $this->metaService,
            'instagram' => $this->instagramService,
            'tiktok' => $this->tiktokService,
            'linkedin' => $this->linkedinService,
            'pinterest' => $this->pinterestService,
            default => null,
        };

        if (
            $service
            && $post->post_id
            && in_array(strtolower((string) $post->status), ['completed', 'published'], true)
            && (! $syncedAt || \Carbon\Carbon::parse($syncedAt)->lt(now()->subMinutes(5)))
        ) {
            $service->syncEngagement($post);
            // The sync may have imported comments (LinkedIn): show them on this view, not the next.
            $post->load(['media', 'postComments' => fn ($query) => $query->topLevel()->with('replies')]);
        }
    }

    /**
     * Threads replies made before the webhook was live (or that it missed):
     * re-read the conversation at most every 5 minutes per post.
     */
    private function refreshThreadsRepliesIfNeeded(Post $post): void
    {
        $syncedAt = $post->platform_metadata['replies_synced_at'] ?? null;

        if (
            strtolower($post->platform) === 'threads'
            && ctype_digit((string) $post->post_id)
            && in_array(strtolower((string) $post->status), ['completed', 'published'], true)
            && (! $syncedAt || \Carbon\Carbon::parse($syncedAt)->lt(now()->subMinutes(5)))
        ) {
            $this->threadsService->importReplies($post);
            $post->forceFill(['platform_metadata' => array_merge($post->platform_metadata ?? [], ['replies_synced_at' => now()->toIso8601String()])])->save();
            $post->load(['postComments' => fn ($query) => $query->topLevel()->with('replies')]);
        }
    }

    /**
     * TikTok sends no comment webhook (neither the Content Posting app nor the
     * Business comments API pushes comments): the hourly tiktok:sync-comments
     * pulls them, and opening a post re-reads them - at most every 5 minutes.
     */
    private function refreshTiktokCommentsIfNeeded(Post $post): void
    {
        $syncedAt = $post->platform_metadata['comments_synced_at'] ?? $post->platform_metadata['comments_checked_at'] ?? null;

        if (
            strtolower($post->platform) === 'tiktok'
            && in_array(strtolower((string) $post->status), ['completed', 'published'], true)
            && (! $syncedAt || \Carbon\Carbon::parse($syncedAt)->lt(now()->subMinutes(5)))
        ) {
            rescue(fn () => app(\App\Services\PostServices\TiktokCommentsService::class)->syncComments($post), null, false);
            $post->refresh();
            $post->load(['postComments' => fn ($query) => $query->topLevel()->with('replies')]);
        }
    }

    private function refreshInstagramCommentsIfNeeded(Post $post): void
    {
        if (
            strtolower($post->platform) === 'instagram'
            // None imported yet, or Instagram now reports more (the
            // engagement refresh just above updated the count).
            && (int) ($post->comments ?? 0) > $post->postComments->sum(fn ($comment) => 1 + $comment->replies->count())
            && (! ($syncedAt = $post->platform_metadata['comments_synced_at'] ?? null) || \Carbon\Carbon::parse($syncedAt)->lt(now()->subMinutes(5)))
        ) {
            $this->instagramService->fetchComments($post);
            $post->forceFill(['platform_metadata' => array_merge($post->platform_metadata ?? [], ['comments_synced_at' => now()->toIso8601String()])])->save();

            $post->load(['postComments' => function ($query) {
                $query->topLevel()->with('replies');
            }]);
        }
    }

    /**
     * Publish a reply to an existing comment on its connected platform and
     * store the resulting reply, used by the preview page's comment threads.
     */
    public function storeReply(Request $request, PostComment $comment)
    {
        $request->validate([
            'content' => 'required|string|max:2000',
        ]);

        if (!$comment->post || $comment->post->user_id !== Auth::id()) {
            abort(403);
        }

        // Seeded/demo comments have no real counterpart on the platform, so
        // there's nothing to publish a live reply to — just store it locally.
        if (str_starts_with((string) $comment->comment_id, 'seed_')) {
            $reply = PostComment::create([
                'platform' => $comment->platform,
                'comment_id' => 'seed_' . Str::random(12),
                'parent_comment_id' => $comment->id,
                'social_account_id' => $comment->social_account_id,
                'post_id' => $comment->post_id,
                'user_id' => Auth::id(),
                'user_name' => Auth::user()->name ?? 'Support',
                'content' => $request->input('content'),
                'is_reply' => true,
                'sender_type' => 'support',
                'status' => 'approved',
                'posted_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'reply' => $this->formatCommentNode($reply),
            ]);
        }

        $service = $this->resolvePlatformService($comment->platform);

        if (!$service) {
            return response()->json([
                'success' => false,
                'message' => "Unsupported platform: {$comment->platform}",
            ], 422);
        }

        $result = $service->publishComment(['body' => $request->input('content')], $comment, 'reply');

        if (!($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Failed to publish reply.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'reply' => $this->formatCommentNode($result['data']),
        ]);
    }

    /**
     * Publish a new top-level comment on a post, as the business, through
     * the platform's service (publishComment(..., 'comment')).
     */
    public function storeComment(Request $request, Post $post)
    {
        $request->validate([
            'content' => 'required|string|max:2000',
        ]);

        if ($post->user_id !== Auth::id()) {
            abort(403);
        }

        // $comment = PostComment::create([
        //     'platform' => $post->platform,
        //     'comment_id' => 'seed_' . Str::random(12),
        //     'parent_comment_id' => null,
        //     'social_account_id' => $post->social_account_id,
        //     'post_id' => $post->id,
        //     'user_id' => Auth::id(),
        //     'user_name' => Auth::user()->name ?? 'Support',
        //     'content' => $request->input('content'),
        //     'is_reply' => false,
        //     'sender_type' => 'support',
        //     'status' => 'approved',
        //     'posted_at' => now(),
        // ]);

        $service = $this->resolvePlatformService($post->platform);

        if (!$service) {
            return response()->json([
                'success' => false,
                'message' => "Unsupported platform: {$post->platform}",
            ], 422);
        }

        $result = $service->publishComment(['body' => $request->input('content')], $post, 'comment');

        if (!($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Failed to publish comment.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'] ?? 'Comment published.',
            'comment' => $this->formatCommentNode($result['data']->load('replies')),
        ]);
    }

    /**
     * Map a post/comment's platform key to its publishing service.
     */
    private function resolvePlatformService(string $platform)
    {
        return match (strtolower($platform)) {
            'facebook' => $this->metaService,
            'instagram' => $this->instagramService,
            'google' => $this->googleService,
            'youtube' => $this->youtubeService,
            'x' => $this->xService,
            'linkedin' => $this->linkedinService,
            'tiktok' => $this->tiktokService,
            'threads' => $this->threadsService,
            default => null,
        };
    }

    /**
     * Resolve a post's media-driven display type.
     */
    private function resolvePostType(Post $post): string
    {
        $mediaCount = $post->media->count();

        if ($mediaCount > 1) {
            return 'carousel';
        }

        if ($mediaCount === 1) {
            return $post->media->first()->media_type === 'video' ? 'video' : 'image';
        }

        return 'text';
    }

    /**
     * Shape a post + its relations into the format the Vue dashboard/preview expect.
     */
    /**
     * @param array|null $platforms Every platform this post's quick-post
     *   batch was published to (from platformsForGroups()) - one entry per
     *   {platform_key, status, post_id, post_url}. Falls back to a single
     *   entry built from $post itself for callers (e.g. show()) that never
     *   grouped, so this stays a safe default rather than a breaking change.
     */
    private function formatPostSummary(Post $post, ?array $platforms = null): array
    {
        $type = $this->resolvePostType($post);
        $primaryMedia = $post->media->first();

        $platforms ??= [[
            'platform_key'     => $post->platform,
            'status'           => ucfirst($post->status ?? 'draft'),
            'post_id'          => $post->id,
            'post_url'         => $post->post_url,
            'account_name'     => $post->socialAccount->name ?? $post->socialAccount->username ?? null,
            'account_username' => $post->socialAccount->username ?? null,
            'account_avatar'   => $post->socialAccount->avatar_url ?? null,
        ] + $this->managementFields($post)];

        return [
            'id' => $post->id,
            'platform_key' => $post->platform,
            'platforms' => $platforms,
            'type' => $type,
            'status' => ucfirst($post->status ?? 'draft'),
            'title' => $post->title ?: (Str::limit($post->content ?? '', 60) ?: 'Untitled Post'),
            'content' => $post->content,
            'image' => in_array($type, ['image', 'carousel']) ? ($primaryMedia->media_url ?? null) : null,
            'thumbnail' => $type === 'video' ? ($primaryMedia->thumbnail_url ?? null) : null,
            'video' => $type === 'video' ? ($primaryMedia->media_url ?? null) : null,
            'likes' => (int) ($post->likes ?? 0),
            'comments' => (int) ($post->comments ?? 0),
            'shares' => (int) ($post->shares ?? 0),
            'views' => (int) ($post->views ?? 0),
            'author' => $post->user->name ?? 'You',
            'created_at' => optional($post->created_at)->format('Y-m-d'),
            'account_name' => $post->socialAccount->name ?? $post->socialAccount->username ?? null,
            'account_handle' => $post->socialAccount->username ? '@' . $post->socialAccount->username : null,
        ];
    }

    /**
     * Shape a single comment (and its replies) for the preview page.
     */
    private function formatCommentNode(PostComment $comment): array
    {
        return [
            'id' => $comment->id,
            'author' => $comment->user_name ?: ($comment->user->name ?? 'User'),
            'avatar' => $comment->user_avatar_url,
            'content' => $comment->content,
            'timeAgo' => optional($comment->posted_at ?? $comment->created_at)->diffForHumans(),
            'likes' => (int) ($comment->likes ?? 0),
            'isOwn' => $comment->sender_type === 'support',
            // Only a real score earns a pill; unscored comments show none.
            'sentiment' => $comment->getRawOriginal('sentiment_score') !== null ? $comment->sentiment_label : null,
            'replies' => $comment->replies->map(fn ($reply) => [
                'author' => $reply->user_name ?: ($reply->user->name ?? 'User'),
                'avatar' => $reply->user_avatar_url,
                'content' => $reply->content,
                'timeAgo' => optional($reply->posted_at ?? $reply->created_at)->diffForHumans(),
                'likes' => (int) ($reply->likes ?? 0),
                'isOwn' => $reply->sender_type === 'support',
            ])->values(),
        ];
    }

    /**
     * Shape a post for the dedicated preview page, including engagement + comments.
     */
    private function formatPostForPreview(Post $post): array
    {
        $summary = $this->formatPostSummary($post);

        $summary['platform_url'] = $post->platform_url;
        $summary['raw_status'] = strtolower((string) $post->status);
        $summary['error_message'] = $post->status === 'failed' ? $post->error_message : null;
        // Why some counts couldn't be read (e.g. a LinkedIn permission), so a 0 isn't mistaken for no engagement.
        $syncErrors = array_filter((array) ($post->platform_metadata['engagement_errors'] ?? []));
        $summary['sync_note'] = $syncErrors ? 'Some figures couldn’t be read: ' . \Illuminate\Support\Str::limit(implode(' ', $syncErrors), 300) : null;
        $summary['account_avatar'] = $post->socialAccount->avatar_url ?? null;
        $summary['created_label'] = optional($post->created_at)->format('M j, Y · g:i A');
        $summary['scheduled_label'] = $post->schedule_mode && $post->schedule_at
            ? $post->schedule_at->format('M j, Y · g:i A')
            : null;
        // Every attachment, so carousels can be paged through (image/thumbnail
        // above only carry the first one).
        // TikTok's API gives no playable video file, only a cover image, which
        // the sync stores as the post's media (TiktokPostService::saveVideo).
        // That cover is played with TikTok's official embed player instead.
        $tiktokCover = $post->platform === 'tiktok' && preg_match('/^\d{6,30}$/', (string) $post->post_id)
            ? "tiktok-{$post->post_id}.jpg"
            : null;
        $summary['media'] = $post->media->map(fn ($m) => $tiktokCover && $m->media_type !== 'video' && $m->file_name === $tiktokCover
            ? [
                'type' => 'embed',
                'url' => "https://www.tiktok.com/player/v1/{$post->post_id}?description=0&music_info=0&rel=0",
                'poster' => $m->media_url,
                'link' => $post->post_url,
            ]
            : [
                'type' => $m->media_type === 'video' ? 'video' : 'image',
                'url' => $m->media_url,
                'poster' => $m->thumbnail_url,
            ])->values();

        $summary['engagement'] = [
            'reactionsTotal' => (int) ($post->likes ?? 0),
            'commentsCount' => (int) ($post->comments ?? 0),
            'sharesCount' => (int) ($post->shares ?? 0),
            'viewsCount' => (int) ($post->views ?? 0),
            'impressions' => (int) ($post->impressions ?? 0),
            'reach' => (int) ($post->reach ?? 0),
            'clicks' => (int) ($post->clicks ?? 0),
            'bookmarks' => (int) ($post->saves ?? 0),
            'comments' => $post->postComments->map(fn ($comment) => $this->formatCommentNode($comment))->values(),
        ];

        return $summary;
    }

    /**
     * The redesigned Vue Create Post page (PostComposer.vue) - reuses
     * exactly the account/category queries create() already runs, minus
     * the scheduled-posts/user-media data that page's own calendar/
     * media-library sidebar needs and this one doesn't. Submits to the
     * same store() below.
     */
    /**
     * Boards of one of the seller's Pinterest posting accounts, for the
     * composer's board picker. The account is looked up for the current
     * workspace (not route-bound), so another tenant's id is a 404.
     */
    public function pinterestBoards(int $account)
    {
        $socialAccount = SocialAccount::whereUserId(Auth::id())
            ->where('platform', 'pinterest')
            ->where('has_posting_permission', true)
            ->find($account);

        if (! $socialAccount) {
            return response()->json(['message' => __('pinterest_builder.post.not_account')], 404);
        }

        try {
            $items = \App\Support\Ads\PinterestApi::forAccount($socialAccount)->all('boards', ['privacy' => 'PUBLIC_AND_SECRET'], 5);
        } catch (\App\Support\Ads\PinterestApiException $e) {
            return response()->json(['message' => __('pinterest_builder.post.boards_failed') . ' ' . $e->getMessage()], 422);
        }

        $boards = collect($items)
            ->filter(fn ($board) => ! empty($board['id']))
            ->map(fn ($board) => [
                'id' => (string) $board['id'],
                'name' => (string) ($board['name'] ?? $board['id']),
                'privacy' => $board['privacy'] ?? null,
            ])
            ->values();

        return response()->json([
            'boards' => $boards,
            'default_board_id' => (string) ($socialAccount->metadata['settings']['board_id'] ?? ''),
        ]);
    }

    public function composer()
    {
        $userId = Auth::id();

        // Every post needs a category (PostRequest) - a seller who never
        // created one gets a default "General" one, so the composer is never
        // blocked; they can pick or add others in the form.
        if (!PostCategory::where('user_id', $userId)->exists()) {
            PostCategory::create(['user_id' => $userId, 'name' => 'General', 'description' => 'Default category']);
        }

        $categories = PostCategory::where('user_id', $userId)
            ->orderBy('id', 'desc')
            ->get(['id', 'name']);

        $accounts = SocialAccount::whereUserId($userId)->usableFor('posting')->get();

        // ?duplicate={post}: start from one of the user's own posts.
        $prefill = request()->filled('duplicate')
            ? Post::where('user_id', $userId)->find((int) request('duplicate'), ['title', 'content', 'post_category_id'])
            : null;
        $prefill = $prefill ? ['title' => $prefill->title, 'content' => $prefill->content, 'category_id' => $prefill->post_category_id] : null;

        // Live per-platform counters (PlatformTextLimits) - each account's
        // own limit, since X depends on the account's X subscription.
        $textLimits = [
            'platforms' => \App\Support\PlatformTextLimits::LIMITS,
            'accounts' => $accounts->mapWithKeys(fn ($account) => [$account->id => \App\Support\PlatformTextLimits::forAccount($account, $account->platform === 'x')['content']]),
            'title' => \App\Support\PlatformTextLimits::MAX_TITLE,
        ];

        return view('admin.posts.composer', compact('categories', 'accounts', 'prefill', 'textLimits'));
    }

    /**
     * AI Content Assistant (PostComposer.vue / AiAssistantPanel.vue) -
     * proxies to Google Gemini so the API key only ever lives server-side.
     * The previous attempt at this (askOpenAI() above, despite the name)
     * depended on a $nanoBananaAI service that's never actually
     * constructed (see the commented-out assignment in __construct()) and
     * was never routed - this is a fresh, working implementation, not a
     * fix to that one.
     *
     * response_schema forces Gemini to return exactly {title, description,
     * hashtags[]} as real JSON (response_mime_type: application/json) -
     * no regex/parseGeminiResponse()-style scraping of free-form text
     * needed, unlike the old attempt.
     *
     * Model: gemini-3.6-flash, not gemini-1.5-flash - verified live against
     * this app's real API key that 1.5-flash 404s ("no longer available to
     * new users"), and 2.5-flash 404s the same way; Google's own error
     * response for 1.5-flash names 3.6-flash as the replacement, and it's
     * been confirmed working (including with this exact response_schema)
     * over several real calls. Worth re-checking against
     * generativelanguage.googleapis.com/v1beta/models?key=... (list
     * models) if this starts 404ing again in the future - Google has
     * retired every "flash" version tried before this one.
     */
    public function generateAiContent(Request $request)
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:2000'],
            'kind' => ['sometimes', \Illuminate\Validation\Rule::in(['all', 'title', 'description', 'hashtags'])],
        ]);

        $apiKey = adminSetting('gemini_api_key');

        if (empty($apiKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Gemini API key is missing in admin settings.',
            ], 422);
        }

        // Timing, measured live against gemini-3.6-flash (2026-12-24):
        // this request (JSON response_schema) takes 18-35s, sometimes
        // longer, so the old 15s per-attempt timeout failed every call.
        // Gemini's thinkingLevel low/minimal did not make it faster.
        // Timeouts are NOT retried (RetryPolicy only retries 429/503), so
        // the worst case is 2 attempts x 55s + one capped 12s delay =
        // 122s, inside this request-only 150s PHP budget (php.ini's own
        // max_execution_time is 30s and is not paused by HTTP I/O or the
        // Sleep between retries).
        set_time_limit(150);

        try {
            $response = Http::timeout(55)
                // Key in a header, not ?key=, so it never lands in
                // exception messages or laravel.log.
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->retry(2, fn ($attempt, $exception) => RetryPolicy::delayMs($attempt, $exception), fn ($exception) => RetryPolicy::isRetryable($exception), throw: false)
                ->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent',
                    [
                        'contents' => [
                            [
                                'role' => 'user',
                                'parts' => [
                                    ['text' => 'Write a social media post based on this request: "' . $validated['prompt'] . '". '
                                        . 'Keep the description punchy and platform-neutral (no more than a couple of short '
                                        . 'paragraphs), and give 5-10 relevant hashtags with no spaces and no leading text.'],
                                ],
                            ],
                        ],
                        'generationConfig' => [
                            'response_mime_type' => 'application/json',
                            'response_schema' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'title' => ['type' => 'STRING', 'description' => 'A short, engaging post headline, under 100 characters.'],
                                    'description' => ['type' => 'STRING', 'description' => 'The main post body, adapted for social media.'],
                                    'hashtags' => [
                                        'type' => 'ARRAY',
                                        'items' => ['type' => 'STRING'],
                                        'description' => '5 to 10 relevant hashtags, each starting with # and containing no spaces.',
                                    ],
                                ],
                                'required' => ['title', 'description', 'hashtags'],
                            ],
                        ],
                    ]
                );
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // throw: false only covers HTTP error responses - a timeout or
            // network failure still throws, which used to render a 500.
            Log::warning('Gemini AI content generation timed out or could not connect.', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The AI service is taking too long to respond - please try again.',
            ], 422);
        }

        if (!$response->successful()) {
            Log::warning('Gemini AI content generation failed.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $response->json('error.message') ?? 'Failed to generate content - please try again.',
            ], 422);
        }

        // candidates[0].content.parts[0].text is a JSON *string* (that's
        // what response_mime_type: application/json actually guarantees -
        // the response TEXT is valid JSON, not that Gemini's own envelope
        // around it changes shape), so it needs a second json_decode().
        $rawText = $response->json('candidates.0.content.parts.0.text');
        $data = $rawText ? json_decode($rawText, true) : null;

        if (!is_array($data) || !isset($data['title'], $data['description'], $data['hashtags'])) {
            Log::warning('Gemini AI content generation returned an unexpected shape.', ['raw' => $rawText]);

            return response()->json([
                'success' => false,
                'message' => 'Gemini returned an unexpected response - please try again.',
            ], 422);
        }

        // Confirmed live over several real calls: Gemini follows the
        // "no spaces" instruction in the schema description most of the
        // time, but not always (one real response came back with a
        // hashtag like "#Entrepreneurship 创业" - stray text appended with
        // a space) - the schema constrains the JSON *shape*, not the
        // content of each string, so this can't be relied on alone.
        // Whitespace is stripped (not the whole item dropped) so a mostly-
        // good hashtag isn't thrown away over one stray trailing word.
        $hashtags = collect((array) $data['hashtags'])
            ->map(fn ($tag) => preg_replace('/\s+/u', '', (string) $tag))
            ->filter()
            ->map(fn ($tag) => str_starts_with($tag, '#') ? $tag : '#' . $tag)
            ->values();

        $payload = ['title' => $data['title'], 'description' => $data['description'], 'hashtags' => $hashtags];
        $kind = $validated['kind'] ?? 'all';
        return response()->json([
            'success' => true,
            'data' => $kind === 'all' ? $payload : [$kind => $payload[$kind]],
        ]);
    }

    /**
     * AI Image generation (AiAssistantPanel.vue's "Generate Image" card) -
     * Cloudflare Workers AI, same "credentials never leave the server"
     * shape as generateAiContent() above.
     *
     * Response envelope verified live against this app's real account:
     * {success, errors[], result: {image: "<base64>"}} - success is a
     * real field to check, not just the HTTP status. Confirmed live that
     * this model's own NSFW filter can false-positive on a completely
     * benign prompt ("a simple red circle on white background" got flagged
     * once, then succeeded immediately after on retry with no prompt
     * change) - errors[0].message is surfaced as-is rather than a generic
     * "failed" message, since for this specific failure mode the real
     * Cloudflare message ("Input prompt contains NSFW content") is
     * actionable in a way a generic one wouldn't be (try rephrasing,
     * rather than assume something is broken).
     *
     * result.image has no MIME type in the envelope - every response
     * checked live decoded to a JPEG (the /9j/ base64 signature is
     * flux-1-schnell's actual default output format), so it's uploaded
     * as .jpg rather than sniffed.
     */
    public function generateAiImage(Request $request)
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:2000'],
        ]);

        $accountId = adminSetting('cloudflare_account_key');
        $apiToken = adminSetting('cloudflare_api_key');

        if (empty($accountId) || empty($apiToken)) {
            return response()->json([
                'success' => false,
                'message' => 'Cloudflare API credentials are not configured in admin settings.',
            ], 422);
        }

        $response = Http::timeout(60)->withToken($apiToken)->post(
            "https://api.cloudflare.com/client/v4/accounts/{$accountId}/ai/run/@cf/black-forest-labs/flux-1-schnell",
            [
                'prompt' => $validated['prompt'],
                'steps' => 4,
            ]
        );

        $json = $response->json();

        if (!$response->successful() || !($json['success'] ?? false) || empty($json['result']['image'])) {
            Log::warning('Cloudflare AI image generation failed.', [
                'status' => $response->status(),
                'errors' => $json['errors'] ?? null,
            ]);

            return response()->json([
                'success' => false,
                'message' => $json['errors'][0]['message'] ?? 'Failed to generate an image - please try again.',
            ], 422);
        }

        $imageBinary = base64_decode($json['result']['image']);
        $filename = 'ai-image/' . uniqid() . '.jpg';

        Storage::disk('r2')->put($filename, $imageBinary, 'public');

        return response()->json([
            'success' => true,
            'data' => [
                // image_url is kept for anything that wants a permanent,
                // shareable link, but the frontend doesn't fetch() it -
                // cdn.socialeaz.com (the R2 custom domain) sends no
                // Access-Control-Allow-Origin header, so a cross-origin
                // fetch from syncora.test (or any admin domain) is blocked
                // by the browser's CORS policy - confirmed live, not
                // theoretical. image_data_uri carries the same bytes
                // already decoded server-side, so PostComposer.vue can
                // build a File from it with zero extra network request -
                // no CORS surface at all, rather than depending on an R2
                // bucket CORS config change outside this codebase.
                'image_url' => Storage::disk('r2')->url($filename),
                'image_data_uri' => 'data:image/jpeg;base64,' . $json['result']['image'],
            ],
        ]);
    }

    public function create(Request $request)
    {
        $userId = Auth::id();
        $socialPlatform = $request->platform ?? session('platform');
    
        $categories = PostCategory::where('user_id', $userId)
            ->withCount(['posts' => function ($q) {
                $q->where('status', 'published');
            }])
            ->orderBy('id', 'desc')
            ->get();
    
        // has_posting_permission excludes ad-account-only rows (eg. a
        // Facebook act_... Ad Account) - this list feeds the "select a
        // page to post to" picker below, which an ad account can never be.
        $accounts = SocialAccount::whereUserId($userId)->usableFor('posting')->get();

        // Fetch scheduled posts (past and future) for this platform
        $scheduledPosts = Post::where('user_id', $userId)
            // ->where('platform', $platform)
            ->where('status', 'scheduled')
            ->orderBy('schedule_at', 'asc')
            ->get();
    
        // Fetch all media belonging to the user (across all posts)
        $userMedia = PostMedia::where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->get();
    
        return view('admin.posts.create', compact('categories', 'accounts', 'socialPlatform', 'scheduledPosts', 'userMedia'));
    }

    public function store(PostRequest $request)
    {
        $userId = Auth::id();
        $validated = $request->validated();
        $validated['title'] = $this->postTitle($validated['title'] ?? null, $validated['content'] ?? '');

        // Ties every Post row this single submission creates - across
        // platforms (facebook+instagram+tiktok in one go) AND across
        // multiple pages/accounts within the same platform (2 connected
        // Facebook Pages) - into one logical post, the same way
        // quickStore() already does for its own submissions. Generated
        // once here, before the platform loop, so every *PostService::
        // store() call below (each of which already reads
        // $data['group_id'] ?? null) receives the identical value.
        // buildPostsQuery()'s existing COALESCE(group_id, id) grouping is
        // what actually collapses them into one card on the dashboard -
        // no changes needed there, it already treats group_id as the
        // source of truth wherever it's set.
        $validated['group_id'] = (string) Str::uuid();
  
        // Same "upload once, every platform reuses it" fix already built
        // for quickStore() (see uploadQuickPostMedia()'s docblock) - until
        // now store() left $data['uploaded_media'] unset, so every
        // *PostService::store() below fell through to its own
        // uploadMediaToS3($data['media']) call and re-uploaded the exact
        // same file(s) to R2 once per selected platform (three platforms
        // selected together = three duplicate copies in storage, one per
        // platform-namespaced path). uploadQuickPostMedia() already
        // accepts an array of files, matching PostRequest's own
        // 'media' => ['nullable','array'] shape directly - no wrapping
        // needed here, unlike quickStore()'s single-file field. Each
        // platform still creates its own PostMedia row per Post further
        // down (one row per post_id, as before) - only the actual file
        // upload is shared, exactly what was asked: create the file once,
        // attach it to each post's own post_media row.
        if (!empty($validated['media'])) {
            $uploadResult = $this->uploadQuickPostMedia($validated['media']);

            if (!$uploadResult['success']) {
                return response()->json([
                    'success' => false,
                    'errors' => [['message' => $uploadResult['message'] ?? 'Failed to upload media.']],
                ], 422);
            }

            $validated['uploaded_media'] = $uploadResult['media'];
        }

        // Media Gallery picks: already on R2, so they join uploaded_media
        // as-is - every platform service reuses the gallery's own file
        // instead of uploading a copy (see MediaAsset::toUploadedMedia()).
        $galleryMedia = $this->galleryMedia($validated['media_asset_ids'] ?? [], $userId);

        if ($galleryMedia === null) {
            return response()->json([
                'success' => false,
                'errors' => [['message' => 'One or more selected gallery items no longer exist - remove them and try again.']],
            ], 422);
        }

        if ($galleryMedia->isNotEmpty()) {
            $validated['uploaded_media'] = array_merge(
                $validated['uploaded_media'] ?? [],
                $galleryMedia->map->toUploadedMedia()->all()
            );
        }

        $results = [];
        $errors = [];

        if (!empty($validated['platforms'])) {
    
            try {
                DB::transaction(function () use (
                    $validated,
                    $userId,
                    &$results,
                    &$errors
                ) {
    
                    foreach ($validated['platforms'] as $platform) {
    
                        // has_posting_permission is a second safety net here
                        // (the create page already only offers posting-
                        // permitted accounts as checkboxes) so a tampered
                        // request can't slip an ad-account id through
                        // selected_pages and have it treated as postable.
                        $pages = SocialAccount::where([
                            'user_id' => $userId,
                            'platform' => $platform,
                            'has_posting_permission' => true,
                        ])->whereIn(
                            'id',
                            $validated['selected_pages'][$platform] ?? []
                        )->get();
                   
                        if ($pages->isEmpty()) {
                            $errors[] = [
                                'platform' => $platform,
                                'message' => 'Select a connected ' . (\App\Support\PlatformTextLimits::LIMITS[$platform]['label'] ?? ucfirst($platform)) . ' account to post to, or connect one in Connections.',
                            ];
    
                            throw new \Exception("No pages found");
                        }
    
                        switch ($platform) {
    
                            case 'facebook':
                                $response = $this->metaService->store($validated, $pages);
                                break;
    
                            case 'instagram':
                                $response = $this->instagramService->store($validated, $pages);
                                break;
    
                            case 'google':
                                $response = $this->googleService->store($validated, $pages);
                                break;
    
                            case 'youtube':
                                $response = $this->youtubeService->store($validated, $pages);
                                break;
    
                            case 'x':
                                $response = $this->xService->store($validated, $pages);
                                break;
    
                            case 'linkedin':
                                $response = $this->linkedinService->store($validated, $pages);
                                break;
    
                            case 'tiktok':
                                $response = $this->tiktokService->store($validated, $pages);
                                break;

                            case 'whatsapp':
                                $response = $this->whatsappService->store($validated, $pages);
                                break;

                            case 'threads':
                                $response = $this->threadsService->store($validated, $pages);
                                break;

                            case 'pinterest':
                                $response = $this->pinterestService->store($validated, $pages);
                                break;

                            default:
                                $errors[] = [
                                    'message' => "Unsupported platform: {$platform}"
                                ];
    
                                throw new \Exception("Unsupported platform");
                        }
    
                        if (!$response['success']) {
                            // The exception thrown below rolls DB::transaction() back.
                            // Every error says which platform and account it
                            // came from - the composer lists them that way.
                            if (isset($response['errors']) && is_array($response['errors'])) {
                                foreach ($response['errors'] as $error) {
                                    $errors[] = ['platform' => $platform, 'account' => $error['page_name'] ?? null] + (array) $error;
                                }
                            } else {
                                $errors[] = [
                                    'platform'  => $platform,
                                    'account'   => $pages->first()->page_name ?? $pages->first()->name ?? null,
                                    'page_id'   => $pages->first()->external_id ?? null,
                                    'page_name' => $pages->first()->page_name ?? $pages->first()->name ?? null,
                                    'message'   => $response['message'] ?? 'The platform rejected the post without saying why.'
                                ];
                            }
    
                            // This triggers automatic rollback
                            throw new \Exception($response['message'] ?? 'Publishing failed');
                        }
    
                        $results[] = $response['data'] ?? $response['results'] ?? [];
                    }

                    // Inside the transaction, so the publisher never sees them as pending.
                    if (!empty($validated['save_as_draft'])) {
                        Post::where('group_id', $validated['group_id'])->where('user_id', $userId)
                            ->update(['status' => 'draft', 'schedule_mode' => 0, 'updated_at' => now()]);
                    } elseif (\App\Support\PostApproval::required()) {
                        // A team Member's post waits for the owner or an Admin.
                        \App\Support\PostApproval::submit(Post::where('group_id', $validated['group_id'])->where('user_id', $userId)->get());
                    }
                });
                // DB::transaction() commits on its own. An extra commit/rollback
                // here unbalanced the transaction level and committed any
                // surrounding transaction (MCP publishing, tests) early.

            } catch (\Throwable $e) {

                // Was previously silent - a failed post-create returned
                // {"success":false,"errors":[]} with zero trace anywhere
                // (this catch neither logged nor rethrew, so Laravel's own
                // exception handler/log never saw it either). Found this
                // gap while testing the composer's real submit path: a
                // genuine failure had no way to be diagnosed except by
                // manually reproducing the call in tinker outside the
                // transaction/catch wrapper.
                Log::error('PostController::store() failed.', [
                    'user_id'   => $userId,
                    'platforms' => $validated['platforms'] ?? null,
                    'exception' => $e->getMessage(),
                    'file'      => $e->getFile() . ':' . $e->getLine(),
                    'trace'     => $e->getTraceAsString(),
                ]);

                // An unexpected failure (not a platform's answer) still
                // gets a readable message instead of an empty list.
                return response()->json([
                    'success' => false,
                    'errors' => $errors ?: [['message' => 'Something went wrong while publishing - nothing was posted. Please try again; if it keeps happening, contact support.']],
                ], 422);
            }
        }

        // Record which gallery item each post_media row came from (the
        // platform services create those rows from uploaded_media, which
        // carries the asset's URL) - lets the gallery know a file is still
        // in use before deleting it.
        foreach ($galleryMedia as $asset) {
            PostMedia::whereNull('media_asset_id')
                ->where('media_url', $asset->url)
                ->whereIn('post_id', Post::where('group_id', $validated['group_id'])->select('id'))
                ->update(['media_asset_id' => $asset->id]);
        }

        return response()->json([
            'success' => true,
            'message' => !empty($validated['save_as_draft']) ? __('posts_listing.lifecycle.draft_saved')
                : (\App\Support\PostApproval::required() ? __('posts_listing.approval.sent') : 'Posts published successfully!'),
            'results' => $results,
            'redirect_url' => route('admin.posts.dashboard')
        ]);
    }

    /**
     * The current user's gallery assets for these ids, in the order the
     * composer sent them. null if any id isn't theirs (or was deleted).
     */
    private function galleryMedia(array $ids, int $userId): ?\Illuminate\Support\Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (!$ids) {
            return collect();
        }

        $assets = MediaAsset::ownedBy($userId)->whereIn('id', $ids)->get()->keyBy('id');

        if ($assets->count() !== count($ids)) {
            return null;
        }

        return collect($ids)->map(fn ($id) => $assets[$id]);
    }

    /**
     * Uploads a quick-post's media to R2 exactly once, shared across every
     * platform the post is published to. Every *PostService::store()
     * previously called its own uploadMediaToS3() independently, so one
     * quick post to N platforms wrote N duplicate copies of the same file
     * under N platform-namespaced paths. This mirrors
     * MetaPostService::uploadMediaToS3()'s logic/return shape
     * (['success' => bool, 'media' => [[...]]]) so it's a drop-in
     * replacement wherever a service checks $data['uploaded_media'], but
     * writes under a platform-neutral uploads/quick/media/ path instead.
     *
     * @param \Illuminate\Http\UploadedFile[] $files
     */
    private function uploadQuickPostMedia(array $files): array
    {
        try {
            $media = [];

            foreach ($files as $file) {
                $extension = strtolower($file->getClientOriginalExtension());
                $mimeType  = $file->getMimeType();
                $fileSize  = $file->getSize();
                $fileName  = time() . '_' . uniqid() . '.' . $extension;

                $s3Path = "uploads/quick/media/{$fileName}";

                Storage::disk('r2')->put(
                    $s3Path,
                    file_get_contents($file->getRealPath()),
                    ['visibility' => 'public']
                );

                $url = Storage::disk('r2')->url($s3Path);

                $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'avif'];
                $videoExtensions = ['mp4', 'mov', 'avi', 'wmv', 'mkv', 'webm', 'm4v'];

                $mediaType = 'file';

                if (in_array($extension, $imageExtensions)) {
                    $mediaType = $extension === 'gif' ? 'gif' : 'image';
                }

                if (in_array($extension, $videoExtensions)) {
                    $mediaType = 'video';
                }

                $width = null;
                $height = null;
                $duration = null;

                if ($mediaType === 'image' || $mediaType === 'gif') {
                    $imageInfo = @getimagesize($file->getRealPath());

                    if ($imageInfo) {
                        $width = $imageInfo[0];
                        $height = $imageInfo[1];
                    }
                }

                if ($mediaType === 'video' && class_exists(\getID3::class)) {
                    $getID3 = new \getID3();
                    $info = $getID3->analyze($file->getRealPath());

                    $duration = isset($info['playtime_seconds'])
                        ? round($info['playtime_seconds'], 2)
                        : null;

                    $width = $info['video']['resolution_x'] ?? $width;
                    $height = $info['video']['resolution_y'] ?? $height;
                }

                $media[] = [
                    'success'        => true,
                    'media_type'     => $mediaType,
                    'file_name'      => $fileName,
                    'original_name'  => $file->getClientOriginalName(),
                    'extension'      => $extension,
                    'mime_type'      => $mimeType,
                    'file_size'      => $fileSize,
                    'file_size_mb'   => round($fileSize / 1024 / 1024, 2),
                    'width'          => $width,
                    'height'         => $height,
                    'duration_seconds' => $duration,
                    'thumbnail_url'  => null,
                    'alt_text'       => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                    'url'            => $url,
                    'path'           => $s3Path,
                ];
            }

            return [
                'success' => true,
                'media'   => $media,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * The composer's title, or - when left empty - the start of the text
     * (first line, up to 100 characters). Every *PostService::store()
     * falls back to the seller's NAME when no title is passed, which is
     * what posts were titled before the title was validated.
     */
    private function postTitle(?string $title, string $content): ?string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            return $title;
        }

        $firstLine = trim(strtok(trim(strip_tags($content)), "\n") ?: '');

        return $firstLine === '' ? null : Str::limit($firstLine, \App\Support\PlatformTextLimits::MAX_TITLE - 3);
    }

    /**
     * Publish the Quick Post composer's post straight to every connected
     * account for each selected platform (no page/category picker in that UI).
     */
    public function quickStore(Request $request)
    {
        $userId = Auth::id();
        $quickPlatforms = ['facebook', 'instagram', 'x', 'linkedin', 'tiktok', 'youtube'];
        $scheduleMode = $request->boolean('schedule_mode');
        // Typed in the browser's time zone (sent alongside); stored in app time.
        if ($scheduleMode && is_string($request->input('schedule_at')) && strtotime($request->input('schedule_at')) !== false) {
            $request->merge(['schedule_at' => self::toAppTime($request->input('schedule_at'), $request->input('timezone'))->toDateTimeString()]);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:' . \App\Support\PlatformTextLimits::MAX_TITLE],
            'content' => ['nullable', 'string', 'max:' . \App\Support\PlatformTextLimits::MAX_CONTENT],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => ['required', 'string', 'in:' . implode(',', $quickPlatforms)],
            'media' => ['nullable', 'file', 'max:10240'],
            'schedule_mode' => ['nullable', 'boolean'],
            'schedule_at' => $scheduleMode
                ? ['required', 'date', 'after:' . now()->addMinutes(10)->toDateTimeString()]
                : ['nullable', 'date'],
        ], [
            'platforms.required' => 'Please select at least one platform.',
            'platforms.*.in' => 'That platform is not supported for quick posting.',
            'schedule_at.required' => 'Schedule date is required when scheduling is enabled.',
            'schedule_at.after' => 'Schedule date must be at least 10 minutes from now.',
        ]);

        if (trim((string) ($validated['content'] ?? '')) === '' && !$request->hasFile('media')) {
            return response()->json([
                'success' => false,
                'errors' => [['message' => 'Please write something or add a photo/video before posting.']],
            ], 422);
        }

        // Each platform's own text limit (Instagram 2,200, X 280 without
        // Premium, ...) - quick posts go to every connected account.
        $limitProblems = \App\Support\PlatformTextLimits::check($validated['platforms'], [], (string) ($validated['content'] ?? ''), $validated['title'] ?? null, $userId);
        if ($limitProblems) {
            return response()->json([
                'success' => false,
                'errors' => collect($limitProblems)->flatten()->map(fn ($message) => ['message' => $message])->values()->all(),
            ], 422);
        }

        // Quick posts file under "Quick Posts". When the plan's category allowance is
        // already used (Free Trial: 1), use one of the seller's own categories
        // instead - a quick post never fails over a category it didn't ask for.
        try {
            $category = PostCategory::firstOrCreate(['user_id' => $userId, 'name' => 'Quick Posts']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $category = PostCategory::where('user_id', $userId)->orderBy('id')->first();
            if (! $category) {
                throw $e;
            }
        }

        $data = [
            'title' => $this->postTitle($validated['title'] ?? null, $validated['content'] ?? ''),
            'content' => $validated['content'] ?? '',
            'media' => $request->hasFile('media') ? [$request->file('media')] : [],
            'category_id' => $category->id,
            'schedule_mode' => $scheduleMode ? 1 : 0,
            'schedule_at' => $scheduleMode ? $validated['schedule_at'] : null,
            'expiry_mode' => 0,
            'expiry_at' => null,
            // Ties every platform's Post row from this submission together
            // so the listing can show them as one card - see
            // buildPostsQuery()'s COALESCE(group_id, id) grouping.
            'group_id' => (string) Str::uuid(),
        ];

        // Uploaded once here rather than by each platform's own
        // uploadMediaToS3() - see uploadQuickPostMedia()'s docblock.
        // $data['uploaded_media'] being set is what tells each service to
        // skip its own re-upload.
        if (!empty($data['media'])) {
            $uploadResult = $this->uploadQuickPostMedia($data['media']);

            if (!$uploadResult['success']) {
                return response()->json([
                    'success' => false,
                    'errors' => [['message' => $uploadResult['message'] ?? 'Failed to upload media.']],
                ], 422);
            }

            $data['uploaded_media'] = $uploadResult['media'];
        }

        $results = [];
        $errors = [];
        // A team Member's post waits for approval (PostApproval). Created and put in
        // the approval queue in one transaction, so the publisher never sees it pending.
        $approval = \App\Support\PostApproval::required();

        $create = function () use ($validated, $userId, $data, $approval, &$results, &$errors) {
            foreach ($validated['platforms'] as $platform) {

                // has_posting_permission excludes ad-account-only rows (eg. a
                // Facebook act_... Ad Account, a Google Ads customer) - those
                // share this same platform+user but can't receive a content
                // post, so without this filter quickStore() would try to
                // publish to them too.
                $pages = SocialAccount::where(['user_id' => $userId, 'platform' => $platform])
                    ->usableFor('posting')
                    ->get();

                if ($pages->isEmpty()) {
                    $errors[] = ['platform' => $platform, 'message' => 'No connected ' . (\App\Support\PlatformTextLimits::LIMITS[$platform]['label'] ?? ucfirst($platform)) . ' account - connect one in Connections first.'];
                    continue;
                }

                switch ($platform) {
                    case 'facebook':
                        $response = $this->metaService->store($data, $pages);
                        break;
                    case 'instagram':
                        $response = $this->instagramService->store($data, $pages);
                        break;
                    case 'youtube':
                        $response = $this->youtubeService->store($data, $pages);
                        break;
                    case 'x':
                        $response = $this->xService->store($data, $pages);
                        break;
                    case 'linkedin':
                        $response = $this->linkedinService->store($data, $pages);
                        break;
                    case 'tiktok':
                        $response = $this->tiktokService->store($data, $pages);
                        break;
                }

                if (!$response['success']) {
                    if (isset($response['errors']) && is_array($response['errors'])) {
                        foreach ($response['errors'] as $error) {
                            $errors[] = ['platform' => $platform, 'account' => $error['page_name'] ?? null] + (array) $error;
                        }
                    } else {
                        $errors[] = ['platform' => $platform, 'message' => $response['message'] ?? 'The platform rejected the post without saying why.'];
                    }
                    continue;
                }

                $results[$platform] = $response['data'] ?? $response['results'] ?? [];
            }
            if ($approval && $results !== []) {
                \App\Support\PostApproval::submit(Post::where('group_id', $data['group_id'])->where('user_id', $userId)->get());
            }
        };
        $approval ? DB::transaction($create) : $create();

        if (empty($results)) {
            return response()->json([
                'success' => false,
                'errors' => $errors,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $approval ? __('posts_listing.approval.sent') : ($scheduleMode ? 'Post scheduled successfully!' : 'Post published successfully!'),
            'awaiting_approval' => $approval,
            'results' => $results,
            'errors' => $errors,
        ]);
    }

    /**
     * Delete one post of the signed-in seller: removed on the platform first
     * where its API allows (PostCapabilities), then here.
     */
    public function destroy($postId)
    {
        $post = Post::with('socialAccount')->where('user_id', Auth::id())->find($postId);
        if (!$post) {
            return response()->json(['success' => false, 'message' => __('posts_listing.manage.not_found')], 404);
        }

        $result = app(PostManager::class)->delete($post);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /** Delete several posts; each goes through the same rules as destroy(). */
    public function bulkDestroy(Request $request)
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['integer']])['ids'];
        $posts = Post::with('socialAccount')->where('user_id', Auth::id())->whereIn('id', $ids)->get()->keyBy('id');
        $manager = app(PostManager::class);

        $results = collect($ids)->unique()->map(fn ($id) => ['id' => (int) $id] + ($posts->has($id)
            ? $manager->delete($posts[$id])
            : ['success' => false, 'message' => __('posts_listing.manage.not_found')]))->values();
        $deleted = $results->where('success', true)->count();

        return response()->json([
            'success' => $deleted > 0,
            'deleted' => $deleted,
            'failed' => $results->count() - $deleted,
            'results' => $results,
            'message' => __('posts_listing.manage.bulk_result', ['deleted' => $deleted, 'failed' => $results->count() - $deleted]),
        ], $deleted > 0 ? 200 : 422);
    }

    /**
     * Edit a post: a scheduled or draft post's text, title and time here; a
     * published post's text on the platform where its API allows it.
     */
    public function update(Request $request, $postId)
    {
        $post = Post::with('socialAccount')->where('user_id', Auth::id())->find($postId);
        if (!$post) {
            return response()->json(['success' => false, 'message' => __('posts_listing.manage.not_found')], 404);
        }

        $caps = PostCapabilities::for($post);
        if (!$caps['can_edit']) {
            return response()->json(['success' => false, 'message' => __('posts_listing.caps.' . ($caps['reason'] ?? 'platform_read_only'))], 422);
        }
        // With post approval, a Member's change to a live post would skip the reviewer.
        if ($caps['state'] === 'published' && \App\Support\PostApproval::required()) {
            return response()->json(['success' => false, 'message' => __('posts_listing.approval.members_cannot_edit_live')], 403);
        }

        $fields = $caps['edit_fields'];
        $validated = $request->validate(array_intersect_key([
            'title' => ['sometimes', 'nullable', 'string', 'max:' . \App\Support\PlatformTextLimits::MAX_TITLE],
            'content' => ['sometimes', 'nullable', 'string', 'max:' . \App\Support\PlatformTextLimits::MAX_CONTENT],
            // A scheduled post keeps a time - clearing it would publish it at once.
            'schedule_at' => ['sometimes', 'required', 'date'],
            'timezone' => ['nullable', 'timezone:all'],
        ], array_flip(array_merge($fields, ['timezone']))));

        if (array_key_exists('schedule_at', $validated) && $validated['schedule_at']) {
            $validated['schedule_at'] = self::toAppTime($validated['schedule_at'], $validated['timezone'] ?? null);
            if ($validated['schedule_at']->lt(now()->addMinutes(10))) {
                return response()->json(['success' => false, 'message' => __('posts_listing.manage.schedule_too_soon')], 422);
            }
        }
        unset($validated['timezone']);

        $limitProblems = \App\Support\PlatformTextLimits::check([$post->platform], [], (string) ($validated['content'] ?? $post->content ?? ''), $validated['title'] ?? $post->title, Auth::id());
        if ($limitProblems) {
            return response()->json(['success' => false, 'message' => collect($limitProblems)->flatten()->first()], 422);
        }

        $result = app(PostManager::class)->update($post, $validated);

        return response()->json($result + ['post' => $result['success'] ? $this->managedPost($post->fresh(['socialAccount'])) : null], $result['success'] ? 200 : 422);
    }

    /**
     * SocialEaz-only lifecycle changes of one post: send a failed post again,
     * stop a scheduled post (kept as a draft), or queue a draft now / at a time.
     */
    public function changeState(Request $request, $postId)
    {
        $post = Post::with(['socialAccount', 'media'])->where('user_id', Auth::id())->find($postId);
        if (!$post) {
            return response()->json(['success' => false, 'message' => __('posts_listing.manage.not_found')], 404);
        }

        $input = $request->validate([
            'action' => ['required', 'in:retry,cancel,publish,approve,reject'],
            'confirmed' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'schedule_at' => ['nullable', 'date'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);

        $manager = app(PostManager::class);
        // Approving is the owner's or a workspace Admin's call, on a plan with post approval.
        if (in_array($input['action'], ['approve', 'reject'], true)) {
            if (! \App\Support\PostApproval::canReview()) {
                return response()->json(['success' => false, 'message' => __('posts_listing.approval.not_reviewer')], 403);
            }
            $result = $input['action'] === 'approve' ? $manager->approve($post) : $manager->reject($post, $input['reason'] ?? null);

            return response()->json($result + ['post' => $this->managedPost($post->fresh(['socialAccount', 'media']))], $result['success'] ? 200 : 422);
        }
        $at = null;
        if ($input['action'] === 'publish' && !empty($input['schedule_at'])) {
            $at = self::toAppTime($input['schedule_at'], $input['timezone'] ?? null);
            if ($at->lt(now()->addMinutes(10))) {
                return response()->json(['success' => false, 'message' => __('posts_listing.manage.schedule_too_soon')], 422);
            }
        }

        $result = match ($input['action']) {
            'retry' => $manager->retry($post, (bool) ($input['confirmed'] ?? false)),
            'cancel' => $manager->cancelSchedule($post),
            'publish' => $manager->publishDraft($post, $at),
        };

        return response()->json($result + ['post' => $this->managedPost($post->fresh(['socialAccount', 'media']))], $result['success'] ? 200 : 422);
    }

    /**
     * Pull recent posts made outside SocialEaz from the connected accounts
     * whose platforms offer it (Facebook, Instagram, LinkedIn, YouTube, TikTok).
     */
    public function syncFromPlatforms()
    {
        $userId = Auth::id();
        $before = Post::where('user_id', $userId)->count();
        $synced = [];
        $failed = [];

        $accounts = SocialAccount::where('user_id', $userId)->usableFor('posting')
            ->whereIn('platform', ['facebook', 'instagram', 'linkedin', 'youtube', 'tiktok'])->get();
        foreach ($accounts as $account) {
            try {
                match ($account->platform) {
                    'facebook' => $this->metaService->backfillRecentPosts($account, 10),
                    'instagram' => $this->instagramService->backfillRecentPosts($account, 10),
                    'linkedin' => $this->linkedinService->backfillRecentPosts($account, 10),
                    'youtube' => $this->youtubeService->backfillRecentPosts($account, 10, 5),
                    'tiktok' => $this->tiktokService->backfillRecentPosts($account, 10),
                };
                $synced[] = $account->name ?: $account->username;
            } catch (\Throwable $e) {
                Log::warning('Post sync failed', ['account' => $account->id, 'error' => $e->getMessage()]);
                $failed[] = $account->name ?: $account->username;
            }
        }
        $added = Post::where('user_id', $userId)->count() - $before;

        return response()->json([
            'success' => $synced !== [] || $accounts->isEmpty(),
            'added' => $added,
            'accounts' => count($synced),
            'failed' => $failed,
            'message' => $accounts->isEmpty() ? __('posts_listing.manage.sync_none') : __('posts_listing.manage.sync_done', ['added' => $added, 'accounts' => count($synced)]),
        ]);
    }

    /**
     * A schedule time as typed in the browser (no offset) is in the seller's
     * own time zone; the app stores and runs schedules in app time.
     */
    public static function toAppTime(string $value, ?string $timezone): \Carbon\Carbon
    {
        $zone = $timezone && in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : config('app.timezone');

        return \Carbon\Carbon::parse($value, $zone)->setTimezone(config('app.timezone'));
    }

    /** State, dates and allowed actions of one platform post, for the listing cards. */
    private function managementFields(Post $post): array
    {
        return [
            'title' => $post->title,
            'content' => $post->content,
            'state' => PostCapabilities::state($post),
            'platform_post_id' => $post->post_id,
            'schedule_at' => $post->schedule_mode ? $post->schedule_at?->toIso8601String() : null,
            // Recorded since 2026-11-27; older posts estimate it (schedule time, else created).
            'published_at' => PostCapabilities::state($post) === 'published' ? ($post->published_at ?? ($post->schedule_mode ? $post->schedule_at : null) ?? $post->created_at)?->toIso8601String() : null,
            // The platform's own reason, shown on failed destinations.
            'error_message' => PostCapabilities::state($post) === 'failed' ? $post->error_message : null,
            'capabilities' => $this->viewerCapabilities($post),
            'approval' => $post->platform_metadata['approval'] ?? null,
        ];
    }

    /** PostCapabilities plus what depends on who is looking: reviewing a post awaiting approval. */
    private function viewerCapabilities(Post $post): array
    {
        $caps = PostCapabilities::for($post);
        $caps['can_review'] = $caps['state'] === 'awaiting_approval' && \App\Support\PostApproval::canReview();

        return $caps;
    }

    /** What the listing and preview need to manage one platform post. */
    private function managedPost(Post $post): array
    {
        return [
            'id' => $post->id,
            'platform' => $post->platform,
            'title' => $post->title,
            'content' => $post->content,
            'state' => PostCapabilities::state($post),
            'status' => ucfirst((string) $post->status),
            'schedule_at' => $post->schedule_mode ? $post->schedule_at?->toIso8601String() : null,
            'post_url' => $post->post_url,
            'error_message' => PostCapabilities::state($post) === 'failed' ? $post->error_message : null,
            'capabilities' => $this->viewerCapabilities($post),
            'approval' => $post->platform_metadata['approval'] ?? null,
        ];
    }

    public function show($postId, Request $request)
    {
        $post = Post::with([
            'user',
            'socialAccount',
           // 'category',
            'category',
            'media',
            'postComments' => function ($query) {
                // Fetch top-level parent comments and eager load nested replies with their authors
                $query->topLevel()->with(['replies.user', 'user']);
            }
        ])->where('user_id', Auth::id())->findOrFail($postId);

        return view('admin.posts.show', compact('post'));
        // $post = Post::with('socialAccount')->findOrFail($postId);
        // $socialPlatform = $post->socialAccount->platform;

        // $post->load([
        //     'postComments',
        //     'category',
        // ]);

        // return view('admin.posts.show', compact(
        //     'post',
        //     'socialPlatform'
        // ));
    }

    /**
     * JSON summary for the "view post" popup the calendar opens when a day
     * with an existing post is clicked - a lighter version of show() (no
     * nested comment replies, no category) since this only needs to
     * render a quick preview, not the full posts.show page. The popup's
     * own "Open full post" link goes to the real show() page for anything
     * beyond that.
     *
     * Resolves the whole group_id family (same COALESCE(group_id, id)
     * grouping buildPostsQuery()/preview() use), not just the one post id
     * given - a quickStore() submission fanned out across Facebook and
     * Instagram is one logical post, and the popup should show both
     * platforms' accounts, stats, and status, not just whichever platform
     * happened to be clicked in the calendar.
     */
    public function quickView($postId)
    {
        $anchor = Post::where('user_id', Auth::id())->findOrFail($postId);
        $groupKey = $anchor->group_id ?? $anchor->id;

        $members = $this->postWithPreviewRelations()
            ->where('user_id', Auth::id())
            ->where(function ($q) use ($groupKey) {
                $q->where('group_id', $groupKey)->orWhere('id', $groupKey);
            })
            ->get();
        // The same refresh as the preview page, so both show the same (current) figures.
        $members->each(function ($m) {
            $this->refreshFacebookEngagementIfNeeded($m);
            $this->refreshInstagramCommentsIfNeeded($m);
            $this->refreshThreadsRepliesIfNeeded($m);
            $this->refreshTiktokCommentsIfNeeded($m);
        });

        $primary = $members->firstWhere('id', $anchor->id) ?? $members->first();

        return response()->json([
            'success' => true,
            'post' => [
                'id'            => $primary->id,
                'content'       => $primary->content,
                'schedule_mode' => (bool) $primary->schedule_mode,
                'schedule_at'   => $primary->schedule_at?->toIso8601String(),
                'published_at'  => $primary->published_at?->toIso8601String(),
                'created_at'    => $primary->created_at?->toIso8601String(),
                'media'         => $primary->media->map(fn ($m) => [
                    'type' => $m->media_type,
                    'url'  => $m->media_url,
                ]),
                'platforms'     => $members->map(fn ($m) => [
                    'post_id'         => $m->id,
                    'platform'        => $m->platform,
                    'status'          => $m->status,
                    'error_message'   => $m->error_message,
                    'post_url'        => $m->post_url,
                    'account_name'    => $m->socialAccount->name ?? $m->socialAccount->username ?? ucfirst($m->platform),
                    'account_username'=> $m->socialAccount->username ?? null,
                    'account_avatar'  => $m->socialAccount->avatar_url ?? null,
                    'comments'        => $m->postComments->map(fn ($c) => $this->formatCommentNode($c))->values(),
                    'comment_url'     => route('admin.posts.comments.store', $m->id),
                    'stats' => [
                        'likes'       => (int) $m->likes,
                        'comments'    => (int) $m->comments,
                        'shares'      => (int) $m->shares,
                        'views'       => (int) $m->views,
                        'impressions' => (int) $m->impressions,
                        'reach'       => (int) $m->reach,
                        'clicks'      => (int) $m->clicks,
                        'saves'       => (int) $m->saves,
                    ],
                    // As on the preview page: why some counts couldn't be read (so a 0 isn't taken as "no engagement").
                    'sync_note' => ($errors = array_filter((array) ($m->platform_metadata['engagement_errors'] ?? [])))
                        ? \Illuminate\Support\Str::limit(implode(' ', $errors), 300) : null,
                ])->values(),
                'edit_url'      => route('admin.posts.show', $primary->id),
                'reply_url'     => route('admin.posts.comments.reply', '__COMMENT__'),
            ],
        ]);
    }

    public function getTypePost(Request $request) {
        $query = Post::with(['media', 'socialAccount']) ->where('user_id', Auth::user()->id);
        $type = $request->type;

        switch ($type) {
            case 'scheduled':
                $query->where('schedule_mode', 1)
                    ->where('schedule_at', '<=', now());
                break;
        
            case 'published':
                $query->where('schedule_mode', 0);
                break;
        
            case 'failed':
                $query->where('status', 'failed');
                break;
        
            case 'pending':
                $query->where('status', 'pending');
                break;
        }
        
        $posts = $query->paginate(10);

        $categories = PostCategory::with(['socialAccount', 'posts'])->where([
            'user_id' => Auth::user()->id
        ])->orderBy('id', 'desc')->paginate(50);

        return view($this->_config['view'], compact('posts', 'categories', 'type'));
    }

    /**
     * Generate Content using Gemini with media analysis
     */
    public function askOpenAI(Request $request)
    {
        set_time_limit(300);
        try {
            $prompt = $request->input('prompt');
            $mediaFile = $request->file('media');
        
            $generateImage = $request->input('generate_image', false);
            $mediaDescription = $request->input('media_description', '');

            $imageData = null;
            $mimeType = null;

            // Process media file if provided
            if ($mediaFile) {
                $mimeType = $mediaFile->getMimeType();
                $imageData = base64_encode(file_get_contents($mediaFile->getRealPath()));
            }
           
            // Generate content with Gemini - using the new method that returns structured text AND image
            $response = $this->nanoBananaAI->generateSocialMediaContentWithImage(
                $prompt,
                $imageData,
                $mimeType,
                $mediaDescription
            );
        //     $logos = $this->nanoBananaAI->generateImage($prompt, '16:9', $imageData, $mimeType);
        //     $response = $this->nanoBananaAI->generate($prompt, $imageData, $mimeType);
           // $response = $this->nanoBananaAI->generateImage($prompt, '16:9', $imageData, $mimeType);
      
            // Initialize parsed data
            $parsed = [
                'title' => '',
                'description' => '',
                'hashtags' => '',
                'media_type' => 'image',
                'media_description' => '',
                'media_prompt' => '',
                'media_analysis' => '',
                'generated_image_url' => null,
                'generated_image_data' => null,
                'generated_image_mime' => null
            ];
  
            // Extract all parts from response
            $parts = $this->nanoBananaAI->extractAllParts($response);
         
            $textContent = $parts['text'];
            $imageContent = $parts['image'];
            $imageMimeType = $parts['image_mime'];

            // Parse text content if available - this will extract Title, Description, Hashtags
            if ($textContent) {
                $parsedData = $this->parseGeminiResponse($textContent);
                $parsed = array_merge($parsed, $parsedData);
            }

            // If image was generated, upload to S3 and get URL
            if ($imageContent) {
                // Decode the base64 image data
                $imageBinaryData = base64_decode($imageContent);

                // Generate a unique filename
                $extension = $this->getExtensionFromMimeType($imageMimeType);
                $filename = 'ai-image/' . uniqid() . '.' . $extension;

                // Upload to S3
                Storage::disk('r2')->put($filename, $imageBinaryData, 'public');
                $imageUrl = Storage::disk('r2')->url($filename);
                
                $parsed['generated_image_url'] = $imageUrl;
                $parsed['generated_image_data'] = $imageContent;
                $parsed['generated_image_mime'] = $imageMimeType;
            }

            // If media was provided, return the media analysis
            if ($mediaFile) {
                $parsed['analyzed_media'] = [
                    'filename' => $mediaFile->getClientOriginalName(),
                    'mime_type' => $mediaFile->getMimeType(),
                    'size' => $mediaFile->getSize()
                ];
            }

            return response()->json([
                'success' => true,
                'data' => $parsed
            ]);
        } catch (\Exception $e) {
            
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Parse Gemini response with media description
     */
    private function parseGeminiResponse($content)
    {
        $data = [
            'title' => '',
            'description' => '',
            'hashtags' => '',
            'media_type' => 'image',
            'media_description' => '',
            'media_prompt' => '',
            'media_analysis' => ''
        ];

        // If content is empty, return default values
        if (empty($content)) {
            return $data;
        }

        // Try to extract structured data
        // Extract Title
        if (preg_match('/Title:\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $data['title'] = trim($matches[1]);
        }

        // Extract Description - handles multiline content
        if (preg_match('/Description:\s*(.+?)(?:\nHashtags:|\nMedia:|\nMediaDescription:|\Z)/is', $content, $matches)) {
            $data['description'] = trim($matches[1]);
        }

        // Extract Hashtags
        if (preg_match('/Hashtags:\s*(.+?)(?:\nMedia:|\nMediaDescription:|\Z)/is', $content, $matches)) {
            $data['hashtags'] = trim($matches[1]);
        }

        // Extract Media Type
        if (preg_match('/Media:\s*(image|video)/i', $content, $matches)) {
            $data['media_type'] = strtolower(trim($matches[1]));
        }

        // Extract Media Description
        if (preg_match('/MediaDescription:\s*(.+?)(?:\nTitle:|\nDescription:|\nHashtags:|\nMedia:|\Z)/is', $content, $matches)) {
            $data['media_description'] = trim($matches[1]);
        }

        // If no structured data found, try to intelligently parse
        if (empty($data['title']) && empty($data['description'])) {
            // Try to find a title (first line or line with colon)
            $lines = explode("\n", $content);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && strlen($line) < 80 && !str_contains($line, '#')) {
                    $data['title'] = $line;
                    break;
                }
            }

            // Use remaining content as description
            if (empty($data['description'])) {
                $data['description'] = $content;
            }
        }

        // If no media description found, use a fallback
        if (empty($data['media_description']) && !empty($data['description'])) {
            $data['media_description'] = substr($data['description'], 0, 150) . '...';
        }

        // Generate image prompt from description
        if (!empty($data['description'])) {
            $data['media_prompt'] = $this->createImagePrompt($data);
        }

        // Add media analysis
        if (!empty($data['media_description'])) {
            $data['media_analysis'] = $data['media_description'];
        }

        return $data;
    }

    /**
     * Generate Image using Gemini (standalone)
     */
    public function generateGeminiImage(Request $request)
    {
        set_time_limit(300);
        try {
            $prompt = $request->input('prompt');
            $aspectRatio = $request->input('aspect_ratio', '1:1');
            
            // Truncate prompt if too long
            if (strlen($prompt) > 2000) {
                $prompt = substr($prompt, 0, 2000);
            }
            
            // Call Gemini to generate image
            $response = $this->nanoBananaAI->generateImage($prompt, $aspectRatio);
            
            // Check if response has image data
            if (isset($response['candidates'][0]['content']['parts'])) {
                foreach ($response['candidates'][0]['content']['parts'] as $part) {
                    if (isset($part['inlineData']) && isset($part['inlineData']['data'])) {
                        $imageData = $part['inlineData']['data'];
                        $mimeType = $part['inlineData']['mimeType'] ?? 'image/png';
                        
                        // Upload to S3
                        $imageBinaryData = base64_decode($imageData);
                        $extension = $this->getExtensionFromMimeType($mimeType);
                        $filename = 'ai-image/' . uniqid() . '.' . $extension;
                        
                        Storage::disk('r2')->put($filename, $imageBinaryData, 'public');
                        $imageUrl = Storage::disk('r2')->url($filename);
                        
                        return response()->json([
                            'success' => true,
                            'image_data' => $imageData,
                            'image_url' => $imageUrl,
                            'mime_type' => $mimeType
                        ]);
                    }
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'No image generated in response',
                'raw_response' => $response
            ], 500);

        } catch (\Exception $e) {
            \Log::error('generateGeminiImage Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get file extension from mime type
     */
    private function getExtensionFromMimeType($mimeType)
    {
        $mimeMap = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            'image/bmp' => 'bmp',
            'image/tiff' => 'tiff',
        ];

        return $mimeMap[$mimeType] ?? 'png';
    }

    /**
     * Create image generation prompt from content
     */
    private function createImagePrompt($data)
    {
        $prompt = "Create a professional social media post image for: ";

        if (!empty($data['title'])) {
            $prompt .= $data['title'] . ". ";
        }

        if (!empty($data['media_description'])) {
            $prompt .= "The image should show: " . $data['media_description'] . ". ";
        }

        if (!empty($data['description'])) {
            $prompt .= substr($data['description'], 0, 100) . ". ";
        }

        $prompt .= "Style: Clean, modern, professional. High quality. Social media ready.";

        return $prompt;
    }
}