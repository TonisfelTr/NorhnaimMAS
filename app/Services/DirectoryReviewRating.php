<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Relations\HasMany;

final class DirectoryReviewRating
{
    /**
     * @return array{average: ?float, count: int, counts: array<int, int>}
     */
    public static function fromFeedbacks(HasMany $feedbacks): array
    {
        $histogram = $feedbacks->whereIn('mark', [1, 2, 3, 4, 5])
            ->selectRaw('mark, COUNT(*) AS votes')
            ->groupBy('mark')
            ->pluck('votes', 'mark');

        $counts = [];
        $points = 0;
        foreach (range(5, 1) as $mark) {
            $counts[$mark] = (int) $histogram->get($mark, 0);
            $points += $mark * $counts[$mark];
        }

        $count = array_sum($counts);

        return [
            'average' => $count > 0 ? round($points / $count, 2) : null,
            'count' => $count,
            'counts' => $counts,
        ];
    }
}
