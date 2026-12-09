<?php

namespace App\Services\Outreach;

use App\Models\User;

/** Who did what, when (spatie activity_log, log name "outreach"). Never breaks the action it records. */
class OutreachAudit
{
    public function log(?User $by, $subject, string $action, array $properties = []): void
    {
        rescue(function () use ($by, $subject, $action, $properties) {
            $log = activity('outreach')->withProperties($properties);
            if ($by) {
                $log->causedBy($by);
            }
            ($subject ? $log->performedOn($subject) : $log)->log($action);
        }, null, false);
    }
}
