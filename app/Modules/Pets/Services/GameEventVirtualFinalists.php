<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\ShowGroupRules;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\GameEventProtocol;
use App\Modules\Pets\Enums\ExhibitionClass;
use InvalidArgumentException;

final class GameEventVirtualFinalists
{
    public function __construct(private ShowGroupRules $groups, private GameEventRandomness $randomness, private RegulatedEventRules $regulations) {}

    /** The caller holds the ring lock. Available is the total space left after admitting players. */
    public function fill(GameEvent $ring, GameEvent $source, int $available): void
    {
        if ($available < 1 || ! EventRegulationData::isGroupRing($ring) || $source->status !== 'settled'
            || $source->id !== ($ring->rules['linked_show_id'] ?? null) || $source->discipline !== 'conformation'
            || ! EventRegulationData::isRegulated($source) || ! in_array($ring->status, ['registration', 'frozen'], true)) {
            return;
        }

        $regulation = EventRegulationData::rules($ring);
        $families = [];
        $entries = $source->entries()->where('is_npc', true)->where('status', 'completed')
            ->whereNotNull('snapshot->show_family->family')->orderBy('id')->get(['id', 'status', 'snapshot', 'plan', 'result']);
        foreach ($entries as $entry) {
            $member = $this->admittedMember($entry, $regulation['system'] ?? 'rkf');
            if ($member !== null) {
                $families[$member['show_family']['family']][$member['id']] ??= $member;
            }
        }

        foreach ($families as $family => $candidates) {
            $members = $this->selectMembers($ring->discipline, array_values($candidates));
            if ($members === []) {
                continue;
            }
            $this->freezeTeam($ring, (string) $family, $members);
            if (--$available === 0) {
                break;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function admittedMember(GameEventEntry $entry, string $system): ?array
    {
        $snapshot = $entry->snapshot;
        $family = $snapshot['show_family'] ?? null;
        $class = $entry->plan['exhibition_class'] ?? null;
        $grade = $entry->result['grade'] ?? null;
        if (($entry->result['eliminated'] ?? false) || ! is_string($class) || ExhibitionClass::tryFrom($class) === null || ! is_string($grade)) {
            return null;
        }
        if ($this->groups->memberReason(['status' => $entry->status, 'class' => $class, 'grade' => $grade], $system, true) !== null) {
            return null;
        }
        if (! is_array($family) || ! is_string($family['family'] ?? null) || trim($family['family']) === ''
            || ! is_int($family['dog_id'] ?? null) || $family['dog_id'] >= 0
            || ! is_int($snapshot['breed_id'] ?? null) || $snapshot['breed_id'] < 1 || ! in_array($snapshot['sex'] ?? null, ['male', 'female'], true)
            || ! is_string($snapshot['name'] ?? null) || trim($snapshot['name']) === ''
            || ! is_int($snapshot['age_months'] ?? null) || ($snapshot['version'] ?? null) !== GameEventProtocol::SNAPSHOT_VERSION
            || ! isset($snapshot['exterior']['type'], $snapshot['exterior']['structure'], $snapshot['exterior']['movement'])
            || ! is_array($snapshot['stats'] ?? null) || ! is_array($snapshot['states'] ?? null)) {
            return null;
        }

        unset($snapshot['offspring'], $snapshot['regulation'], $snapshot['show_presentation_multipliers']);

        return [...$snapshot, 'id' => $family['dog_id'], 'exhibition_class' => $class, 'grade' => $grade, 'show_entry_id' => $entry->id];
    }

    /**
     * @param  list<array<string,mixed>>  $candidates
     * @return list<array<string,mixed>>
     */
    private function selectMembers(string $discipline, array $candidates): array
    {
        $isProgeny = $discipline === 'progeny';
        $maximum = $isProgeny
            ? $this->regulations->offspringLimits()['max'] + 1
            : (ShowGroupRules::MEMBER_LIMITS[$discipline]['max'] ?? throw new InvalidArgumentException('Unknown collective show discipline.'));
        foreach ($candidates as $anchor) {
            $members = [$anchor];
            foreach ($candidates as $candidate) {
                if ($candidate['id'] === $anchor['id']) {
                    continue;
                }
                $compatible = $isProgeny
                    ? ($candidate['show_family']['parent_id'] ?? null) === $anchor['id'] && $candidate['breed_id'] === $anchor['breed_id']
                    : $this->groups->candidateReason($discipline, $this->identity($anchor), $this->identity($candidate)) === null;
                if ($compatible) {
                    $members[] = $candidate;
                    if (count($members) === $maximum) {
                        break;
                    }
                }
            }
            if ($isProgeny ? $this->regulations->allowsOffspringCount(count($members) - 1)
                : $this->groups->compositionReason($discipline, array_map($this->identity(...), $members)) === null) {
                return $members;
            }
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $member
     * @return array{id:int,breed_id:int,sex:string,owner_id:?int,breeder_key:?string,kennel_key:?string}
     */
    private function identity(array $member): array
    {
        $family = $member['show_family'];

        return ['id' => $member['id'], 'breed_id' => $member['breed_id'], 'sex' => $member['sex'],
            'owner_id' => is_int($family['owner_id'] ?? null) ? $family['owner_id'] : null,
            'breeder_key' => is_string($family['breeder_key'] ?? null) ? $family['breeder_key'] : null,
            'kennel_key' => is_string($family['kennel_key'] ?? null) ? $family['kennel_key'] : null];
    }

    /** @param non-empty-list<array<string,mixed>> $members */
    private function freezeTeam(GameEvent $ring, string $family, array $members): void
    {
        $anchor = $members[0];
        $others = array_slice($members, 1);
        $isProgeny = EventRegulationData::isProgenyRing($ring);
        $key = $ring->id.':show-family:'.$family;
        $offspring = $isProgeny ? array_map(static fn (array $child): array => [
            'id' => $child['id'], 'name' => $child['name'], 'exterior' => $child['exterior'], 'titles' => [],
        ], $others) : [];
        $ring->entries()->firstOrCreate(['operation_token' => $this->randomness->token($key)], [
            'registration_hash' => hash('sha256', $key), 'is_npc' => true, 'status' => 'frozen', 'fee' => 0,
            'division' => $ring->discipline.':breed-'.$anchor['breed_id'], 'gear_ids' => [],
            'plan' => ['stages' => ['balanced', 'balanced', 'balanced'], ($isProgeny ? 'offspring_ids' : 'member_ids') => array_column($others, 'id')],
            'snapshot' => [...$anchor, 'exhibition_class' => null, 'gear' => [], 'modifiers' => [], 'regulation' => EventRegulationData::rules($ring),
                'members' => $members, 'offspring' => $offspring],
        ]);
    }
}
