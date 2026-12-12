<?php

namespace App\Modules\Pets\Calculators;

use InvalidArgumentException;

final class NoseworkSimulation
{
    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private RegulatedEventRules $regulations) {}

    /**
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @return array{score:float,note:string,miss:bool,details:array{qualified:bool,max_score:int|float,hides:int,found:int,false_alerts:int,timeLimit:int,timedOut:bool}}
     */
    public function stage(array $plan, array $rules, bool $firstError, bool $secondError, float $duration, int $noseworkTimeLimit): array
    {
        $nosework = $this->balance;
        $advanced = in_array($plan['sport_class'] ?? '', ['nw_2', 'nw_3'], true);
        $odorTest = ($rules['regulation']['format'] ?? '') === 'odor_test';
        $secondAlert = $firstError && $secondError;
        $falseAlerts = (int) $firstError + (int) $secondAlert;
        $miss = $secondError && ! $secondAlert;
        $hides = $advanced ? 2 : 1;
        $stageScore = (float) $nosework['category_max_score'] - $falseAlerts * $nosework['false_alert_penalty'] - (int) $miss * $nosework['missed_hide_penalty'];
        if (($advanced && $falseAlerts > 0) || $falseAlerts >= 2 || (! $advanced && $miss) || ($odorTest && ($falseAlerts > 0 || $miss))) {
            $stageScore = 0.0;
        }
        $timedOut = round($duration, 2) > $noseworkTimeLimit;
        if ($timedOut) {
            $stageScore = 0.0;
        }
        $stageQualified = $stageScore >= $nosework['category_qualifying_score'];
        $extra = ['qualified' => $stageQualified, 'max_score' => $nosework['category_max_score'], 'hides' => $hides, 'found' => $hides - (int) $miss, 'false_alerts' => $falseAlerts,
            'timeLimit' => $noseworkTimeLimit, 'timedOut' => $timedOut];
        $note = $timedOut ? 'timeout' : ($falseAlerts > 0 ? 'false_alert' : ($miss ? 'missed_hide' : 'clear'));

        return ['score' => $stageScore, 'note' => $note, 'miss' => $miss, 'details' => $extra];
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $rules
     * @param  array<string,mixed>  $plan
     */
    public function timeLimit(array $snapshot, array $rules, array $plan): int
    {
        $timeLimit = $snapshot['nosework_time_limit'] ?? $this->regulations->noseworkTimeLimit($rules['regulation'] ?? [], $plan);
        if (! is_int($timeLimit) || $timeLimit < 1) {
            throw new InvalidArgumentException('Invalid saved nosework search time limit.');
        }

        return $timeLimit;
    }
}
