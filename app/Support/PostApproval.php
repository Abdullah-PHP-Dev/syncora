<?php

namespace App\Support;

use App\Models\Post;
use App\Models\SellerTeamMember;
use App\Models\User;
use App\Services\Notifications\Notify;
use App\Services\PackageAccessService;
use Illuminate\Support\Facades\Auth;

/**
 * Post approval ("Multi-user workflow", the post_approval plan module).
 *
 * When the organization's plan includes it, posts a team Member creates (or
 * sends to publish, or changes after approval) wait in "awaiting_approval"
 * until the owner or a workspace Admin approves them; the publisher only
 * sends pending/scheduled posts, so nothing goes out unapproved. The owner
 * and Admins publish directly and are the reviewers.
 *
 * Inside a workspace, UseSellerWorkspace runs the request as the owner
 * (Auth::user()) and keeps the acting teammate in the request attribute
 * 'workspace_member' - that teammate is who needs approval.
 */
class PostApproval
{
    public const STATUS = 'awaiting_approval';

    /** The teammate acting in this request, if any (null = the owner themselves). */
    public static function member(): ?SellerTeamMember
    {
        $member = request()?->attributes->get('workspace_member');

        return $member instanceof SellerTeamMember ? $member : null;
    }

    /** Does the plan of the account this request runs as include post approval? */
    public static function enabled(?User $owner = null): bool
    {
        $owner ??= Auth::user();

        return $owner && app(PackageAccessService::class)->allows($owner, 'post_approval', true);
    }

    /** Must what this request creates or changes wait for a reviewer? */
    public static function required(?User $owner = null): bool
    {
        $member = self::member();

        return $member !== null && ! $member->isAdmin() && self::enabled($owner);
    }

    /** May this request approve or reject posts? Owner or workspace Admin, on a plan with approval. */
    public static function canReview(?User $owner = null): bool
    {
        $member = self::member();

        return self::enabled($owner) && ($member === null || $member->isAdmin());
    }

    /** Who asked, for the approval record (the teammate's own account, not the owner's). */
    public static function requester(): array
    {
        $member = self::member();
        $person = $member?->user ?? request()?->attributes->get('workspace_actor');

        return ['requested_by' => $person?->id, 'requested_by_name' => $member?->name ?: $person?->name ?: $member?->email, 'requested_at' => now()->toIso8601String()];
    }

    /** Put these posts (one submission, all platforms) in the approval queue and tell the reviewers. */
    public static function submit(iterable $posts): void
    {
        $requester = self::requester();
        $first = null;
        foreach ($posts as $post) {
            $meta = $post->platform_metadata ?? [];
            $meta['approval'] = $requester + ['state' => 'awaiting'];
            $post->forceFill(['status' => self::STATUS, 'platform_metadata' => $meta])->save();
            $first ??= $post;
        }
        if ($first) {
            rescue(fn () => Notify::event('publishing.approval_requested', [
                'workspace' => (int) $first->user_id, 'subject' => $first,
                'params' => ['requester' => $requester['requested_by_name'] ?? '', 'title' => \Illuminate\Support\Str::limit((string) ($first->title ?: $first->content), 60)],
                'url' => route('admin.posts.preview', [$first->id, $first->platform]), 'dedup' => 'approval:'.($first->group_id ?? $first->id),
            ]), null, false);
        }
    }

    /** Tell the teammate who asked what the reviewer decided. */
    public static function notifyDecision(Post $post, bool $approved, ?string $reason = null): void
    {
        $requester = $post->platform_metadata['approval']['requested_by'] ?? null;
        if (! $requester) {
            return;
        }
        rescue(fn () => Notify::event($approved ? 'publishing.post_approved' : 'publishing.post_rejected', [
            'workspace' => (int) $post->user_id, 'subject' => $post, 'users' => [(int) $requester],
            'params' => ['title' => \Illuminate\Support\Str::limit((string) ($post->title ?: $post->content), 60), 'reason' => (string) ($reason ?: '-')],
            'url' => route('admin.posts.preview', [$post->id, $post->platform]), 'dedup' => 'decided:'.$post->id.':'.now()->timestamp,
        ]), null, false);
    }
}
