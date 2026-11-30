<?php

namespace Tests\Fixtures;

use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use Closure;
use Illuminate\Support\Facades\DB;

final class ObservedEventResults extends RegulatedEventResults
{
    public function __construct(private RegulatedEventResults $inner, private Closure $afterCalculation) {}

    public function calculate(string $discipline, array $rules, string $seed, array $entries, bool $groupRing, int $showPlacements): RegulatedEventCalculation
    {
        $result = $this->inner->calculate($discipline, $rules, $seed, $entries, $groupRing, $showPlacements);
        ($this->afterCalculation)(DB::transactionLevel(), $result);

        return $result;
    }
}
