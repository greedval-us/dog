<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\Enums\GameEventDiscipline;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class ScheduledEventRules
{
    private DateTimeImmutable $epoch;

    /**
     * @param  array<string,mixed>  $calendar
     * @param  array<string,mixed>  $regulations
     * @param  list<int>  $breedIds
     */
    public function __construct(
        private array $calendar,
        private array $regulations,
        private array $breedIds,
        private bool $noseworkStrictFirstPlace = true,
    ) {
        $this->epoch = (new DateTimeImmutable($calendar['epoch'], new DateTimeZone('UTC')))->setTime(0, 0);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    public function regulation(string $discipline, string $frequency, DateTimeInterface $at, bool $odorTest = false, bool $specialty = false, array $overrides = []): array
    {
        $calendar = $this->calendar;
        $date = DateTimeImmutable::createFromInterface($at)->setTimezone($this->epoch->getTimezone())->setTime(0, 0);
        $day = (int) $this->epoch->diff($date)->format('%a');
        $choices = $calendar['disciplines'][$discipline][$frequency];
        $choice = $overrides !== [] ? $overrides : ($specialty ? ['rank' => 'specialty'] : $choices[$day % count($choices)]);
        $international = ($choice['system'] ?? 'rkf') === 'fci';
        $country = $international ? ($choice['country'] ?? $calendar['international_countries'][intdiv($day, count($choices)) % count($calendar['international_countries'])]) : 'RU';
        $judge = $calendar['judges'][($day + intdiv($day, $calendar['judge_rotation_days'])) % count($calendar['judges'])];
        $regulation = [
            'version' => $this->regulations['version'], 'system' => $international ? 'fci' : 'rkf',
            'rank' => $choice['rank'], 'format' => $odorTest ? 'odor_test' : ($choice['format'] ?? $discipline),
            'country' => $country, 'region' => $international ? strtolower($country) : $calendar['regions'][$day % count($calendar['regions'])],
            'judgeId' => $judge['id'], 'judgeName' => $judge['name'],
            'sourceUrl' => $this->regulations['sources'][match ($discipline) {
                'conformation', 'progeny' => $international ? 'fci_shows_2026' : 'rkf_shows_2026',
                'agility' => $international ? 'fci_agility' : 'rkf_agility_2026',
                'nosework' => 'rkf_nosework_2026_09', 'canicross' => 'rkf_racing_2026_06',
                default => throw new \InvalidArgumentException('Unknown scheduled event discipline.'),
            }],
            'sportScope' => $choice['sportScope'] ?? 'general',
        ];
        if ($odorTest) {
            $regulation['rank'] = 'qualifying';
        }
        if ($choice['rank'] === 'specialty' && ! isset($choice['breedId'])) {
            if ($this->breedIds !== []) {
                $regulation['breedId'] = $this->breedIds[$day % count($this->breedIds)];
            } else {
                $regulation['rank'] = 'cac_cf';
            }
        }
        if ($regulation['sportScope'] === 'breed') {
            if ($this->breedIds !== []) {
                // Count breed slots independently of the day parity that selects the event format.
                $rotation = $frequency === 'weekly' ? intdiv($day, 7 * count($choices)) : $day;
                $regulation['breedId'] = $this->breedIds[$rotation % count($this->breedIds)];
            } else {
                $regulation['sportScope'] = 'general';
            }
        }
        if ($discipline === 'agility' && ! $international && in_array($regulation['rank'], ['certificate', 'championship', 'cup', 'cac_rkf', 'cac_rkf_special'], true)) {
            $regulation['format'] = 'agility_combined';
        }
        if ($discipline === 'nosework' && in_array($regulation['rank'], ['certificate', 'championship', 'cup', 'cac_rkf', 'cac_rkf_special'], true)) {
            $regulation['certificatePolicy'] = $this->noseworkStrictFirstPlace ? NoseworkEntryRules::FIRST_PLACE : NoseworkEntryRules::STANDARD_PLACEMENTS;
        }
        $titleSource = match (true) {
            GameEventDiscipline::from($discipline)->isExhibition() => $international ? InternationalChampionships::SHOW_SOURCE : 'rkf_championships',
            $international && $discipline === 'agility' => InternationalChampionships::AGILITY_SOURCE,
            default => 'rkf_sport_titles',
        };
        $regulation['sources'] = [
            ['key' => 'discipline', 'url' => $regulation['sourceUrl']],
            ['key' => $titleSource, 'url' => $this->regulations['sources'][$titleSource]],
        ];

        return [...$regulation, ...$overrides];
    }
}
