<?php

// Fixed inputs for the frozen v3 settlement reference protocols.
return static function (string $format): array {
    $discipline = match ($format) {
        'agility_combined' => 'agility',
        'odor_test' => 'nosework',
        'show_v1', 'show_v2' => 'conformation',
        'couple_ring' => 'couple',
        default => $format,
    };
    $stages = match ($format) {
        'agility' => ['opening', 'technical', 'finish'],
        'agility_combined' => ['agility_opening', 'agility_technical', 'agility_finish', 'jumping_opening', 'jumping_technical', 'jumping_finish'],
        'nosework' => ['interior', 'exterior', 'objects', 'transport'],
        'odor_test' => ['odor'],
        'canicross' => ['start', 'distance', 'finish'],
        'couple_ring' => ['type', 'uniformity', 'movement'],
        default => ['type', 'structure', 'movement'],
    };
    $plan = match ($discipline) {
        'agility' => ['sport_class' => 'agility_3'],
        'nosework' => ['sport_class' => 'nw_3', 'program' => 'pr1', 'test_type' => 'cinnamon'],
        'canicross' => ['sport_class' => 'canicross_open'],
        'conformation' => ['exhibition_class' => 'open'],
        default => [],
    };
    $regulation = ['version' => $format === 'show_v1' || $format === 'agility' ? 1 : 2, 'system' => 'rkf',
        'format' => $discipline === 'conformation' ? 'show' : $format, 'rank' => 'certificate', 'country' => 'RU'];
    if ($discipline === 'conformation') {
        $regulation = [...$regulation, 'rank' => 'cac_rkf_special', 'specialShow' => 'eurasia', 'showLeg' => 'president',
            'showYear' => 2026, 'showEdition' => '2026-10'];
    }
    $entries = [];
    foreach ([11, 25, 47, 68, 73] as $slot => $id) {
        $division = $slot === 3 ? 'second' : 'first';
        $breed = $division === 'second' ? 6 : 8;
        $snapshot = [
            'version' => 1, 'breed_id' => $breed,
            'stats' => array_fill_keys(['speed', 'strength', 'agility', 'endurance', 'obedience', 'intelligence'], 100),
            'states' => array_fill_keys(['health', 'energy', 'satiety', 'hydration', 'cleanliness', 'bond', 'mood'], 100),
            'profile' => ['breed_id' => $breed, 'sex' => 'male', 'race_category' => '2', 'registered' => true,
                'recognized_rkf' => true, 'has_nkp' => true, 'fci_group' => 8],
            'exterior' => ['type' => 100, 'structure' => 100, 'movement' => 100],
        ];
        if ($discipline === 'couple') {
            $snapshot['members'] = [
                [...$snapshot, 'id' => $id + 100, 'name' => 'Anchor', 'grade' => 'excellent', 'exhibition_class' => 'open'],
                [...$snapshot, 'id' => $id + 200, 'name' => 'Partner', 'grade' => 'excellent', 'exhibition_class' => 'open'],
            ];
        }
        if ($format === 'odor_test' && $id === 73) {
            $snapshot['nosework_time_limit'] = 1;
        }
        $entries[] = ['id' => $id, 'operation_token' => 'entry-'.$id, 'is_npc' => $slot === 3,
            'division' => $division, 'plan' => [...$plan, 'stages' => array_fill(0, count($stages), 'balanced')], 'snapshot' => $snapshot];
    }

    return [$discipline, ['version' => 3, 'stages' => $stages, 'regulation' => $regulation], 'reference-3', $entries, $discipline === 'couple', 2];
};
