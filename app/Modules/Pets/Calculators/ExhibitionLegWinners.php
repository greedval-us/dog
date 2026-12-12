<?php

namespace App\Modules\Pets\Calculators;

final readonly class ExhibitionLegWinners
{
    /** @var array<string,list<array<string,mixed>>> */
    private array $byEdition;

    /** @var array<string,array<int,true>> */
    private array $wonLegs;

    /** @var array<string,array{array<string,mixed>,array<string,mixed>}> */
    public array $pairs;

    /** @var array<string,mixed> */
    public array $latest;

    /**
     * The edition already includes the validated year. The first two distinct
     * second-leg entries suffice because a first-leg entry can exclude only itself.
     *
     * @param  list<array<string,mixed>>  $winners  Oldest first.
     * @param  array<string,mixed>  $policy
     */
    public function __construct(array $winners, array $policy)
    {
        $this->latest = $winners === [] ? [] : $winners[array_key_last($winners)]['details'];
        $byEdition = $wonLegs = $firstLeg = $secondLeg = [];
        foreach ($winners as $receipt) {
            $edition = $receipt['details']['showEdition'];
            $byEdition[$edition][] = $receipt;
            foreach ($policy['legs'] as $index => $leg) {
                if ($receipt['details']['showLeg'] !== $leg || $receipt['code'] !== $policy['codes'][$index]) {
                    continue;
                }
                $wonLegs[$edition][$index] = true;
                if ($index === 0) {
                    $firstLeg[] = $receipt;
                } elseif (count($secondLeg[$edition] ?? []) < 2) {
                    $secondLeg[$edition][$receipt['entry_id']] ??= $receipt;
                }
            }
        }
        $this->byEdition = $byEdition;
        $this->wonLegs = $wonLegs;
        $pairs = [];
        foreach ($firstLeg as $first) {
            $edition = $first['details']['showEdition'];
            if (isset($pairs[$edition])) {
                continue;
            }
            foreach ($secondLeg[$edition] ?? [] as $second) {
                if ($first['entry_id'] !== $second['entry_id']) {
                    $pairs[$edition] = [$first, $second];
                    break;
                }
            }
        }
        $this->pairs = $pairs;
    }

    /** @return list<array<string,mixed>> */
    public function receipts(?string $edition, ?int $year): array
    {
        $receipts = $this->byEdition[$edition] ?? [];

        return $year === null || ($receipts[0]['details']['showYear'] ?? null) === $year ? $receipts : [];
    }

    public function won(?string $edition, int $leg): bool
    {
        return isset($this->wonLegs[$edition][$leg]);
    }
}
