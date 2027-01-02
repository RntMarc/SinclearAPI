<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsEngine;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsScoreCalculator;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsStateProjector;

final class DoomlingsEngineTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function buildSyntheticCatalog(): array
    {
        $cards = [
            'age-the-birth-of-life' => $this->card('age-the-birth-of-life', 'age', ['colorless'], [], null),
            'age-flourish' => $this->card('age-flourish', 'age', ['green'], [], null),
            'age-arid-lands' => $this->card('age-arid-lands', 'age', ['red'], [], null),
            'age-age-of-peace' => $this->card('age-age-of-peace', 'age', ['blue'], [], null),
            'age-reforestation' => $this->card('age-reforestation', 'age', ['green'], [], null),
            'age-the-messiah' => $this->card('age-the-messiah', 'age', ['red'], [], null),
            'age-birth-of-a-hero' => $this->card('age-birth-of-a-hero', 'age', ['green'], [], null),
            'age-coastal-formations' => $this->card('age-coastal-formations', 'age', ['green'], [], null),
            'age-comet-showers' => $this->card('age-comet-showers', 'age', ['red'], [], null),
            'age-eclipse' => $this->card('age-eclipse', 'age', ['purple'], [], null),
            'age-lunar-retreat' => $this->card('age-lunar-retreat', 'age', ['blue'], [], null),
            'catastrophe-super-volcano' => $this->card('catastrophe-super-volcano', 'catastrophe', ['red'], ['catastrophe'], null),
            'catastrophe-overpopulation' => $this->card('catastrophe-overpopulation', 'catastrophe', ['green'], ['catastrophe'], null),
            'catastrophe-grey-goo' => $this->card('catastrophe-grey-goo', 'catastrophe', ['colorless'], ['catastrophe'], null),
            'catastrophe-ai-takeover' => $this->card('catastrophe-ai-takeover', 'catastrophe', ['purple'], ['catastrophe'], null),
            'catastrophe-the-big-one' => $this->card('catastrophe-the-big-one', 'catastrophe', ['green'], ['catastrophe'], null),
            'catastrophe-the-four-horsemen' => $this->card('catastrophe-the-four-horsemen', 'catastrophe', ['colorless'], ['catastrophe'], null),

            'trait-adorable' => $this->card('trait-adorable', 'trait', ['purple'], ['effectless'], 4),
            'trait-antlers' => $this->card('trait-antlers', 'trait', ['red'], ['effectless'], 3),
            'trait-bark' => $this->card('trait-bark', 'trait', ['green'], ['effectless'], 2),
            'trait-blubber' => $this->card('trait-blubber', 'trait', ['blue'], ['effectless'], 4),
            'trait-confusion' => $this->card('trait-confusion', 'trait', ['colorless'], ['effectless'], -2),
            'trait-deep-roots' => $this->card('trait-deep-roots', 'trait', ['green'], ['effectless'], 2),
            'trait-fangs' => $this->card('trait-fangs', 'trait', ['red'], ['effectless'], 1),
            'trait-fear' => $this->card('trait-fear', 'trait', ['colorless'], ['effectless'], 1),
            'trait-gills' => $this->card('trait-gills', 'trait', ['blue'], ['effectless'], 1),
            'trait-leaves' => $this->card('trait-leaves', 'trait', ['green'], ['effectless'], 1),
            'trait-migratory' => $this->card('trait-migratory', 'trait', ['blue'], ['effectless'], 2),
            'trait-nocturnal' => $this->card('trait-nocturnal', 'trait', ['purple'], ['effectless'], 3),
            'trait-quick' => $this->card('trait-quick', 'trait', ['red'], ['effectless'], 2),
            'trait-saudade' => $this->card('trait-saudade', 'trait', ['colorless'], ['effectless'], 2),
            'trait-spiny' => $this->card('trait-spiny', 'trait', ['blue'], ['effectless'], 1),
            'trait-stone-skin' => $this->card('trait-stone-skin', 'trait', ['red'], ['effectless'], 2),
            'trait-woody-stems' => $this->card('trait-woody-stems', 'trait', ['green'], ['effectless'], 1),

            'trait-introspective' => $this->card('trait-introspective', 'trait', ['colorless'], ['action'], 1),
            'trait-iridescent-scales' => $this->card('trait-iridescent-scales', 'trait', ['blue'], ['action'], 1),
            'trait-propagation' => $this->card('trait-propagation', 'trait', ['green'], ['action'], 1),
            'trait-teeth' => $this->card('trait-teeth', 'trait', ['purple'], ['gene_pool'], 1),
            'trait-warm-blood' => $this->card('trait-warm-blood', 'trait', ['red'], ['gene_pool'], -1),
            'trait-brute-strength' => $this->card('trait-brute-strength', 'trait', ['red'], ['gene_pool'], 4),
            'trait-chromatophores' => $this->card('trait-chromatophores', 'trait', ['blue'], ['play_when'], 0),
            'trait-parasitic' => $this->card('trait-parasitic', 'trait', ['purple'], ['play_when'], -2),
            'trait-self-awareness' => $this->card('trait-self-awareness', 'trait', ['colorless'], ['play_when'], -1),
            'trait-endurance' => $this->card('trait-endurance', 'trait', ['red'], ['persistent'], 1),
            'trait-swarm-1' => $this->card('trait-swarm-1', 'trait', ['green'], ['drop_of_life'], 'variable'),
            'trait-swarm-2' => $this->card('trait-swarm-2', 'trait', ['green'], ['drop_of_life'], 'variable'),
            'trait-kidney-1' => $this->card('trait-kidney-1', 'trait', ['red'], ['drop_of_life'], 'variable'),
            'trait-kidney-2' => $this->card('trait-kidney-2', 'trait', ['red'], ['drop_of_life'], 'variable'),
            'trait-altruistic' => $this->card('trait-altruistic', 'trait', ['colorless'], ['drop_of_life'], 'variable'),
            'trait-gratitude' => $this->card('trait-gratitude', 'trait', ['colorless'], ['drop_of_life'], 'variable'),

            'trait-echolocation' => $this->card('trait-echolocation', 'trait', ['blue'], ['dominant', 'persistent'], 4),
            'trait-denial' => $this->card('trait-denial', 'trait', ['colorless'], ['dominant', 'persistent'], 4),
            'trait-heroic' => $this->card('trait-heroic', 'trait', ['green'], ['dominant', 'requirement'], 7),
            'trait-tiny' => $this->card('trait-tiny', 'trait', ['blue'], ['dominant', 'drop_of_life'], 17),
            'trait-immunity' => $this->card('trait-immunity', 'trait', ['blue'], ['dominant', 'drop_of_life'], 4),
            'trait-apex-predator' => $this->card('trait-apex-predator', 'trait', ['red'], ['dominant', 'drop_of_life'], 4),
            'trait-pack-behavior' => $this->card('trait-pack-behavior', 'trait', ['green'], ['dominant', 'drop_of_life'], 3),
            'trait-sentience' => $this->card('trait-sentience', 'trait', ['red'], ['dominant', 'drop_of_life', 'worlds_end'], 2),
            'trait-viral' => $this->card('trait-viral', 'trait', ['purple'], ['dominant', 'drop_of_life', 'worlds_end'], 2),
            'trait-faith' => $this->card('trait-faith', 'trait', ['colorless'], ['dominant', 'worlds_end'], 4),
            'trait-hyper-intelligence' => $this->card('trait-hyper-intelligence', 'trait', ['red'], ['dominant', 'worlds_end'], 4),
            'trait-persuasive' => $this->card('trait-persuasive', 'trait', ['purple'], ['action'], 2),
            'trait-telekinetic' => $this->card('trait-telekinetic', 'trait', ['purple'], ['action'], 2),
            'trait-tentacles' => $this->card('trait-tentacles', 'trait', ['blue'], ['action'], 2),
            'trait-symbiosis' => $this->card('trait-symbiosis', 'trait', ['green'], ['dominant', 'drop_of_life'], 3),
            'trait-optimistic-nihilism' => $this->card('trait-optimistic-nihilism', 'trait', ['colorless'], ['dominant'], 4),
            'age-natural-harmony' => $this->card('age-natural-harmony', 'age', ['green'], [], null),
        ];

        return $cards;
    }

    /**
     * @param list<string> $colors
     * @param list<string> $subtypes
     * @return array<string, mixed>
     */
    private function card(string $key, string $type, array $colors, array $subtypes, int|string|null $points): array
    {
        return [
            'cardKey' => $key,
            'cardType' => $type,
            'colors' => $colors,
            'subtypes' => $subtypes,
            'points' => $points,
            'copies' => 1,
        ];
    }

    public function testScoreCalculatorHandlesVariableTraitsDropOfLifeAndFinalCatastrophes(): void
    {
        $catalog = $this->buildSyntheticCatalog();
        $scorer = new DoomlingsScoreCalculator();

        $results = $scorer->scoreAll([
            [
                'seatIndex' => 0,
                // Swarm(2 across all) + Tiny(17 - 4 = 13) + Confusion(-2) + Immunity(4 + 2 for 1 neg = 6)
                'traitKeys' => ['trait-swarm-1', 'trait-tiny', 'trait-confusion', 'trait-immunity'],
                'genePool' => 6,
                'handCount' => 3,
            ],
            [
                'seatIndex' => 1,
                // Swarm(2) + Kidney1(2) + Kidney2(2) + Altruistic(5) + Bark(2) = 13 face value; 5 traits (most -> Grey Goo -5)
                'traitKeys' => ['trait-swarm-2', 'trait-kidney-1', 'trait-kidney-2', 'trait-altruistic', 'trait-bark'],
                'genePool' => 5,
                'handCount' => 2,
            ],
        ], $catalog, 'catastrophe-grey-goo');

        // Seat 0: face = 2 + 17 - 2 + 4 = 21; bonus = -4 (Tiny) + 2 (Immunity) = -2; cat = 0 => 19
        self::assertSame(21, $results[0]['faceValueScore']);
        self::assertSame(-2, $results[0]['bonusScore']);
        self::assertSame(0, $results[0]['catastropheScore']);
        self::assertSame(19, $results[0]['totalScore']);
        self::assertTrue($results[0]['isWinner']);
        self::assertSame(1, $results[0]['placement']);

        // Seat 1: face = 2 + 2 + 2 + 5 + 2 = 13; bonus = 0; cat = -5 (Grey Goo most traits) => 8
        self::assertSame(13, $results[1]['faceValueScore']);
        self::assertSame(-5, $results[1]['catastropheScore']);
        self::assertSame(8, $results[1]['totalScore']);
        self::assertFalse($results[1]['isWinner']);
        self::assertSame(2, $results[1]['placement']);
    }

    public function testScoreCalculatorAiTakeoverOverridesNonDominantColorlessTraits(): void
    {
        $catalog = $this->buildSyntheticCatalog();
        $scorer = new DoomlingsScoreCalculator();

        $results = $scorer->scoreAll([
            [
                'seatIndex' => 0,
                // Confusion (-2 -> 2) + Altruistic (var -> 2) + Denial (dominant -> stays 4)
                'traitKeys' => ['trait-confusion', 'trait-altruistic', 'trait-denial'],
                'genePool' => 8,
                'handCount' => 0,
            ],
        ], $catalog, 'catastrophe-ai-takeover');

        self::assertSame(8, $results[0]['totalScore']);
    }

    public function testDominantLimitAndPlayWhenChromatophores(): void
    {
        $catalog = $this->buildSyntheticCatalog();
        $engine = new DoomlingsEngine();
        $init = $engine->createInitialState(['u1', 'u2'], $catalog, 42);
        $state = $init['state'];

        // Put 2 Dominants in u1's pile -> 3rd Dominant cannot be played
        $state['players'][0]['traitPile'] = ['trait-echolocation', 'trait-denial'];
        $state['players'][0]['hand'] = ['trait-tiny', 'trait-introspective', 'trait-bark', 'trait-gills', 'trait-fangs'];
        $state['players'][1]['hand'] = ['trait-chromatophores', 'trait-adorable', 'trait-leaves', 'trait-quick', 'trait-spiny'];

        self::assertFalse($engine->canPlayTrait($state, 0, 'trait-tiny', $catalog));
        self::assertTrue($engine->canPlayTrait($state, 0, 'trait-introspective', $catalog));

        // u1 plays Introspective (Draw 4) -> opens Play-When window for u2 (Chromatophores)
        $res = $engine->applyAction($state, 0, ['type' => 'play_trait', 'cardKey' => 'trait-introspective'], $catalog);
        $state = $res['state'];
        self::assertSame('play_when', $state['phase']);

        // u2 responds with Chromatophores -> cancels Draw 4!
        $res2 = $engine->applyAction($state, 1, ['type' => 'play_when', 'cardKey' => 'trait-chromatophores'], $catalog);
        $state = $res2['state'];
        self::assertContains('trait-chromatophores', $state['players'][1]['traitPile']);
        self::assertContains('trait-introspective', $state['players'][0]['traitPile']);
        // Turn advanced to player 1 (after player 0 stabilized to 5)
        self::assertSame(1, $state['activePlayerSeat']);
        self::assertCount(5, $state['players'][0]['hand']);
    }

    public function testFullSimulatedGameReachesWorldsEndAndScoresCleanly(): void
    {
        $catalog = $this->buildSyntheticCatalog();
        $engine = new DoomlingsEngine();
        $projector = new DoomlingsStateProjector($engine);

        $init = $engine->createInitialState(['u1', 'u2'], $catalog, 1337);
        $state = $init['state'];

        // Verify anti-cheat projection hides opponent hands
        $view0 = $projector->projectForSeat($state, 0, $catalog);
        self::assertIsArray($view0['players'][0]['hand']);
        self::assertNull($view0['players'][1]['hand']);

        $steps = 0;
        while ($state['phase'] !== 'finished' && $steps < 250) {
            $steps++;
            if ($state['phase'] === 'play_when') {
                $win = $state['playWhenWindow'];
                $seat = (int) $win['queue'][(int) $win['currentIdx']]['seat'];
                $state = $engine->applyAction($state, $seat, ['type' => 'pass_play_when'], $catalog)['state'];
                continue;
            }
            if ($state['phase'] === 'prompt') {
                $p = $state['pendingPrompt'];
                $seat = (int) $p['seatIndex'];
                $sel = $this->pickPromptSelection($p);
                $state = $engine->applyAction($state, $seat, ['type' => 'resolve_prompt', 'selection' => $sel], $catalog)['state'];
                continue;
            }
            $seat = (int) $state['activePlayerSeat'];
            $playable = $engine->getPlayableCardKeys($state, $seat, $catalog);
            if ($playable !== []) {
                $state = $engine->applyAction($state, $seat, ['type' => 'play_trait', 'cardKey' => $playable[0]], $catalog)['state'];
            } else {
                $state = $engine->applyAction($state, $seat, ['type' => 'skip_unplayable'], $catalog)['state'];
            }
        }

        self::assertSame('finished', $state['phase'], 'Simulated match must reach finished state');
        self::assertIsArray($state['scores']);
        self::assertCount(2, $state['scores']);
        self::assertGreaterThanOrEqual(1, count($state['catastrophesRevealed']));
    }

    public function testColorlessIsNotAColorForHyperIntelligencePersuasiveNaturalHarmonyAndSwaps(): void
    {
        $catalog = $this->buildSyntheticCatalog();
        $engine = new DoomlingsEngine();
        $projector = new DoomlingsStateProjector($engine);

        $init = $engine->createInitialState(['u1', 'u2'], $catalog, 77);
        $state = $init['state'];

        // 1. Persuasive only offers base colors (never colorless) and rejects colorless
        $state['players'][0]['hand'] = ['trait-persuasive', 'trait-fear'];
        $state['players'][1]['hand'] = ['trait-confusion'];
        $res = $engine->applyAction($state, 0, ['type' => 'play_trait', 'cardKey' => 'trait-persuasive'], $catalog);
        $state = $res['state'];
        self::assertSame('prompt', $state['phase']);
        self::assertSame('persuasive', $state['pendingPrompt']['op']);
        $optionIds = array_column($state['pendingPrompt']['options'], 'id');
        self::assertSame(['blue', 'green', 'red', 'purple'], $optionIds);

        try {
            $engine->applyAction($state, 0, ['type' => 'resolve_prompt', 'selection' => 'colorless'], $catalog);
            self::fail('Colorless must be rejected by persuasive');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('invalid_color', $e->getMessage());
        }

        // Resolve persuasive with red, then check Natural Harmony allows colorless after colorless
        $state = $engine->applyAction($state, 0, ['type' => 'resolve_prompt', 'selection' => 'red'], $catalog)['state'];
        $state['currentAgeKey'] = 'age-natural-harmony';
        $state['lastTraitPlayedColors'] = [];
        $state['lastTraitPlayedColor'] = null;
        $state['players'][1]['hand'] = ['trait-fear', 'trait-bark'];
        self::assertTrue($engine->canPlayTrait($state, 1, 'trait-fear', $catalog));

        // After playing green, green is blocked, colorless is still allowed
        $state['lastTraitPlayedColors'] = ['green'];
        self::assertFalse($engine->canPlayTrait($state, 1, 'trait-bark', $catalog));
        self::assertTrue($engine->canPlayTrait($state, 1, 'trait-fear', $catalog));

        // 2. Telekinetic (same color) rejects colorless and different colors
        $state['phase'] = 'player_turn';
        $state['activePlayerSeat'] = 0;
        $state['turnState']['traitsRemaining'] = 1;
        $state['players'][0]['traitPile'] = ['trait-fear', 'trait-bark'];
        $state['players'][1]['traitPile'] = ['trait-confusion', 'trait-leaves', 'trait-antlers'];
        $state['players'][0]['hand'] = ['trait-telekinetic'];
        $state['currentAgeKey'] = 'age-the-birth-of-life';

        $resSwap = $engine->applyAction($state, 0, ['type' => 'play_trait', 'cardKey' => 'trait-telekinetic'], $catalog);
        $swapState = $resSwap['state'];
        self::assertSame('prompt', $swapState['phase']);
        $swapCardKeys = array_column($swapState['pendingPrompt']['options'], 'cardKey');
        self::assertNotContains('trait-fear', $swapCardKeys);
        self::assertNotContains('trait-confusion', $swapCardKeys);

        // Selecting green + red for Telekinetic must fail
        try {
            $engine->applyAction($swapState, 0, ['type' => 'resolve_prompt', 'selection' => ['0:trait-bark', '1:trait-antlers']], $catalog);
            self::fail('Telekinetic must reject different colors');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('invalid_color_pair', $e->getMessage());
        }

        // Selecting green + green succeeds
        $doneSwap = $engine->applyAction($swapState, 0, ['type' => 'resolve_prompt', 'selection' => ['0:trait-bark', '1:trait-leaves']], $catalog)['state'];
        self::assertContains('trait-leaves', $doneSwap['players'][0]['traitPile']);
        self::assertContains('trait-bark', $doneSwap['players'][1]['traitPile']);

        // 3. Hyper-Intelligence at World's End only offers base colors
        $doneSwap['discardPile'] = ['trait-fear', 'trait-bark'];
        $proj = $projector->projectForSeat($doneSwap, 0, $catalog);
        self::assertSame(['trait-fear', 'trait-bark'], $proj['discardPile']);

        $weState = $doneSwap;
        $weState['phase'] = 'player_turn';
        $weState['pendingPrompt'] = null;
        $weState['players'][0]['traitPile'][] = 'trait-hyper-intelligence';
        $weState['effectQueue'] = [['op' => 'we_hyper_intelligence', 'seat' => 0]];
        $weState['turnState']['traitsRemaining'] = 0;
        // Trigger queue via skip_optional_play
        $weState['turnState']['extraPlayOptional'] = true;
        $weState['activePlayerSeat'] = 0;
        $weRes = $engine->applyAction($weState, 0, ['type' => 'skip_optional_play'], $catalog)['state'];
        self::assertSame('we_hyper_intelligence', $weRes['pendingPrompt']['op']);
        self::assertSame(['blue', 'green', 'red', 'purple'], array_column($weRes['pendingPrompt']['options'], 'id'));
    }

    /** @param array<string, mixed> $prompt */
    private function pickPromptSelection(array $prompt): mixed
    {
        $kind = (string) ($prompt['kind'] ?? '');
        $opts = (array) ($prompt['options'] ?? []);
        if ($kind === 'confirm') {
            return $opts[0]['id'] ?? 'no';
        }
        if ($kind === 'select_faith_swap') {
            return ['from' => 'red', 'to' => 'green'];
        }
        if ($kind === 'select_own_trait_and_opponent' || $kind === 'select_hand_and_opponent') {
            return [
                'cardKey' => $opts[0]['id'] ?? '',
                'targetSeat' => $prompt['opponentSeats'][0] ?? 0,
            ];
        }
        $min = max(0, (int) ($prompt['minSelect'] ?? 1));
        if ($min === 0) {
            return [];
        }
        $picked = [];
        for ($i = 0; $i < min($min, count($opts)); $i++) {
            $picked[] = $opts[$i]['id'];
        }
        return $min === 1 ? ($picked[0] ?? '') : $picked;
    }
}
