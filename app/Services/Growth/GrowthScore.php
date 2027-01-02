<?php

namespace App\Services\Growth;

/**
 * The Business Growth Score: fixed arithmetic on verified facts, never an AI opinion
 * (docs/growth-intelligence.md). A category without data is left out and lowers the coverage,
 * not the score. Below MIN_COVERAGE there is no score at all.
 */
class GrowthScore
{
    public const WEIGHTS = ['website' => 25, 'seo' => 30, 'social' => 15, 'information' => 20, 'content' => 10];

    public const MIN_COVERAGE = 50;

    public function calculate(?array $site, ?array $seo, ?array $social, ?array $business, ?int $pageSpeed): array
    {
        $scores = [
            'website' => $site ? $this->website($site, $pageSpeed) : null,
            'seo' => $seo['score'] ?? null,
            // No link on the site does not prove there is no profile: unknown, not zero.
            'social' => ($count = count(array_unique(array_column($social['profiles'] ?? [], 'platform')))) ? [1 => 50, 2 => 70, 3 => 85][$count] ?? 100 : null,
            'information' => $site && ! $site['thin'] && $business ? $this->information($business) : null,
            // Needs a connected account; public pages say nothing verifiable about it.
            'content' => null,
        ];
        $covered = $earned = 0;
        $categories = [];
        foreach (self::WEIGHTS as $key => $weight) {
            $categories[] = ['key' => $key, 'weight' => $weight, 'score' => $scores[$key]];
            if ($scores[$key] !== null) {
                $covered += $weight;
                $earned += $weight * $scores[$key];
            }
        }

        return [
            'value' => $covered >= self::MIN_COVERAGE ? (int) round($earned / $covered) : null,
            'coverage' => $covered,
            'confidence' => $covered >= 85 && count($site['pages'] ?? []) >= 3 ? 'high' : ($covered >= 65 ? 'medium' : 'low'),
            'categories' => $categories,
        ];
    }

    /** HTTPS 40, mobile viewport 30, first answer 30 (under 1 s full, under 3 s half). With PageSpeed: half of each. */
    private function website(array $site, ?int $pageSpeed): int
    {
        $base = ($site['https'] ? 40 : 0) + ($site['pages'][0]['viewport'] ? 30 : 0) + ($site['ms'] < 1000 ? 30 : ($site['ms'] < 3000 ? 15 : 0));

        return (int) round($pageSpeed === null ? $base : ($base + $pageSpeed) / 2);
    }

    /** What a visitor can learn about the business, 20 points each. */
    private function information(array $business): int
    {
        return 20 * count(array_filter([
            $business['name'] ?? null, $business['description'] ?? null,
            ($business['emails'] ?? []) || ($business['phones'] ?? []) || ($business['whatsapp'] ?? false),
            $business['offerings'] ?? null, $business['location'] ?? null,
        ]));
    }
}
