<?php

namespace App\Services\PlatformEngagement\Reports;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whose data a report may read. The ONLY way a resolver learns which rows belong to the
 * recipient: an account owner (seller) gets their own account plus the workspaces they own
 * (users rows with workspace_owner_id = them). Anyone else - team members, workspace
 * rows, staff - gets an empty scope, so every figure is empty (never another customer's).
 */
final class ReportScope
{
    /** @param int[] $accountIds */
    private function __construct(public readonly int $personId, public readonly array $accountIds) {}

    public static function for(User $person): self
    {
        if (! $person->hasRole('seller') || $person->workspace_owner_id || $person->isWorkspaceAccount()) {
            return new self((int) $person->id, []);
        }
        $ids = DB::table('users')->where('workspace_owner_id', $person->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return new self((int) $person->id, array_values(array_unique([(int) $person->id, ...$ids])));
    }

    public function isEmpty(): bool
    {
        return $this->accountIds === [];
    }

    public function key(): string
    {
        return $this->personId.':'.md5(implode(',', $this->accountIds));
    }
}
