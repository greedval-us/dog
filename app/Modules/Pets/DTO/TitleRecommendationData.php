<?php

namespace App\Modules\Pets\DTO;

final readonly class TitleRecommendationData
{
    /**
     * @param  array<string,mixed>  $candidate
     * @return array{id:int,name:string,startsAt:string,closesAt:string,classLabel:string,contribution:string,eligible:bool,reason:?string,registered:bool,petId:int,optionKey:string}
     */
    public static function fromCandidate(array $candidate, string $code, ?string $via, string $locale): array
    {
        $event = $candidate['event'];
        $metadata = EventRegulationData::fromEvent($event, $locale);
        $name = implode(' · ', array_filter([
            $metadata['specialShowLabel'] ?? __('events.disciplines.'.$event->discipline, [], $locale),
            $metadata['showLegLabel'] ?? $metadata['rankLabel'] ?? null,
        ]));
        $result = self::contribution($code, $candidate['codes'][$code], $locale);
        if ($via !== null) {
            $result = __('title_progress.contribution.via', ['title' => self::awardName($via, $locale), 'result' => $result], $locale);
        }

        return [
            'id' => $event->id, 'name' => $name, 'startsAt' => $event->starts_at->toIso8601String(),
            'closesAt' => $event->closes_at->toIso8601String(), 'classLabel' => $candidate['classLabel'],
            'contribution' => $result, 'eligible' => $candidate['eligible'], 'reason' => $candidate['reason'],
            'registered' => $candidate['registered'], 'petId' => $candidate['petId'], 'optionKey' => $candidate['optionKey'],
        ];
    }

    /** @param array{rank:int,minimumParticipants:int} $opportunity */
    private static function contribution(string $code, array $opportunity, string $locale): string
    {
        $key = match (true) {
            $code === 'SHOW_GRADE' => 'show_grade',
            str_ends_with($code, '_BREED') => 'breed_winner',
            in_array($code, ['AGILITY_QUALIFICATION', 'NW_ODOR_TEST', 'NW_CLASS_QUALIFICATION'], true) => 'qualify',
            in_array($code, ['EAW', 'EAJW', 'EAVW', 'RW', 'RJW', 'RVW', 'MW', 'MJW', 'MVW', 'CIS_W', 'CIS_JW', 'CIS_VW'], true)
                || preg_match('/^[JV]?(?:CH_RKF_CERT|CLUB_WINNER|BREED_WINNER)$/', $code) === 1 => 'comparison',
            default => 'result',
        };
        $text = __('title_progress.contribution.'.$key, ['certificate' => self::awardName($code, $locale), 'rank' => $opportunity['rank']], $locale);
        if ($opportunity['minimumParticipants'] > 0) {
            $text .= ' '.__('title_progress.contribution.minimum', ['count' => $opportunity['minimumParticipants']], $locale);
        }

        return $text;
    }

    private static function awardName(string $code, string $locale): string
    {
        $key = 'events.regulated_awards.'.$code;
        $name = __($key, [], $locale);

        return $name === $key ? $code : $name;
    }
}
