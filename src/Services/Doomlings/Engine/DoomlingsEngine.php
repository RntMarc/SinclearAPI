<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings\Engine;

use InvalidArgumentException;

/**
 * Pure, DB-free deterministic state machine for Doomlings 1st Edition Base Game (162 cards).
 *
 * Every mutation returns the updated state array and a list of newly emitted domain events.
 * Interactive choices (selecting targets, discards, colors, Play-When reactions) pause execution
 * with a structured `pendingPrompt` so clients render one uniform prompt UI for all 162 cards.
 */
final readonly class DoomlingsEngine
{
    public const int MIN_PLAYERS = 2;
    public const int MAX_PLAYERS = 8;
    public const int MIN_GENE_POOL = 1;
    public const int MAX_GENE_POOL = 8;
    public const int STARTING_GENE_POOL = 5;
    public const int STARTING_HAND_SIZE = 5;
    public const int MAX_DOMINANTS = 2;

    public const array BASE_COLORS = ['blue', 'green', 'red', 'purple'];
    public const array ALL_COLORS = ['blue', 'green', 'red', 'purple', 'colorless'];

    public function __construct(
        private DoomlingsScoreCalculator $scorer = new DoomlingsScoreCalculator(),
    ) {}

    /**
     * Initializes a new 1st Edition Doomlings game state.
     *
     * @param list<string> $userIds Ordered player user IDs (2..8)
     * @param array<string, array<string, mixed>> $catalog Card definitions keyed by cardKey
     * @param int|null $seed Optional RNG seed for deterministic unit testing
     * @return array<string, mixed>
     */
    public function createInitialState(array $userIds, array $catalog, ?int $seed = null): array
    {
        $count = count($userIds);
        if ($count < self::MIN_PLAYERS || $count > self::MAX_PLAYERS) {
            throw new InvalidArgumentException('invalid_player_count');
        }

        $rngState = $seed ?? random_int(1, 2147483646);

        $traits = [];
        $ages = [];
        $catastrophes = [];
        $birthOfLifeKey = 'age-the-birth-of-life';

        foreach ($catalog as $key => $card) {
            $type = (string) ($card['cardType'] ?? '');
            $copies = max(1, (int) ($card['copies'] ?? 1));
            for ($i = 0; $i < $copies; $i++) {
                if ($type === 'trait') {
                    $traits[] = (string) $key;
                } elseif ($type === 'catastrophe') {
                    $catastrophes[] = (string) $key;
                } elseif ($type === 'age') {
                    if ($key !== $birthOfLifeKey) {
                        $ages[] = (string) $key;
                    }
                }
            }
        }

        if (count($traits) < $count * self::STARTING_HAND_SIZE + 5 || count($ages) < 9 || count($catastrophes) < 3) {
            throw new InvalidArgumentException('incomplete_card_pack');
        }

        $traits = $this->shuffleDeterministic($traits, $rngState);
        $ages = $this->shuffleDeterministic($ages, $rngState);
        $catastrophes = $this->shuffleDeterministic($catastrophes, $rngState);

        // Build 3 Era piles (each: 3 random Ages + 1 random Catastrophe, individually shuffled)
        $ageDeck = [];
        for ($era = 0; $era < 3; $era++) {
            $pile = [
                array_shift($ages),
                array_shift($ages),
                array_shift($ages),
                array_shift($catastrophes),
            ];
            $pile = $this->shuffleDeterministic($pile, $rngState);
            foreach ($pile as $k) {
                $ageDeck[] = $k;
            }
        }

        // Deal 5 traits to each player
        $players = [];
        foreach (array_values($userIds) as $seat => $uid) {
            $hand = [];
            for ($i = 0; $i < self::STARTING_HAND_SIZE; $i++) {
                $hand[] = array_shift($traits);
            }
            $players[$seat] = [
                'seatIndex' => $seat,
                'userId' => $uid,
                'genePool' => self::STARTING_GENE_POOL,
                'hand' => $hand,
                'traitPile' => [],
                'denialActive' => false,
                'faithColorMap' => null,
                'sentienceColor' => null,
                'viralColor' => null,
                'deusExBonus' => 0,
                'peekedAgeKey' => null,
            ];
        }

        $turnOrder = range(0, $count - 1);

        $state = [
            'version' => 1,
            'rngState' => $rngState,
            'playerCount' => $count,
            'players' => $players,
            'traitDeck' => $traits,
            'discardPile' => [],
            'ageDeck' => $ageDeck,
            'eras' => [[$birthOfLifeKey], [], []],
            'currentEra' => 1,
            'currentAgeKey' => $birthOfLifeKey,
            'catastrophesRevealed' => [],
            'effectiveFinalCatastropheKey' => null,
            'firstPlayerSeat' => 0,
            'turnOrder' => $turnOrder,
            'turnOrderPos' => 0,
            'activePlayerSeat' => 0,
            'lastTraitPlayedColor' => null,
            'deckExhausted' => false,
            'phase' => 'player_turn',
            'turnState' => $this->freshTurnState(),
            'effectQueue' => [],
            'pendingPrompt' => null,
            'playWhenWindow' => null,
            'scores' => null,
            'seq' => 0,
        ];

        $events = [];
        $this->emit($state, $events, 'match_started', null, [
            'ageKey' => $birthOfLifeKey,
            'firstPlayerSeat' => 0,
        ]);

        return ['state' => $state, 'events' => $events];
    }

    /**
     * Applies a player action to the state.
     *
     * Supported `$action['type']`:
     * - `play_trait`: `{ cardKey }`
     * - `skip_unplayable`: `{}` (when player has 0 playable cards in hand)
     * - `discard_hand_draw_3`: `{}` (when player has non-empty unplayable hand)
     * - `resolve_prompt`: `{ selection: mixed }`
     * - `play_when`: `{ cardKey, targetSeat?: int }`
     * - `pass_play_when`: `{}`
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $action
     * @param array<string, array<string, mixed>> $catalog
     * @return array{state: array<string, mixed>, events: list<array<string, mixed>>}
     */
    public function applyAction(
        array $state,
        int $actorSeat,
        array $action,
        array $catalog,
    ): array {
        if (($state['phase'] ?? '') === 'finished') {
            throw new InvalidArgumentException('match_already_finished');
        }
        if (!isset($state['players'][$actorSeat])) {
            throw new InvalidArgumentException('invalid_seat');
        }

        $type = (string) ($action['type'] ?? '');
        $events = [];

        // Out-of-turn Self-Awareness can be played at any time during an active round
        if ($type === 'play_when' && ($action['cardKey'] ?? '') === 'trait-self-awareness') {
            $this->handleSelfAwarenessPlayWhen($state, $actorSeat, $action, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        // Play-When reaction window (Chromatophores / Parasitic)
        if ($state['phase'] === 'play_when') {
            $this->handlePlayWhenResponse($state, $actorSeat, $action, $catalog, $events);
            $this->processQueue($state, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        // Interactive prompt resolution (any player who owns pendingPrompt)
        if ($state['phase'] === 'prompt') {
            if ($type !== 'resolve_prompt') {
                throw new InvalidArgumentException('prompt_resolution_required');
            }
            $prompt = $state['pendingPrompt'];
            if (!is_array($prompt) || (int) $prompt['seatIndex'] !== $actorSeat) {
                throw new InvalidArgumentException('not_your_prompt');
            }
            $this->handlePromptResolution($state, $prompt, $action['selection'] ?? null, $catalog, $events);
            $this->processQueue($state, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        // Standard player turn actions
        if ($state['phase'] !== 'player_turn') {
            throw new InvalidArgumentException('invalid_phase');
        }
        if ((int) $state['activePlayerSeat'] !== $actorSeat) {
            throw new InvalidArgumentException('not_your_turn');
        }

        $turnState = $state['turnState'];

        if ($type === 'play_trait') {
            $cardKey = (string) ($action['cardKey'] ?? '');
            $hand = $state['players'][$actorSeat]['hand'];
            if (!in_array($cardKey, $hand, true)) {
                throw new InvalidArgumentException('card_not_in_hand');
            }
            if (!$this->canPlayTrait($state, $actorSeat, $cardKey, $catalog)) {
                throw new InvalidArgumentException('card_not_playable');
            }

            // Remove card from hand
            $this->removeCardFromHand($state, $actorSeat, $cardKey);
            $state['turnState']['traitsRemaining'] = max(0, (int) $turnState['traitsRemaining'] - 1);
            $state['turnState']['playedTraitCountThisTurn'] = (int) $turnState['playedTraitCountThisTurn'] + 1;
            $state['turnState']['mustPlayColor'] = null;
            $state['turnState']['mustPlayEffectless'] = false;
            $state['turnState']['extraPlayOptional'] = false;

            $this->emit($state, $events, 'trait_played', $actorSeat, ['cardKey' => $cardKey]);

            // Handle Requirement sacrifice (Morality / Retractable Claws) before entering pile
            if ($cardKey === 'trait-retractable-claws') {
                $this->unshiftEffect($state, [
                    'op' => 'enter_trait_after_requirement',
                    'seat' => $actorSeat,
                    'cardKey' => $cardKey,
                    'ignoreAction' => false,
                ]);
                $this->unshiftEffect($state, [
                    'op' => 'discard_own_trait',
                    'seat' => $actorSeat,
                    'colorFilter' => 'red',
                    'sourceCardKey' => $cardKey,
                ]);
                $this->processQueue($state, $catalog, $events);
                return ['state' => $state, 'events' => $events];
            }

            if ($cardKey === 'trait-morality') {
                $this->unshiftEffect($state, [
                    'op' => 'enter_trait_after_requirement',
                    'seat' => $actorSeat,
                    'cardKey' => $cardKey,
                    'ignoreAction' => false,
                ]);
                $this->unshiftEffect($state, [
                    'op' => 'give_own_trait',
                    'seat' => $actorSeat,
                    'positiveOnly' => true,
                    'sourceCardKey' => $cardKey,
                ]);
                $this->processQueue($state, $catalog, $events);
                return ['state' => $state, 'events' => $events];
            }

            // Check Play-When window (Parasitic / Chromatophores)
            $this->enterTraitWithPlayWhenCheck($state, $actorSeat, $cardKey, false, $catalog, $events);
            $this->processQueue($state, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        if ($type === 'skip_optional_play') {
            if (empty($turnState['extraPlayOptional'])) {
                throw new InvalidArgumentException('play_not_optional');
            }
            $state['turnState']['traitsRemaining'] = 0;
            $state['turnState']['extraPlayOptional'] = false;
            $state['turnState']['mustPlayColor'] = null;
            $state['turnState']['mustPlayEffectless'] = false;
            $this->processQueue($state, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        if ($type === 'skip_unplayable' || $type === 'discard_hand_draw_3') {
            $playable = $this->getPlayableCardKeys($state, $actorSeat, $catalog);
            if ($playable !== []) {
                throw new InvalidArgumentException('must_play_trait_when_able');
            }
            $handCount = count($state['players'][$actorSeat]['hand']);
            if ($handCount === 0) {
                // FAQ rule: if hand is empty, draw 5 and skip turn without stabilizing
                $this->drawCards($state, $actorSeat, 5, $events);
                $state['turnState']['skipStabilize'] = true;
                $state['turnState']['traitsRemaining'] = 0;
                $this->emit($state, $events, 'empty_hand_draw_5', $actorSeat, []);
            } elseif ($type === 'discard_hand_draw_3') {
                $this->discardEntireHand($state, $actorSeat, $events);
                $this->drawCards($state, $actorSeat, 3, $events);
                $state['turnState']['skipStabilize'] = true;
                $state['turnState']['traitsRemaining'] = 0;
                $this->emit($state, $events, 'unplayable_discard_draw_3', $actorSeat, []);
            } else {
                $state['turnState']['skipStabilize'] = true;
                $state['turnState']['traitsRemaining'] = 0;
                $this->emit($state, $events, 'turn_skipped_unplayable', $actorSeat, []);
            }
            $this->processQueue($state, $catalog, $events);
            return ['state' => $state, 'events' => $events];
        }

        throw new InvalidArgumentException('unknown_action_type');
    }

    /**
     * Returns all card keys currently legal to play from `$seat`'s hand.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @return list<string>
     */
    public function getPlayableCardKeys(array $state, int $seat, array $catalog): array
    {
        if (!isset($state['players'][$seat])) {
            return [];
        }
        $out = [];
        foreach ($state['players'][$seat]['hand'] as $cardKey) {
            if ($this->canPlayTrait($state, $seat, (string) $cardKey, $catalog)) {
                $out[] = (string) $cardKey;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Checks whether `$seat` may legally play `$cardKey` right now under 1st Edition rules.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     */
    public function canPlayTrait(
        array $state,
        int $seat,
        string $cardKey,
        array $catalog,
        bool $bypassRestrictions = false,
    ): bool {
        $def = $catalog[$cardKey] ?? null;
        if ($def === null || ($def['cardType'] ?? '') !== 'trait') {
            return false;
        }

        $player = $state['players'][$seat];
        $subtypes = (array) ($def['subtypes'] ?? []);
        $colors = (array) ($def['colors'] ?? ['colorless']);
        $isDominant = in_array('dominant', $subtypes, true);

        // Dominant limit: max 2 per player (unless Birth of a Hero bypasses for Heroic)
        if ($isDominant && !$bypassRestrictions) {
            if ($this->countDominants($player['traitPile'], $catalog) >= self::MAX_DOMINANTS) {
                return false;
            }
        }

        if ($bypassRestrictions) {
            return true;
        }

        // Turn-level bonus restrictions (Galactic Drift / High Tides)
        $turnState = $state['turnState'] ?? [];
        if (is_string($turnState['mustPlayColor'] ?? null) && !in_array($turnState['mustPlayColor'], $colors, true)) {
            return false;
        }
        if (!empty($turnState['mustPlayEffectless']) && !in_array('effectless', $subtypes, true)) {
            return false;
        }

        // Active Age restrictions
        $ageKey = (string) ($state['currentAgeKey'] ?? '');
        if ($ageKey === 'age-arid-lands' && in_array('blue', $colors, true)) {
            return false;
        }
        if ($ageKey === 'age-eclipse' && in_array('red', $colors, true)) {
            return false;
        }
        if ($ageKey === 'age-lunar-retreat' && in_array('purple', $colors, true)) {
            return false;
        }
        if ($ageKey === 'age-tectonic-shift' && in_array('green', $colors, true)) {
            return false;
        }
        if ($ageKey === 'age-tropical-lands' && in_array('colorless', $colors, true)) {
            return false;
        }
        if ($ageKey === 'age-glacial-drift') {
            $pts = $def['points'] ?? 0;
            if (is_int($pts) && $pts > 3) {
                return false;
            }
        }
        if ($ageKey === 'age-natural-harmony') {
            $lastColors = is_array($state['lastTraitPlayedColors'] ?? null)
                ? array_values(array_intersect($state['lastTraitPlayedColors'], self::BASE_COLORS))
                : (is_string($state['lastTraitPlayedColor'] ?? null) && in_array($state['lastTraitPlayedColor'], self::BASE_COLORS, true)
                    ? [$state['lastTraitPlayedColor']]
                    : []);
            $traitBaseColors = array_values(array_intersect($colors, self::BASE_COLORS));
            if ($lastColors !== [] && array_intersect($lastColors, $traitBaseColors) !== []) {
                return false;
            }
        }

        // Card-specific Requirements
        $pileProtected = $ageKey === 'age-reforestation';
        if ($cardKey === 'trait-delicious') {
            return $this->countColorInPile($player['traitPile'], 'colorless', $catalog) >= 1;
        }
        if ($cardKey === 'trait-heroic') {
            return $this->countColorInPile($player['traitPile'], 'green', $catalog) >= 3;
        }
        if ($cardKey === 'trait-retractable-claws') {
            if ($pileProtected) {
                return false;
            }
            return $this->findRemovableTraits($player['traitPile'], $catalog, colorFilter: 'red') !== [];
        }
        if ($cardKey === 'trait-morality') {
            if ($pileProtected) {
                return false;
            }
            return $this->findRemovableTraits($player['traitPile'], $catalog, positiveOnly: true) !== [];
        }

        return true;
    }

    // -------------------------------------------------------------------------
    // Play-When Window & Trait Entry
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function enterTraitWithPlayWhenCheck(
        array &$state,
        int $seat,
        string $cardKey,
        bool $ignoreAction,
        array $catalog,
        array &$events,
    ): void {
        $def = $catalog[$cardKey] ?? [];
        $subtypes = (array) ($def['subtypes'] ?? []);
        $isDominant = in_array('dominant', $subtypes, true);
        $hasAction = in_array('action', $subtypes, true)
            && !$ignoreAction
            && ($state['currentAgeKey'] ?? '') !== 'age-age-of-peace';

        // Find opponents who hold Parasitic (any non-dominant trait) or Chromatophores (any action)
        $eligible = [];
        $count = (int) $state['playerCount'];
        for ($offset = 1; $offset < $count; $offset++) {
            $opp = ($seat + $offset) % $count;
            $oppHand = $state['players'][$opp]['hand'];
            $options = [];
            if (!$isDominant && in_array('trait-parasitic', $oppHand, true)) {
                $options[] = 'trait-parasitic';
            }
            if ($hasAction && in_array('trait-chromatophores', $oppHand, true)) {
                $options[] = 'trait-chromatophores';
            }
            if ($options !== []) {
                $eligible[] = ['seat' => $opp, 'options' => $options];
            }
        }

        if ($eligible !== []) {
            $state['phase'] = 'play_when';
            $state['playWhenWindow'] = [
                'sourceSeat' => $seat,
                'cardKey' => $cardKey,
                'ignoreAction' => $ignoreAction,
                'queue' => $eligible,
                'currentIdx' => 0,
            ];
            return;
        }

        $this->commitTraitToPile($state, $seat, $cardKey, $ignoreAction, $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $action
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function handlePlayWhenResponse(
        array &$state,
        int $actorSeat,
        array $action,
        array $catalog,
        array &$events,
    ): void {
        $win = $state['playWhenWindow'];
        if (!is_array($win)) {
            throw new InvalidArgumentException('no_play_when_window');
        }
        $idx = (int) $win['currentIdx'];
        $entry = $win['queue'][$idx] ?? null;
        if (!is_array($entry) || (int) $entry['seat'] !== $actorSeat) {
            throw new InvalidArgumentException('not_your_play_when');
        }

        $type = (string) ($action['type'] ?? '');
        if ($type === 'pass_play_when') {
            $idx++;
            if ($idx < count($win['queue'])) {
                $state['playWhenWindow']['currentIdx'] = $idx;
                return;
            }
            // All passed -> commit original trait normally
            $state['playWhenWindow'] = null;
            $state['phase'] = 'player_turn';
            $this->commitTraitToPile(
                $state,
                (int) $win['sourceSeat'],
                (string) $win['cardKey'],
                (bool) $win['ignoreAction'],
                $catalog,
                $events,
            );
            return;
        }

        if ($type === 'play_when') {
            $pwKey = (string) ($action['cardKey'] ?? '');
            if (!in_array($pwKey, $entry['options'], true) || !in_array($pwKey, $state['players'][$actorSeat]['hand'], true)) {
                throw new InvalidArgumentException('invalid_play_when_card');
            }
            $this->removeCardFromHand($state, $actorSeat, $pwKey);
            $state['playWhenWindow'] = null;
            $state['phase'] = 'player_turn';

            if ($pwKey === 'trait-chromatophores') {
                // Chromatophores enters reactor's pile; original trait enters source's pile with action cancelled
                $this->addTraitToPile($state, $actorSeat, $pwKey, $catalog, $events);
                $this->emit($state, $events, 'play_when_chromatophores', $actorSeat, [
                    'cancelledCardKey' => $win['cardKey'],
                    'targetSeat' => $win['sourceSeat'],
                ]);
                $this->commitTraitToPile(
                    $state,
                    (int) $win['sourceSeat'],
                    (string) $win['cardKey'],
                    true,
                    $catalog,
                    $events,
                );
                return;
            }

            if ($pwKey === 'trait-parasitic') {
                // Parasitic enters reactor's pile AND steals the played trait (stopping its action)
                $this->addTraitToPile($state, $actorSeat, $pwKey, $catalog, $events);
                $this->addTraitToPile($state, $actorSeat, (string) $win['cardKey'], $catalog, $events);
                $this->emit($state, $events, 'play_when_parasitic', $actorSeat, [
                    'stolenCardKey' => $win['cardKey'],
                    'fromSeat' => $win['sourceSeat'],
                ]);
                return;
            }
        }

        throw new InvalidArgumentException('invalid_play_when_action');
    }

    /**
     * Self-Awareness can be played into an opponent's trait pile at any time.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $action
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function handleSelfAwarenessPlayWhen(
        array &$state,
        int $actorSeat,
        array $action,
        array $catalog,
        array &$events,
    ): void {
        if (!in_array('trait-self-awareness', $state['players'][$actorSeat]['hand'], true)) {
            throw new InvalidArgumentException('card_not_in_hand');
        }
        $targetSeat = isset($action['targetSeat']) ? (int) $action['targetSeat'] : -1;
        if ($targetSeat === $actorSeat || !isset($state['players'][$targetSeat])) {
            throw new InvalidArgumentException('invalid_target_seat');
        }
        $this->removeCardFromHand($state, $actorSeat, 'trait-self-awareness');
        $this->addTraitToPile($state, $targetSeat, 'trait-self-awareness', $catalog, $events);
        $this->emit($state, $events, 'play_when_self_awareness', $actorSeat, ['targetSeat' => $targetSeat]);
    }

    /**
     * Places a trait into `$seat`'s pile, updates last color & Gene Pool, triggers Age/Persistent
     * hooks, and enqueues its Action effect (if any).
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function commitTraitToPile(
        array &$state,
        int $seat,
        string $cardKey,
        bool $ignoreAction,
        array $catalog,
        array &$events,
    ): void {
        $def = $catalog[$cardKey] ?? [];
        $colors = (array) ($def['colors'] ?? ['colorless']);
        $subtypes = (array) ($def['subtypes'] ?? []);

        $this->addTraitToPile($state, $seat, $cardKey, $catalog, $events);
        $baseColors = array_values(array_intersect($colors, self::BASE_COLORS));
        $state['lastTraitPlayedColors'] = $baseColors;
        $state['lastTraitPlayedColor'] = $baseColors[0] ?? null;

        // Self-Replicating persistent trigger: when playing another green trait
        if (
            in_array('green', $colors, true)
            && $cardKey !== 'trait-self-replicating'
            && in_array('trait-self-replicating', $state['players'][$seat]['traitPile'], true)
        ) {
            $this->pushEffect($state, [
                'op' => 'confirm_return_self_replicating',
                'seat' => $seat,
                'sourceCardKey' => 'trait-self-replicating',
            ]);
        }

        // Age bonus-play triggers (once per turn on first trait)
        if ((int) ($state['turnState']['playedTraitCountThisTurn'] ?? 0) === 1) {
            $ageKey = (string) ($state['currentAgeKey'] ?? '');
            if ($ageKey === 'age-galactic-drift' && in_array('colorless', $colors, true)) {
                $state['turnState']['traitsRemaining'] = (int) $state['turnState']['traitsRemaining'] + 1;
                $state['turnState']['mustPlayColor'] = 'colorless';
                $state['turnState']['extraPlayOptional'] = true;
            } elseif ($ageKey === 'age-high-tides' && in_array('effectless', $subtypes, true)) {
                $state['turnState']['traitsRemaining'] = (int) $state['turnState']['traitsRemaining'] + 1;
                $state['turnState']['mustPlayEffectless'] = true;
                $state['turnState']['extraPlayOptional'] = true;
            }
        }

        // Enqueue card Action / Dominant immediate effect
        $ageBlocksActions = ($state['currentAgeKey'] ?? '') === 'age-age-of-peace';
        $isDominantImmediate = in_array($cardKey, ['trait-optimistic-nihilism', 'trait-vampirism'], true);
        if (!$ignoreAction && ((!$ageBlocksActions && in_array('action', $subtypes, true)) || $isDominantImmediate)) {
            $this->enqueueTraitAction($state, $seat, $cardKey);
        }
    }

    // -------------------------------------------------------------------------
    // Complete 1st Edition Trait Action Dispatcher
    // -------------------------------------------------------------------------

    /** @param array<string, mixed> $state */
    private function enqueueTraitAction(array &$state, int $seat, string $cardKey): void
    {
        switch ($cardKey) {
            // Simple draws
            case 'trait-introspective':
                $this->pushEffect($state, ['op' => 'draw', 'seat' => $seat, 'count' => 4, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-iridescent-scales':
                $this->pushEffect($state, ['op' => 'draw', 'seat' => $seat, 'count' => 3, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-cold-blood':
                $this->pushEffect($state, ['op' => 'cold_blood', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-photosynthesis':
                $this->pushEffect($state, ['op' => 'photosynthesis', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;

            // Hand discards / replacements
            case 'trait-sweat':
                $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $seat, 'count' => 1, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-hot-temper':
                $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $seat, 'count' => 2, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-bad':
                $this->pushEffect($state, ['op' => 'opponents_discard_random_hand', 'seat' => $seat, 'count' => 2, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-memory':
                $this->pushEffect($state, ['op' => 'confirm_discard_hand_stabilize', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-pride':
                $this->pushEffect($state, ['op' => 'pride', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-persuasive':
                $this->pushEffect($state, ['op' => 'persuasive', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;

            // Extra plays
            case 'trait-propagation':
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-the-third-eye':
                $this->pushEffect($state, ['op' => 'peek_next_age', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-voracious':
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'discard_own_trait', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-venomous':
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'move_specific_trait_to_opponent', 'seat' => $seat, 'cardKey' => 'trait-venomous', 'sourceCardKey' => $cardKey]);
                break;

            // Discard pile interactions
            case 'trait-bones':
                $this->pushEffect($state, ['op' => 'take_from_discard', 'seat' => $seat, 'count' => 2, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-trunk':
                $this->pushEffect($state, ['op' => 'play_top_discard', 'seat' => $seat, 'ignoreAction' => true, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-selective-memory':
                $this->pushEffect($state, ['op' => 'play_from_discard', 'seat' => $seat, 'ignoreAction' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-automimicry':
                $this->pushEffect($state, ['op' => 'play_from_discard', 'seat' => $seat, 'ignoreAction' => true, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $seat, 'count' => 2, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-tube-feet':
                $this->pushEffect($state, ['op' => 'play_from_discard', 'seat' => $seat, 'ignoreAction' => true, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'discard_own_trait', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-self-replicating':
                $this->pushEffect($state, ['op' => 'play_from_discard', 'seat' => $seat, 'ignoreAction' => true, 'sourceCardKey' => $cardKey]);
                break;

            // Hand steals / swaps / gives
            case 'trait-doting':
                $this->pushEffect($state, ['op' => 'give_hand_card', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-flight':
                $this->pushEffect($state, ['op' => 'swap_hands', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-impatience':
                $this->pushEffect($state, ['op' => 'steal_random_hand', 'seat' => $seat, 'count' => 2, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-boredom':
                $this->pushEffect($state, ['op' => 'boredom', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-brave':
                $this->pushEffect($state, ['op' => 'brave', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-nosy':
                $this->pushEffect($state, ['op' => 'nosy', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-clever':
                $this->pushEffect($state, ['op' => 'clever', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;

            // Trait pile steals / swaps / returns / gives / discards
            case 'trait-tiny-little-melons':
                $this->pushEffect($state, ['op' => 'steal_opponent_trait', 'seat' => $seat, 'colorFilter' => 'green', 'playAction' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-selfish':
                $this->pushEffect($state, ['op' => 'steal_opponent_trait', 'seat' => $seat, 'colorFilter' => 'red', 'playAction' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-directly-register':
                $this->pushEffect($state, ['op' => 'steal_opponent_trait', 'seat' => $seat, 'faceValueFilter' => 1, 'playAction' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-vampirism':
                $this->pushEffect($state, ['op' => 'steal_opponent_trait', 'seat' => $seat, 'playAction' => true, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-scutes':
                $this->pushEffect($state, ['op' => 'give_own_trait', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-poisonous':
                $this->pushEffect($state, ['op' => 'swap_specific_with_opponent_trait', 'seat' => $seat, 'cardKey' => 'trait-poisonous', 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-costly-signaling':
                $this->pushEffect($state, ['op' => 'return_opponent_trait_to_hand', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-beauty':
                $this->pushEffect($state, ['op' => 'return_own_trait_to_hand', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                $this->pushEffect($state, ['op' => 'grant_extra_play', 'seat' => $seat, 'optional' => false, 'ignoreAction' => true, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-juicy':
                $this->pushEffect($state, ['op' => 'swap_any_two_traits', 'seat' => $seat, 'colorRule' => 'any', 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-telekinetic':
                $this->pushEffect($state, ['op' => 'swap_any_two_traits', 'seat' => $seat, 'colorRule' => 'same', 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-tentacles':
                $this->pushEffect($state, ['op' => 'swap_any_two_traits', 'seat' => $seat, 'colorRule' => 'different', 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-territorial':
                $this->pushEffect($state, ['op' => 'opponents_discard_trait', 'seat' => $seat, 'colorFilter' => 'red', 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-reckless':
                $this->pushEffect($state, ['op' => 'reckless', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;

            // Replay actions
            case 'trait-painted-shell':
                $this->pushEffect($state, ['op' => 'replay_action_from_pile', 'seat' => $seat, 'ownPile' => true, 'sourceCardKey' => $cardKey]);
                break;
            case 'trait-inventive':
                $this->pushEffect($state, ['op' => 'replay_action_from_pile', 'seat' => $seat, 'ownPile' => false, 'sourceCardKey' => $cardKey]);
                break;

            // Catastrophe jump (Dominant)
            case 'trait-optimistic-nihilism':
                $this->pushEffect($state, ['op' => 'optimistic_nihilism', 'seat' => $seat, 'sourceCardKey' => $cardKey]);
                break;
        }
    }

    // -------------------------------------------------------------------------
    // Effect Queue Processor
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function processQueue(array &$state, array $catalog, array &$events): void
    {
        $guard = 0;
        while ($guard++ < 120) {
            if ($state['phase'] === 'finished' || $state['phase'] === 'prompt' || $state['phase'] === 'play_when') {
                return;
            }

            if ($state['effectQueue'] !== []) {
                $step = array_shift($state['effectQueue']);
                $this->executeEffectStep($state, $step, $catalog, $events);
                if ($state['phase'] === 'prompt' || $state['phase'] === 'play_when' || $state['phase'] === 'finished') {
                    return;
                }
                continue;
            }

            // No pending effects: check if current player still has traits to play
            if ((int) ($state['turnState']['traitsRemaining'] ?? 0) > 0) {
                $state['phase'] = 'player_turn';
                // Auto-clear optional extra play if player has 0 matching playable cards
                if (!empty($state['turnState']['extraPlayOptional'])) {
                    $playable = $this->getPlayableCardKeys($state, (int) $state['activePlayerSeat'], $catalog);
                    if ($playable === []) {
                        $state['turnState']['traitsRemaining'] = 0;
                        $state['turnState']['extraPlayOptional'] = false;
                        $state['turnState']['mustPlayColor'] = null;
                        $state['turnState']['mustPlayEffectless'] = false;
                        continue;
                    }
                }
                return;
            }

            // Turn traits done -> run end-of-turn stabilization & advance turn
            $this->beginEndOfTurn($state, $catalog, $events);
            if ($state['phase'] === 'prompt' || $state['phase'] === 'play_when' || $state['phase'] === 'finished' || $state['phase'] === 'player_turn') {
                return;
            }
        }
    }

    /**
     * Executes a single queued effect step (either auto-resolving or setting `pendingPrompt`).
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $step
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function executeEffectStep(array &$state, array $step, array $catalog, array &$events): void
    {
        $op = (string) ($step['op'] ?? '');
        $seat = (int) ($step['seat'] ?? $state['activePlayerSeat']);
        $src = (string) ($step['sourceCardKey'] ?? '');
        $pileProtected = ($state['currentAgeKey'] ?? '') === 'age-reforestation';

        switch ($op) {
            case 'enter_trait_after_requirement':
                $this->enterTraitWithPlayWhenCheck(
                    $state,
                    $seat,
                    (string) $step['cardKey'],
                    (bool) ($step['ignoreAction'] ?? false),
                    $catalog,
                    $events,
                );
                return;

            case 'draw':
                $this->drawCards($state, $seat, (int) ($step['count'] ?? 1), $events);
                return;

            case 'grant_extra_play':
                $state['turnState']['traitsRemaining'] = (int) $state['turnState']['traitsRemaining'] + 1;
                $state['turnState']['extraPlayOptional'] = (bool) ($step['optional'] ?? false);
                return;

            case 'peek_next_age':
                $nextAge = $state['ageDeck'][0] ?? null;
                $state['players'][$seat]['peekedAgeKey'] = is_string($nextAge) ? $nextAge : null;
                $this->emit($state, $events, 'age_peeked', $seat, ['hasNext' => $nextAge !== null]);
                return;

            case 'discard_hand':
                $count = min((int) ($step['count'] ?? 1), count($state['players'][$seat]['hand']));
                if ($count <= 0) {
                    return;
                }
                if ($count >= count($state['players'][$seat]['hand'])) {
                    $this->discardEntireHand($state, $seat, $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_hand_cards',
                    'op' => 'discard_hand',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => sprintf('Wähle %d Handkarte(n) zum Abwerfen', $count),
                    'titleEn' => sprintf('Choose %d card(s) from your hand to discard', $count),
                    'minSelect' => $count,
                    'maxSelect' => $count,
                    'options' => $this->handCardOptions($state['players'][$seat]['hand']),
                ]);
                return;

            case 'discard_random_hand':
                $this->discardRandomFromHand($state, $seat, (int) ($step['count'] ?? 1), $events);
                return;

            case 'opponents_discard_random_hand':
                $count = (int) ($step['count'] ?? 1);
                for ($s = 0; $s < $state['playerCount']; $s++) {
                    if ($s !== $seat) {
                        $this->discardRandomFromHand($state, $s, $count, $events);
                    }
                }
                return;

            case 'pride':
                $this->discardEntireHand($state, $seat, $events);
                $this->drawCards($state, $seat, 4, $events);
                $state['turnState']['skipStabilize'] = true;
                return;

            case 'cold_blood':
                $drawn = $this->drawCards($state, $seat, 3, $events);
                $playable = array_values(array_filter(
                    $drawn,
                    fn(string $k): bool => $this->canPlayTrait($state, $seat, $k, $catalog)
                ));
                if ($playable === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_optional_card',
                    'op' => 'play_hand_card_now',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Kaltblütig: Optional 1 gezogene Karte sofort spielen',
                    'titleEn' => 'Cold Blood: Optionally play 1 drawn card now',
                    'minSelect' => 0,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($playable),
                ]);
                return;

            case 'photosynthesis':
                $drawn = $this->drawCards($state, $seat, 2, $events);
                $greenPlayable = [];
                foreach ($drawn as $k) {
                    $cols = (array) ($catalog[$k]['colors'] ?? []);
                    if (in_array('green', $cols, true) && $this->canPlayTrait($state, $seat, $k, $catalog)) {
                        $greenPlayable[] = $k;
                    }
                }
                if ($greenPlayable === []) {
                    return;
                }
                if (count($greenPlayable) === 1) {
                    $k = $greenPlayable[0];
                    $this->removeCardFromHand($state, $seat, $k);
                    $this->enterTraitWithPlayWhenCheck($state, $seat, $k, false, $catalog, $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_card',
                    'op' => 'play_hand_card_now',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Photosynthese: Wähle 1 grüne Karte zum Ausspielen',
                    'titleEn' => 'Photosynthesis: Choose 1 green trait to play now',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($greenPlayable),
                ]);
                return;

            case 'confirm_discard_hand_stabilize':
                $this->openPrompt($state, [
                    'kind' => 'confirm',
                    'op' => 'confirm_discard_hand_stabilize',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Hand komplett abwerfen und sofort stabilisieren?',
                    'titleEn' => 'Discard your hand and stabilize immediately?',
                    'options' => [
                        ['id' => 'yes', 'labelDe' => 'Ja, Hand abwerfen & stabilisieren', 'labelEn' => 'Yes, discard & stabilize'],
                        ['id' => 'no', 'labelDe' => 'Nein, Hand behalten', 'labelEn' => 'No, keep hand'],
                    ],
                ]);
                return;

            case 'confirm_return_self_replicating':
                if (!in_array('trait-self-replicating', $state['players'][$seat]['traitPile'], true)) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'confirm',
                    'op' => 'confirm_return_self_replicating',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Selbstreplizierend auf die Hand zurücknehmen?',
                    'titleEn' => 'Return Self-Replicating to your hand?',
                    'options' => [
                        ['id' => 'yes', 'labelDe' => 'Ja, auf Hand nehmen', 'labelEn' => 'Yes, return to hand'],
                        ['id' => 'no', 'labelDe' => 'Nein, im Trait Pile lassen', 'labelEn' => 'No, keep in pile'],
                    ],
                ]);
                return;

            case 'persuasive':
                $this->openPrompt($state, [
                    'kind' => 'select_color',
                    'op' => 'persuasive',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Überzeugend: Wähle eine Farbe (alle werfen diese Farbe ab)',
                    'titleEn' => 'Persuasive: Choose a color for all players to discard',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->colorOptions(self::BASE_COLORS),
                ]);
                return;

            case 'take_from_discard':
                $avail = $state['discardPile'];
                if ($avail === []) {
                    return;
                }
                $count = min((int) ($step['count'] ?? 2), count($avail));
                $this->openPrompt($state, [
                    'kind' => 'select_discard_cards',
                    'op' => 'take_from_discard',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => sprintf('Wähle %d Karte(n) aus dem Ablagestapel', $count),
                    'titleEn' => sprintf('Choose %d card(s) from the discard pile', $count),
                    'minSelect' => $count,
                    'maxSelect' => $count,
                    'options' => $this->indexedCardOptions($avail),
                ]);
                return;

            case 'play_top_discard':
                if ($state['discardPile'] === []) {
                    return;
                }
                $top = array_pop($state['discardPile']);
                if (is_string($top) && $this->canPlayTrait($state, $seat, $top, $catalog)) {
                    $this->enterTraitWithPlayWhenCheck($state, $seat, $top, (bool) ($step['ignoreAction'] ?? true), $catalog, $events);
                } elseif (is_string($top)) {
                    $state['discardPile'][] = $top;
                }
                return;

            case 'play_from_discard':
                $playable = [];
                foreach ($state['discardPile'] as $i => $k) {
                    if ($this->canPlayTrait($state, $seat, (string) $k, $catalog)) {
                        $playable[] = ['id' => (string) $i, 'cardKey' => (string) $k];
                    }
                }
                if ($playable === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_discard_card',
                    'op' => 'play_from_discard',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'ignoreAction' => (bool) ($step['ignoreAction'] ?? true),
                    'titleDe' => 'Wähle 1 Eigenschaft aus dem Ablagestapel zum Ausspielen',
                    'titleEn' => 'Choose 1 trait from the discard pile to play',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $playable,
                ]);
                return;

            case 'discard_own_trait':
                if ($pileProtected) {
                    return;
                }
                $colorFilter = isset($step['colorFilter']) ? (string) $step['colorFilter'] : null;
                $minFace = isset($step['minFaceValue']) ? (int) $step['minFaceValue'] : null;
                $removable = $this->findRemovableTraits($state['players'][$seat]['traitPile'], $catalog, $colorFilter, false, $minFace);
                if ($removable === []) {
                    return;
                }
                if (count($removable) === 1) {
                    $this->discardTraitFromPile($state, $seat, $removable[0], $catalog, $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_own_trait',
                    'op' => 'discard_own_trait',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 Eigenschaft aus deinem Trait Pile zum Abwerfen',
                    'titleEn' => 'Choose 1 trait from your trait pile to discard',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($removable),
                ]);
                return;

            case 'opponents_discard_trait':
                if ($pileProtected) {
                    return;
                }
                $colorFilter = isset($step['colorFilter']) ? (string) $step['colorFilter'] : null;
                for ($offset = 1; $offset < $state['playerCount']; $offset++) {
                    $opp = ($seat + $offset) % $state['playerCount'];
                    $this->pushEffect($state, [
                        'op' => 'discard_own_trait',
                        'seat' => $opp,
                        'colorFilter' => $colorFilter,
                        'sourceCardKey' => $src,
                    ]);
                }
                return;

            case 'give_own_trait':
                if ($pileProtected) {
                    return;
                }
                $positiveOnly = !empty($step['positiveOnly']);
                $removable = $this->findRemovableTraits($state['players'][$seat]['traitPile'], $catalog, null, $positiveOnly);
                if ($removable === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_own_trait_and_opponent',
                    'op' => 'give_own_trait',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 eigene Eigenschaft und einen Gegner als Empfänger',
                    'titleEn' => 'Choose 1 of your traits and an opponent to give it to',
                    'options' => $this->handCardOptions($removable),
                    'opponentSeats' => $this->opponentSeats($state, $seat),
                ]);
                return;

            case 'move_specific_trait_to_opponent':
                $targetKey = (string) ($step['cardKey'] ?? '');
                if ($pileProtected || !in_array($targetKey, $state['players'][$seat]['traitPile'], true)) {
                    return;
                }
                $opps = $this->opponentSeats($state, $seat);
                if (count($opps) === 1) {
                    $this->moveTraitBetweenPiles($state, $seat, $opps[0], $targetKey, $catalog, $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent',
                    'op' => 'move_specific_trait_to_opponent',
                    'seatIndex' => $seat,
                    'cardKey' => $targetKey,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle einen Gegner für diese Eigenschaft',
                    'titleEn' => 'Choose an opponent to receive this trait',
                    'options' => $this->seatOptions($state, $opps),
                ]);
                return;

            case 'steal_opponent_trait':
                if ($pileProtected) {
                    return;
                }
                $targets = $this->collectOpponentTraitTargets(
                    $state,
                    $seat,
                    $catalog,
                    isset($step['colorFilter']) ? (string) $step['colorFilter'] : null,
                    isset($step['faceValueFilter']) ? (int) $step['faceValueFilter'] : null,
                );
                if ($targets === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent_trait',
                    'op' => 'steal_opponent_trait',
                    'seatIndex' => $seat,
                    'playAction' => !empty($step['playAction']),
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 gegnerische Eigenschaft zum Stehlen',
                    'titleEn' => 'Choose an opponent trait to steal',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $targets,
                ]);
                return;

            case 'return_opponent_trait_to_hand':
                if ($pileProtected) {
                    return;
                }
                $targets = $this->collectOpponentTraitTargets($state, $seat, $catalog);
                if ($targets === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent_trait',
                    'op' => 'return_opponent_trait_to_hand',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 gegnerische Eigenschaft für die Hand-Rückgabe',
                    'titleEn' => "Choose an opponent's trait to return to their hand",
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $targets,
                ]);
                return;

            case 'return_own_trait_to_hand':
                if ($pileProtected) {
                    return;
                }
                $removable = $this->findRemovableTraits($state['players'][$seat]['traitPile'], $catalog);
                if ($removable === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_own_trait',
                    'op' => 'return_own_trait_to_hand',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 eigene Eigenschaft, um sie auf deine Hand zurückzunehmen',
                    'titleEn' => 'Choose 1 of your traits to return to your hand',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($removable),
                ]);
                return;

            case 'swap_specific_with_opponent_trait':
                $ownKey = (string) ($step['cardKey'] ?? '');
                if ($pileProtected || !in_array($ownKey, $state['players'][$seat]['traitPile'], true)) {
                    return;
                }
                $targets = $this->collectOpponentTraitTargets($state, $seat, $catalog);
                if ($targets === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent_trait',
                    'op' => 'swap_specific_with_opponent_trait',
                    'seatIndex' => $seat,
                    'ownCardKey' => $ownKey,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle eine gegnerische Eigenschaft zum Tauschen',
                    'titleEn' => 'Choose an opponent trait to swap with',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $targets,
                ]);
                return;

            case 'swap_any_two_traits':
                if ($pileProtected) {
                    return;
                }
                $colorRule = (string) ($step['colorRule'] ?? 'any');
                $allTargets = $this->collectAllRemovableTraitTargets($state, $catalog);
                if ($colorRule === 'same' || $colorRule === 'different') {
                    // Colorless is not a color: only colored traits can participate.
                    $allTargets = array_values(array_filter(
                        $allTargets,
                        fn(array $t): bool => $this->traitBaseColors((string) $t['cardKey'], $catalog) !== []
                    ));
                }
                if (!$this->hasValidSwapPair($allTargets, $colorRule, $catalog)) {
                    return;
                }
                $titleDe = match ($colorRule) {
                    'same' => 'Wähle 2 Eigenschaften derselben Farbe aus 2 Trait Piles zum Tauschen',
                    'different' => 'Wähle 2 Eigenschaften verschiedener Farben aus 2 Trait Piles zum Tauschen',
                    default => 'Wähle 2 Eigenschaften aus 2 Trait Piles zum Tauschen',
                };
                $titleEn = match ($colorRule) {
                    'same' => 'Choose 2 traits of the same color from 2 trait piles to swap',
                    'different' => 'Choose 2 traits of different colors from 2 trait piles to swap',
                    default => 'Choose 2 traits from 2 trait piles to swap',
                };
                $this->openPrompt($state, [
                    'kind' => 'select_two_traits_swap',
                    'op' => 'swap_any_two_traits',
                    'seatIndex' => $seat,
                    'colorRule' => $colorRule,
                    'sourceCardKey' => $src,
                    'titleDe' => $titleDe,
                    'titleEn' => $titleEn,
                    'minSelect' => 2,
                    'maxSelect' => 2,
                    'options' => $allTargets,
                ]);
                return;

            case 'reckless':
                if ($pileProtected) {
                    return;
                }
                $targets = $this->collectOpponentTraitTargets($state, $seat, $catalog);
                if ($targets === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent_trait',
                    'op' => 'reckless_step1',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Rücksichtslos: Wähle 1 gegnerische Eigenschaft zum Abwerfen',
                    'titleEn' => 'Reckless: Choose 1 opponent trait to discard',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $targets,
                ]);
                return;

            case 'give_hand_card':
                if ($state['players'][$seat]['hand'] === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_hand_and_opponent',
                    'op' => 'give_hand_card',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 Handkarte und einen Gegner',
                    'titleEn' => 'Choose 1 card from your hand and an opponent',
                    'options' => $this->handCardOptions($state['players'][$seat]['hand']),
                    'opponentSeats' => $this->opponentSeats($state, $seat),
                ]);
                return;

            case 'swap_hands':
                $opps = $this->opponentSeats($state, $seat);
                if (count($opps) === 1) {
                    $this->swapHands($state, $seat, $opps[0], $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent',
                    'op' => 'swap_hands',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle einen Gegner für den Handtausch',
                    'titleEn' => 'Choose an opponent to swap hands with',
                    'options' => $this->seatOptions($state, $opps),
                ]);
                return;

            case 'steal_random_hand':
                $opps = array_values(array_filter(
                    $this->opponentSeats($state, $seat),
                    static fn(int $s): bool => $state['players'][$s]['hand'] !== []
                ));
                if ($opps === []) {
                    return;
                }
                if (count($opps) === 1) {
                    $this->stealRandomFromHand($state, $seat, $opps[0], (int) ($step['count'] ?? 1), $events);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent',
                    'op' => 'steal_random_hand',
                    'seatIndex' => $seat,
                    'count' => (int) ($step['count'] ?? 1),
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle einen Gegner zum Stehlen von Handkarten',
                    'titleEn' => 'Choose an opponent to steal random hand cards from',
                    'options' => $this->seatOptions($state, $opps),
                ]);
                return;

            case 'boredom':
                $opps = array_values(array_filter(
                    $this->opponentSeats($state, $seat),
                    static fn(int $s): bool => $state['players'][$s]['hand'] !== []
                ));
                if ($opps === []) {
                    return;
                }
                if (count($opps) === 1) {
                    $this->stealRandomFromHand($state, $seat, $opps[0], 1, $events);
                    $this->unshiftEffect($state, ['op' => 'give_hand_card_to_seat', 'seat' => $seat, 'targetSeat' => $opps[0], 'sourceCardKey' => $src]);
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent',
                    'op' => 'boredom_pick_opponent',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Langeweile: Wähle einen Gegner zum Handkarten-Tausch',
                    'titleEn' => 'Boredom: Choose an opponent to steal from and give back to',
                    'options' => $this->seatOptions($state, $opps),
                ]);
                return;

            case 'give_hand_card_to_seat':
                $targetSeat = (int) ($step['targetSeat'] ?? -1);
                if (!isset($state['players'][$targetSeat]) || $state['players'][$seat]['hand'] === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_hand_cards',
                    'op' => 'give_hand_card_to_seat',
                    'seatIndex' => $seat,
                    'targetSeat' => $targetSeat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle 1 Handkarte zum Weitergeben',
                    'titleEn' => 'Choose 1 card from your hand to give',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($state['players'][$seat]['hand']),
                ]);
                return;

            case 'brave':
            case 'nosy':
                $opps = array_values(array_filter(
                    $this->opponentSeats($state, $seat),
                    static fn(int $s): bool => $state['players'][$s]['hand'] !== []
                ));
                if ($opps === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_opponent',
                    'op' => $op . '_pick_opponent',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => $op === 'brave' ? 'Mutig: Wähle einen Gegner zum gegenseitigen Hand-Stehlen' : 'Neugierig: Wähle einen Gegner (2 zufällige Handkarten ansehen)',
                    'titleEn' => $op === 'brave' ? 'Brave: Choose an opponent to view hands and steal 1' : 'Nosy: Choose an opponent to peek 2 random cards',
                    'options' => $this->seatOptions($state, $opps),
                ]);
                return;

            case 'clever':
                // Simplified cleanly: each opponent with cards reveals 1 random/chosen card, then actor steals & plays 1
                $revealed = [];
                for ($offset = 1; $offset < $state['playerCount']; $offset++) {
                    $opp = ($seat + $offset) % $state['playerCount'];
                    if ($state['players'][$opp]['hand'] !== []) {
                        $pickIdx = $this->nextRand($state, count($state['players'][$opp]['hand']));
                        $revealed[] = [
                            'id' => $opp . ':' . $state['players'][$opp]['hand'][$pickIdx],
                            'seat' => $opp,
                            'cardKey' => $state['players'][$opp]['hand'][$pickIdx],
                        ];
                    }
                }
                if ($revealed === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_revealed_card',
                    'op' => 'clever_steal_and_play',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Schlau: Stiehl 1 aufgedeckte Karte und spiele sie sofort aus',
                    'titleEn' => 'Clever: Steal 1 revealed card and play it immediately',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $revealed,
                ]);
                return;

            case 'replay_action_from_pile':
                $ownOnly = !empty($step['ownPile']);
                $candidates = [];
                $seats = $ownOnly ? [$seat] : $this->opponentSeats($state, $seat);
                foreach ($seats as $s) {
                    foreach ($state['players'][$s]['traitPile'] as $k) {
                        if ($k === 'trait-painted-shell' || $k === 'trait-inventive') {
                            continue;
                        }
                        $subs = (array) ($catalog[$k]['subtypes'] ?? []);
                        if (in_array('action', $subs, true)) {
                            $candidates[] = ['id' => $s . ':' . $k, 'seat' => $s, 'cardKey' => (string) $k];
                        }
                    }
                }
                if ($candidates === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_action_to_replay',
                    'op' => 'replay_action_from_pile',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Wähle eine Aktion (A) zum erneuten Ausführen',
                    'titleEn' => 'Choose an action (A) to replay',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $candidates,
                ]);
                return;

            case 'optimistic_nihilism':
                // Jump directly to the next catastrophe in ageDeck, skipping remaining ages & turns, no stabilize
                $state['turnState']['traitsRemaining'] = 0;
                $state['turnState']['skipStabilize'] = true;
                while ($state['ageDeck'] !== []) {
                    $next = (string) $state['ageDeck'][0];
                    if (($catalog[$next]['cardType'] ?? '') === 'catastrophe') {
                        break;
                    }
                    array_shift($state['ageDeck']);
                }
                $state['turnOrderPos'] = count($state['turnOrder']);
                $this->emit($state, $events, 'optimistic_nihilism_jump', $seat, []);
                return;

            case 'age_of_reason_pick':
                $drawn = $this->drawCards($state, $seat, 3, $events);
                if (count($drawn) <= 1) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_hand_cards',
                    'op' => 'age_of_reason_keep',
                    'seatIndex' => $seat,
                    'drawnCards' => $drawn,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Zeitalter der Vernunft: Wähle 1 Karte zum Behalten (2 werden abgeworfen)',
                    'titleEn' => 'Age of Reason: Keep 1 drawn card (discard the other 2)',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($drawn),
                ]);
                return;

            case 'age_alien_terraform':
                $doms = array_values(array_filter(
                    $state['players'][$seat]['hand'],
                    static fn(string $k): bool => in_array('dominant', (array) ($catalog[$k]['subtypes'] ?? []), true)
                ));
                if ($doms === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_optional_cards',
                    'op' => 'age_alien_terraform',
                    'seatIndex' => $seat,
                    'sourceCardKey' => $src,
                    'titleDe' => 'Terraforming: Optional dominante Handkarten abwerfen & sofort stabilisieren',
                    'titleEn' => 'Alien Terraform: Optionally discard dominant cards from hand & stabilize',
                    'minSelect' => 0,
                    'maxSelect' => count($doms),
                    'options' => $this->handCardOptions($doms),
                ]);
                return;

            case 'stabilize_now':
                $this->runStabilize($state, $seat, null, $catalog, $events);
                return;

            // World's End trait prompts (at 3rd catastrophe before final catastrophe gold effect)
            case 'we_eloquence':
                $playable = $this->getPlayableCardKeys($state, $seat, $catalog);
                if ($playable === []) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_optional_card',
                    'op' => 'we_eloquence',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-eloquence',
                    'titleDe' => 'Eloquenz (Weltende): Spiele 1 weitere Eigenschaft (Aktion ignoriert)',
                    'titleEn' => "Eloquence (World's End): Play 1 more trait (ignore action)",
                    'minSelect' => 0,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($playable),
                ]);
                return;

            case 'we_sneaky':
                if (!in_array('trait-sneaky', $state['players'][$seat]['hand'], true)) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'confirm',
                    'op' => 'we_sneaky',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-sneaky',
                    'titleDe' => 'Hinterlistig (Weltende): Jetzt aus der Hand ausspielen?',
                    'titleEn' => "Sneaky (World's End): Play from your hand now?",
                    'options' => [
                        ['id' => 'yes', 'labelDe' => 'Ja, Hinterlistig ausspielen (+2)', 'labelEn' => 'Yes, play Sneaky (+2)'],
                        ['id' => 'no', 'labelDe' => 'Nein', 'labelEn' => 'No'],
                    ],
                ]);
                return;

            case 'we_faith':
                $this->openPrompt($state, [
                    'kind' => 'select_faith_swap',
                    'op' => 'we_faith',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-faith',
                    'titleDe' => 'Glaube (Weltende): Optional 1 Farbe auf all deinen Karten ändern',
                    'titleEn' => "Faith (World's End): Optionally change 1 color to another on all your traits",
                    'options' => $this->colorOptions(self::BASE_COLORS),
                ]);
                return;

            case 'we_sentience':
                $this->openPrompt($state, [
                    'kind' => 'select_color',
                    'op' => 'we_sentience',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-sentience',
                    'titleDe' => 'Empfindungsfähigkeit (Weltende): Wähle eine Farbe (+1 pro Karte)',
                    'titleEn' => "Sentience (World's End): Choose a color (+1 per trait)",
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->colorOptions(self::BASE_COLORS),
                ]);
                return;

            case 'we_viral':
                $this->openPrompt($state, [
                    'kind' => 'select_color',
                    'op' => 'we_viral',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-viral',
                    'titleDe' => 'Viral (Weltende): Wähle eine Farbe (-1 für Gegner pro Karte)',
                    'titleEn' => "Viral (World's End): Choose a color (-1 to opponents per trait)",
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->colorOptions(self::BASE_COLORS),
                ]);
                return;

            case 'we_hyper_intelligence':
                $this->openPrompt($state, [
                    'kind' => 'select_color',
                    'op' => 'we_hyper_intelligence',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-hyper-intelligence',
                    'titleDe' => 'Hyperintelligenz (Weltende): Wähle eine Farbe (Gegner werfen 1 zufällige aus dem Trait Pile ab)',
                    'titleEn' => "Hyper-Intelligence (World's End): Choose a color (opponents discard 1 random)",
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->colorOptions(self::BASE_COLORS),
                ]);
                return;

            case 'we_prepper':
                $cats = (array) ($state['catastrophesRevealed'] ?? []);
                if (count($cats) < 2) {
                    return;
                }
                $this->openPrompt($state, [
                    'kind' => 'select_catastrophe',
                    'op' => 'we_prepper',
                    'seatIndex' => $seat,
                    'sourceCardKey' => 'trait-prepper',
                    'titleDe' => 'Vorsorger (Weltende): Wähle 1 der 3 Katastrophen für die Endwertung',
                    'titleEn' => "Prepper (World's End): Choose 1 of the 3 catastrophes to end on",
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($cats),
                ]);
                return;

            case 'resolve_final_catastrophe':
                $this->resolveFinalCatastropheGoldEffect($state, $catalog, $events);
                return;

            case 'finalize_scores':
                $this->finalizeMatch($state, $catalog, $events);
                return;
        }
    }

    // -------------------------------------------------------------------------
    // Prompt Resolution Handler
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $prompt
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function handlePromptResolution(
        array &$state,
        array $prompt,
        mixed $selection,
        array $catalog,
        array &$events,
    ): void {
        $op = (string) ($prompt['op'] ?? '');
        $seat = (int) $prompt['seatIndex'];

        $state['pendingPrompt'] = null;
        $state['phase'] = 'player_turn';

        switch ($op) {
            case 'discard_hand':
            case 'stabilize_discard':
                $chosen = $this->normalizeStringList($selection);
                $min = (int) ($prompt['minSelect'] ?? 1);
                $max = (int) ($prompt['maxSelect'] ?? $min);
                if (count($chosen) < $min || count($chosen) > $max) {
                    throw new InvalidArgumentException('invalid_selection_count');
                }
                foreach ($chosen as $cardKey) {
                    if (!in_array($cardKey, $state['players'][$seat]['hand'], true)) {
                        throw new InvalidArgumentException('card_not_in_hand');
                    }
                    $this->removeCardFromHand($state, $seat, $cardKey);
                    $state['discardPile'][] = $cardKey;
                }
                $this->emit($state, $events, 'cards_discarded', $seat, ['count' => count($chosen), 'cardKeys' => $chosen]);
                if ($op === 'stabilize_discard') {
                    $this->finishAfterStabilize($state, $seat, $catalog, $events);
                }
                return;

            case 'play_hand_card_now':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== []) {
                    $k = $chosen[0];
                    if (in_array($k, $state['players'][$seat]['hand'], true) && $this->canPlayTrait($state, $seat, $k, $catalog)) {
                        $this->removeCardFromHand($state, $seat, $k);
                        $this->enterTraitWithPlayWhenCheck($state, $seat, $k, false, $catalog, $events);
                    }
                }
                return;

            case 'confirm_discard_hand_stabilize':
                if ($selection === 'yes') {
                    $this->discardEntireHand($state, $seat, $events);
                    $this->unshiftEffect($state, ['op' => 'stabilize_now', 'seat' => $seat]);
                }
                return;

            case 'confirm_return_self_replicating':
                if ($selection === 'yes' && in_array('trait-self-replicating', $state['players'][$seat]['traitPile'], true)) {
                    $this->removeTraitFromPile($state, $seat, 'trait-self-replicating', $catalog, $events);
                    $state['players'][$seat]['hand'][] = 'trait-self-replicating';
                    $this->emit($state, $events, 'trait_returned_to_hand', $seat, ['cardKey' => 'trait-self-replicating']);
                }
                return;

            case 'persuasive':
                $color = is_array($selection) ? (string) ($selection[0] ?? '') : (string) $selection;
                if (!in_array($color, self::BASE_COLORS, true)) {
                    throw new InvalidArgumentException('invalid_color');
                }
                for ($s = 0; $s < $state['playerCount']; $s++) {
                    $kept = [];
                    foreach ($state['players'][$s]['hand'] as $k) {
                        $cols = (array) ($catalog[$k]['colors'] ?? ['colorless']);
                        if (in_array($color, $cols, true)) {
                            $state['discardPile'][] = $k;
                        } else {
                            $kept[] = $k;
                        }
                    }
                    $state['players'][$s]['hand'] = $kept;
                }
                $this->emit($state, $events, 'persuasive_resolved', $seat, ['color' => $color]);
                return;

            case 'take_from_discard':
                $indices = array_map('intval', $this->normalizeStringList($selection));
                rsort($indices);
                $taken = [];
                foreach (array_unique($indices) as $idx) {
                    if (isset($state['discardPile'][$idx])) {
                        $taken[] = (string) $state['discardPile'][$idx];
                        $state['players'][$seat]['hand'][] = $state['discardPile'][$idx];
                        array_splice($state['discardPile'], $idx, 1);
                    }
                }
                if ($taken !== []) {
                    $this->emit($state, $events, 'discard_cards_taken', $seat, ['cardKeys' => $taken]);
                }
                return;

            case 'play_from_discard':
                $indices = $this->normalizeStringList($selection);
                if ($indices === []) {
                    return;
                }
                $idx = (int) $indices[0];
                if (!isset($state['discardPile'][$idx])) {
                    throw new InvalidArgumentException('invalid_discard_index');
                }
                $cardKey = (string) $state['discardPile'][$idx];
                array_splice($state['discardPile'], $idx, 1);
                $this->enterTraitWithPlayWhenCheck(
                    $state,
                    $seat,
                    $cardKey,
                    (bool) ($prompt['ignoreAction'] ?? true),
                    $catalog,
                    $events,
                );
                return;

            case 'discard_own_trait':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== []) {
                    $this->discardTraitFromPile($state, $seat, $chosen[0], $catalog, $events);
                }
                return;

            case 'return_own_trait_to_hand':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], $state['players'][$seat]['traitPile'], true)) {
                    $this->removeTraitFromPile($state, $seat, $chosen[0], $catalog, $events);
                    $state['players'][$seat]['hand'][] = $chosen[0];
                    $this->emit($state, $events, 'trait_returned_to_hand', $seat, ['cardKey' => $chosen[0]]);
                }
                return;

            case 'give_own_trait':
                if (!is_array($selection) || !isset($selection['cardKey'], $selection['targetSeat'])) {
                    throw new InvalidArgumentException('invalid_selection');
                }
                $this->moveTraitBetweenPiles($state, $seat, (int) $selection['targetSeat'], (string) $selection['cardKey'], $catalog, $events);
                return;

            case 'move_specific_trait_to_opponent':
                $targetSeat = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                $this->moveTraitBetweenPiles($state, $seat, $targetSeat, (string) $prompt['cardKey'], $catalog, $events);
                return;

            case 'steal_opponent_trait':
                [$fromSeat, $cardKey] = $this->parseSeatCard($selection);
                $this->moveTraitBetweenPiles($state, $fromSeat, $seat, $cardKey, $catalog, $events);
                if (!empty($prompt['playAction'])) {
                    $this->enqueueTraitAction($state, $seat, $cardKey);
                }
                return;

            case 'return_opponent_trait_to_hand':
                [$fromSeat, $cardKey] = $this->parseSeatCard($selection);
                $this->removeTraitFromPile($state, $fromSeat, $cardKey, $catalog, $events);
                $state['players'][$fromSeat]['hand'][] = $cardKey;
                $this->emit($state, $events, 'trait_returned_to_hand', $fromSeat, ['cardKey' => $cardKey, 'bySeat' => $seat]);
                return;

            case 'swap_specific_with_opponent_trait':
                [$fromSeat, $oppKey] = $this->parseSeatCard($selection);
                $ownKey = (string) $prompt['ownCardKey'];
                $this->moveTraitBetweenPiles($state, $seat, $fromSeat, $ownKey, $catalog, $events);
                $this->moveTraitBetweenPiles($state, $fromSeat, $seat, $oppKey, $catalog, $events);
                return;

            case 'swap_any_two_traits':
                $items = $this->normalizeStringList($selection);
                if (count($items) !== 2) {
                    throw new InvalidArgumentException('invalid_selection_count');
                }
                [$seatA, $keyA] = $this->parseSeatCard($items[0]);
                [$seatB, $keyB] = $this->parseSeatCard($items[1]);
                if ($seatA === $seatB) {
                    throw new InvalidArgumentException('must_select_two_different_piles');
                }
                $colorRule = (string) ($prompt['colorRule'] ?? 'any');
                if (!$this->matchesSwapColorRule($keyA, $keyB, $colorRule, $catalog)) {
                    throw new InvalidArgumentException('invalid_color_pair');
                }
                $this->moveTraitBetweenPiles($state, $seatA, $seatB, $keyA, $catalog, $events);
                $this->moveTraitBetweenPiles($state, $seatB, $seatA, $keyB, $catalog, $events);
                return;

            case 'reckless_step1':
                [$oppSeat, $oppKey] = $this->parseSeatCard($selection);
                $this->discardTraitFromPile($state, $oppSeat, $oppKey, $catalog, $events);
                // Opponent now discards 1 trait from actor's pile (excluding Reckless)
                $actorRemovable = array_values(array_filter(
                    $this->findRemovableTraits($state['players'][$seat]['traitPile'], $catalog),
                    static fn(string $k): bool => $k !== 'trait-reckless'
                ));
                if ($actorRemovable !== []) {
                    $this->openPrompt($state, [
                        'kind' => 'select_target_trait',
                        'op' => 'reckless_step2',
                        'seatIndex' => $oppSeat,
                        'targetSeat' => $seat,
                        'sourceCardKey' => 'trait-reckless',
                        'titleDe' => 'Rücksichtslos: Wirf 1 Eigenschaft aus dem Trait Pile des Gegners ab',
                        'titleEn' => "Reckless: Discard 1 trait from your opponent's trait pile",
                        'minSelect' => 1,
                        'maxSelect' => 1,
                        'options' => $this->handCardOptions($actorRemovable),
                    ]);
                }
                return;

            case 'reckless_step2':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== []) {
                    $this->discardTraitFromPile($state, (int) $prompt['targetSeat'], $chosen[0], $catalog, $events);
                }
                return;

            case 'give_hand_card':
                if (!is_array($selection) || !isset($selection['cardKey'], $selection['targetSeat'])) {
                    throw new InvalidArgumentException('invalid_selection');
                }
                $cardKey = (string) $selection['cardKey'];
                $targetSeat = (int) $selection['targetSeat'];
                $this->removeCardFromHand($state, $seat, $cardKey);
                $state['players'][$targetSeat]['hand'][] = $cardKey;
                return;

            case 'give_hand_card_to_seat':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== []) {
                    $this->removeCardFromHand($state, $seat, $chosen[0]);
                    $state['players'][(int) $prompt['targetSeat']]['hand'][] = $chosen[0];
                }
                return;

            case 'swap_hands':
                $opp = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                $this->swapHands($state, $seat, $opp, $events);
                return;

            case 'steal_random_hand':
                $opp = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                $this->stealRandomFromHand($state, $seat, $opp, (int) ($prompt['count'] ?? 1), $events);
                return;

            case 'boredom_pick_opponent':
                $opp = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                $this->stealRandomFromHand($state, $seat, $opp, 1, $events);
                $this->unshiftEffect($state, ['op' => 'give_hand_card_to_seat', 'seat' => $seat, 'targetSeat' => $opp, 'sourceCardKey' => 'trait-boredom']);
                return;

            case 'brave_pick_opponent':
                $opp = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                if ($state['players'][$opp]['hand'] !== []) {
                    $this->openPrompt($state, [
                        'kind' => 'select_hand_cards',
                        'op' => 'brave_actor_steal',
                        'seatIndex' => $seat,
                        'targetSeat' => $opp,
                        'sourceCardKey' => 'trait-brave',
                        'titleDe' => 'Mutig: Wähle 1 Karte aus der Hand des Gegners',
                        'titleEn' => "Brave: Choose 1 card to steal from opponent's hand",
                        'minSelect' => 1,
                        'maxSelect' => 1,
                        'options' => $this->handCardOptions($state['players'][$opp]['hand']),
                    ]);
                }
                return;

            case 'brave_actor_steal':
                $opp = (int) $prompt['targetSeat'];
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], $state['players'][$opp]['hand'], true)) {
                    $this->removeCardFromHand($state, $opp, $chosen[0]);
                    $state['players'][$seat]['hand'][] = $chosen[0];
                }
                if ($state['players'][$seat]['hand'] !== []) {
                    $this->openPrompt($state, [
                        'kind' => 'select_hand_cards',
                        'op' => 'brave_opp_steal',
                        'seatIndex' => $opp,
                        'targetSeat' => $seat,
                        'sourceCardKey' => 'trait-brave',
                        'titleDe' => 'Mutig: Wähle 1 Karte aus der Hand des Gegners',
                        'titleEn' => "Brave: Choose 1 card to steal from opponent's hand",
                        'minSelect' => 1,
                        'maxSelect' => 1,
                        'options' => $this->handCardOptions($state['players'][$seat]['hand']),
                    ]);
                }
                return;

            case 'brave_opp_steal':
                $target = (int) $prompt['targetSeat'];
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], $state['players'][$target]['hand'], true)) {
                    $this->removeCardFromHand($state, $target, $chosen[0]);
                    $state['players'][$seat]['hand'][] = $chosen[0];
                }
                return;

            case 'nosy_pick_opponent':
                $opp = (int) (is_array($selection) ? ($selection[0] ?? -1) : $selection);
                $oppHand = $state['players'][$opp]['hand'];
                if ($oppHand === []) {
                    return;
                }
                $shuffled = $this->shuffleDeterministic($oppHand, $state['rngState']);
                $peeked = array_slice($shuffled, 0, min(2, count($shuffled)));
                $this->openPrompt($state, [
                    'kind' => 'select_hand_cards',
                    'op' => 'nosy_steal_and_play',
                    'seatIndex' => $seat,
                    'targetSeat' => $opp,
                    'sourceCardKey' => 'trait-nosy',
                    'titleDe' => 'Neugierig: Stiehl 1 Karte und spiele sie sofort aus',
                    'titleEn' => 'Nosy: Steal 1 card and play it immediately',
                    'minSelect' => 1,
                    'maxSelect' => 1,
                    'options' => $this->handCardOptions($peeked),
                ]);
                return;

            case 'nosy_steal_and_play':
                $opp = (int) $prompt['targetSeat'];
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], $state['players'][$opp]['hand'], true)) {
                    $k = $chosen[0];
                    $this->removeCardFromHand($state, $opp, $k);
                    if ($this->canPlayTrait($state, $seat, $k, $catalog)) {
                        $this->enterTraitWithPlayWhenCheck($state, $seat, $k, false, $catalog, $events);
                    } else {
                        $state['players'][$seat]['hand'][] = $k;
                    }
                }
                return;

            case 'clever_steal_and_play':
                [$opp, $k] = $this->parseSeatCard($selection);
                if (in_array($k, $state['players'][$opp]['hand'], true)) {
                    $this->removeCardFromHand($state, $opp, $k);
                    if ($this->canPlayTrait($state, $seat, $k, $catalog)) {
                        $this->enterTraitWithPlayWhenCheck($state, $seat, $k, false, $catalog, $events);
                    } else {
                        $state['players'][$seat]['hand'][] = $k;
                    }
                }
                return;

            case 'replay_action_from_pile':
                [, $k] = $this->parseSeatCard($selection);
                $this->enqueueTraitAction($state, $seat, $k);
                return;

            case 'age_of_reason_keep':
                $chosen = $this->normalizeStringList($selection);
                $keep = $chosen[0] ?? null;
                foreach ((array) ($prompt['drawnCards'] ?? []) as $k) {
                    if ($k !== $keep && in_array($k, $state['players'][$seat]['hand'], true)) {
                        $this->removeCardFromHand($state, $seat, (string) $k);
                        $state['discardPile'][] = (string) $k;
                    }
                }
                return;

            case 'age_alien_terraform':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== []) {
                    foreach ($chosen as $k) {
                        if (in_array($k, $state['players'][$seat]['hand'], true)) {
                            $this->removeCardFromHand($state, $seat, $k);
                            $state['discardPile'][] = $k;
                        }
                    }
                    $this->unshiftEffect($state, ['op' => 'stabilize_now', 'seat' => $seat]);
                }
                return;

            case 'age_nietzsche_choice':
                if ($selection === 'nietzsche') {
                    $this->discardEntireHand($state, $seat, $events);
                    $this->drawCards($state, $seat, 3, $events);
                    $this->finishAfterStabilize($state, $seat, $catalog, $events);
                } else {
                    $this->runStabilize($state, $seat, null, $catalog, $events);
                }
                return;

            case 'age_prosperity_choice':
                if ($selection === 'skip') {
                    $this->finishAfterStabilize($state, $seat, $catalog, $events);
                } else {
                    $this->runStabilize($state, $seat, null, $catalog, $events);
                }
                return;

            case 'age_enlightenment_discard':
                $chosen = $this->normalizeStringList($selection);
                foreach (array_slice($chosen, 0, 2) as $k) {
                    if (in_array($k, $state['players'][$seat]['hand'], true)) {
                        $this->removeCardFromHand($state, $seat, $k);
                        $state['discardPile'][] = $k;
                    }
                }
                $state['turnState']['enlightenmentDone'] = true;
                $this->runStabilize($state, $seat, null, $catalog, $events);
                return;

            case 'play_when_late':
                if ($selection === 'yes' && in_array('trait-late', $state['players'][$seat]['hand'], true)) {
                    $this->removeCardFromHand($state, $seat, 'trait-late');
                    $this->addTraitToPile($state, $seat, 'trait-late', $catalog, $events);
                    $this->emit($state, $events, 'trait_played', $seat, ['cardKey' => 'trait-late', 'via' => 'play_when_late']);
                }
                $this->advanceToNextPlayerOrAge($state, $catalog, $events);
                return;

            // World's End resolutions
            case 'we_eloquence':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], $state['players'][$seat]['hand'], true)) {
                    $this->removeCardFromHand($state, $seat, $chosen[0]);
                    $this->addTraitToPile($state, $seat, $chosen[0], $catalog, $events);
                    $this->emit($state, $events, 'we_eloquence_played', $seat, ['cardKey' => $chosen[0]]);
                }
                return;

            case 'we_sneaky':
                if ($selection === 'yes' && in_array('trait-sneaky', $state['players'][$seat]['hand'], true)) {
                    $this->removeCardFromHand($state, $seat, 'trait-sneaky');
                    $this->addTraitToPile($state, $seat, 'trait-sneaky', $catalog, $events);
                    $this->emit($state, $events, 'we_sneaky_played', $seat, ['cardKey' => 'trait-sneaky']);
                }
                return;

            case 'we_faith':
                if (is_array($selection) && isset($selection['from'], $selection['to'])) {
                    $from = strtolower((string) $selection['from']);
                    $to = strtolower((string) $selection['to']);
                    if (in_array($from, self::BASE_COLORS, true) && in_array($to, self::BASE_COLORS, true) && $from !== $to) {
                        $state['players'][$seat]['faithColorMap'] = ['from' => $from, 'to' => $to];
                        $this->emit($state, $events, 'we_faith_swapped', $seat, ['from' => $from, 'to' => $to]);
                    }
                }
                return;

            case 'we_sentience':
                $c = is_array($selection) ? (string) ($selection[0] ?? '') : (string) $selection;
                if (in_array($c, self::BASE_COLORS, true)) {
                    $state['players'][$seat]['sentienceColor'] = $c;
                    $this->emit($state, $events, 'we_sentience_chosen', $seat, ['color' => $c]);
                }
                return;

            case 'we_viral':
                $c = is_array($selection) ? (string) ($selection[0] ?? '') : (string) $selection;
                if (in_array($c, self::BASE_COLORS, true)) {
                    $state['players'][$seat]['viralColor'] = $c;
                    $this->emit($state, $events, 'we_viral_chosen', $seat, ['color' => $c]);
                }
                return;

            case 'we_hyper_intelligence':
                $c = is_array($selection) ? (string) ($selection[0] ?? '') : (string) $selection;
                if (!in_array($c, self::BASE_COLORS, true)) {
                    throw new InvalidArgumentException('invalid_color');
                }
                $this->emit($state, $events, 'we_hyper_intelligence_chosen', $seat, ['color' => $c]);
                for ($s = 0; $s < $state['playerCount']; $s++) {
                    if ($s === $seat) {
                        continue;
                    }
                    $rem = $this->findRemovableTraits($state['players'][$s]['traitPile'], $catalog, colorFilter: $c);
                    if ($rem !== []) {
                        $pick = $rem[$this->nextRand($state, count($rem))];
                        $this->discardTraitFromPile($state, $s, $pick, $catalog, $events);
                    }
                }
                return;

            case 'we_prepper':
                $chosen = $this->normalizeStringList($selection);
                if ($chosen !== [] && in_array($chosen[0], (array) $state['catastrophesRevealed'], true)) {
                    $state['effectiveFinalCatastropheKey'] = $chosen[0];
                    $this->emit($state, $events, 'prepper_chose_catastrophe', $seat, ['catastropheKey' => $chosen[0]]);
                }
                return;
        }
    }

    // -------------------------------------------------------------------------
    // End of Turn, Stabilization, Ages & Catastrophes
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function beginEndOfTurn(array &$state, array $catalog, array &$events): void
    {
        $seat = (int) $state['activePlayerSeat'];
        $ageKey = (string) ($state['currentAgeKey'] ?? '');

        if (!empty($state['turnState']['skipStabilize']) || !empty($state['deckExhausted'])) {
            $this->finishAfterStabilize($state, $seat, $catalog, $events);
            return;
        }

        // Age of Nietzsche: optionally discard hand & draw 3 instead of stabilizing
        if ($ageKey === 'age-age-of-nietzsche') {
            $this->openPrompt($state, [
                'kind' => 'confirm',
                'op' => 'age_nietzsche_choice',
                'seatIndex' => $seat,
                'sourceCardKey' => $ageKey,
                'titleDe' => 'Zeitalter von Nietzsche: Hand abwerfen & 3 ziehen statt stabilisieren?',
                'titleEn' => 'Age of Nietzsche: Discard hand and draw 3 instead of stabilizing?',
                'options' => [
                    ['id' => 'stabilize', 'labelDe' => 'Normal stabilisieren', 'labelEn' => 'Stabilize normally'],
                    ['id' => 'nietzsche', 'labelDe' => 'Hand abwerfen & 3 ziehen', 'labelEn' => 'Discard hand & draw 3'],
                ],
            ]);
            return;
        }

        // Prosperity: may choose not to stabilize
        if ($ageKey === 'age-prosperity') {
            $this->openPrompt($state, [
                'kind' => 'confirm',
                'op' => 'age_prosperity_choice',
                'seatIndex' => $seat,
                'sourceCardKey' => $ageKey,
                'titleDe' => 'Wohlstand: Möchtest du am Zugende stabilisieren?',
                'titleEn' => 'Prosperity: Do you want to stabilize at the end of your turn?',
                'options' => [
                    ['id' => 'stabilize', 'labelDe' => 'Stabilisieren', 'labelEn' => 'Stabilize'],
                    ['id' => 'skip', 'labelDe' => 'Nicht stabilisieren', 'labelEn' => 'Do not stabilize'],
                ],
            ]);
            return;
        }

        // Enlightenment: may discard up to 2 cards before stabilizing
        if ($ageKey === 'age-enlightenment' && empty($state['turnState']['enlightenmentDone']) && $state['players'][$seat]['hand'] !== []) {
            $max = min(2, count($state['players'][$seat]['hand']));
            $this->openPrompt($state, [
                'kind' => 'select_optional_cards',
                'op' => 'age_enlightenment_discard',
                'seatIndex' => $seat,
                'sourceCardKey' => $ageKey,
                'titleDe' => 'Erleuchtung: Optional bis zu 2 Karten vor dem Stabilisieren abwerfen',
                'titleEn' => 'Enlightenment: Optionally discard up to 2 cards before stabilizing',
                'minSelect' => 0,
                'maxSelect' => $max,
                'options' => $this->handCardOptions($state['players'][$seat]['hand']),
            ]);
            return;
        }

        $targetOverride = $ageKey === 'age-age-of-wonder' ? 4 : null;
        $this->runStabilize($state, $seat, $targetOverride, $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function runStabilize(
        array &$state,
        int $seat,
        ?int $targetOverride,
        array $catalog,
        array &$events,
    ): void {
        $target = $targetOverride ?? (int) $state['players'][$seat]['genePool'];
        $handCount = count($state['players'][$seat]['hand']);

        if ($handCount < $target) {
            $this->drawCards($state, $seat, $target - $handCount, $events);
            $this->emit($state, $events, 'stabilized', $seat, ['target' => $target, 'drew' => $target - $handCount]);
            $this->finishAfterStabilize($state, $seat, $catalog, $events);
            return;
        }

        if ($handCount > $target) {
            $excess = $handCount - $target;
            $this->openPrompt($state, [
                'kind' => 'select_hand_cards',
                'op' => 'stabilize_discard',
                'seatIndex' => $seat,
                'sourceCardKey' => 'stabilize',
                'titleDe' => sprintf('Stabilisieren (Genpool %d): Wähle %d Handkarte(n) zum Abwerfen', $target, $excess),
                'titleEn' => sprintf('Stabilize (Gene Pool %d): Choose %d card(s) to discard', $target, $excess),
                'minSelect' => $excess,
                'maxSelect' => $excess,
                'options' => $this->handCardOptions($state['players'][$seat]['hand']),
            ]);
            return;
        }

        $this->emit($state, $events, 'stabilized', $seat, ['target' => $target, 'drew' => 0]);
        $this->finishAfterStabilize($state, $seat, $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function finishAfterStabilize(array &$state, int $seat, array $catalog, array &$events): void
    {
        if (($state['currentAgeKey'] ?? '') === 'age-coastal-formations') {
            $this->drawCards($state, $seat, 1, $events);
        }

        // Play When: Late (may be played after stabilizing)
        if (in_array('trait-late', $state['players'][$seat]['hand'], true) && $this->canPlayTrait($state, $seat, 'trait-late', $catalog)) {
            $this->openPrompt($state, [
                'kind' => 'confirm',
                'op' => 'play_when_late',
                'seatIndex' => $seat,
                'sourceCardKey' => 'trait-late',
                'titleDe' => 'Verspätet: Jetzt nach dem Stabilisieren ausspielen?',
                'titleEn' => 'Late: Play Late from your hand after stabilizing?',
                'options' => [
                    ['id' => 'yes', 'labelDe' => 'Ja, Verspätet spielen (+1)', 'labelEn' => 'Yes, play Late (+1)'],
                    ['id' => 'no', 'labelDe' => 'Nein, Zug beenden', 'labelEn' => 'No, end turn'],
                ],
            ]);
            return;
        }

        $this->advanceToNextPlayerOrAge($state, $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function advanceToNextPlayerOrAge(array &$state, array $catalog, array &$events): void
    {
        $state['turnOrderPos'] = (int) $state['turnOrderPos'] + 1;

        if ($state['turnOrderPos'] < count($state['turnOrder'])) {
            $nextSeat = (int) $state['turnOrder'][$state['turnOrderPos']];
            $this->startPlayerTurn($state, $nextSeat, $catalog, $events);
            return;
        }

        // All players took a turn in this Age -> reveal the next Age (or 3rd catastrophe if deck exhausted)
        $this->revealNextAge($state, $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function startPlayerTurn(array &$state, int $seat, array $catalog, array &$events): void
    {
        $state['activePlayerSeat'] = $seat;
        $state['phase'] = 'player_turn';
        $state['turnState'] = $this->freshTurnState();

        // Echolocation persistent: draw 1 card at start of turn
        if (in_array('trait-echolocation', $state['players'][$seat]['traitPile'], true)) {
            $this->drawCards($state, $seat, 1, $events);
            $this->emit($state, $events, 'echolocation_draw', $seat, []);
        }

        // Awakening: preview next age before taking turn
        if (($state['currentAgeKey'] ?? '') === 'age-awakening') {
            $next = $state['ageDeck'][0] ?? null;
            $state['players'][$seat]['peekedAgeKey'] = is_string($next) ? $next : null;
        }

        $this->emit($state, $events, 'turn_started', $seat, ['ageKey' => $state['currentAgeKey']]);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function revealNextAge(array &$state, array $catalog, array &$events): void
    {
        // Clear previous round's peeked age hints
        for ($s = 0; $s < $state['playerCount']; $s++) {
            $state['players'][$s]['peekedAgeKey'] = null;
        }

        // If trait deck & discard ran out -> skip to 3rd catastrophe per FAQ
        if (!empty($state['deckExhausted'])) {
            while ($state['ageDeck'] !== []) {
                $peek = (string) $state['ageDeck'][0];
                if (($catalog[$peek]['cardType'] ?? '') === 'catastrophe' && count($state['catastrophesRevealed']) >= 2) {
                    break;
                }
                $popped = (string) array_shift($state['ageDeck']);
                if (($catalog[$popped]['cardType'] ?? '') === 'catastrophe') {
                    $state['catastrophesRevealed'][] = $popped;
                }
            }
        }

        if ($state['ageDeck'] === []) {
            $this->finalizeMatch($state, $catalog, $events);
            return;
        }

        $ageKey = (string) array_shift($state['ageDeck']);
        $isCatastrophe = ($catalog[$ageKey]['cardType'] ?? '') === 'catastrophe';
        $prevWasCatastrophe = ($catalog[(string) $state['currentAgeKey']]['cardType'] ?? '') === 'catastrophe';

        if ($prevWasCatastrophe && (int) $state['currentEra'] < 3) {
            $state['currentEra'] = (int) $state['currentEra'] + 1;
        }

        $eraIdx = max(0, min(2, (int) $state['currentEra'] - 1));
        $state['eras'][$eraIdx][] = $ageKey;
        $state['currentAgeKey'] = $ageKey;

        if ($isCatastrophe) {
            $state['catastrophesRevealed'][] = $ageKey;
            $catCount = count($state['catastrophesRevealed']);
            $this->emit($state, $events, 'catastrophe_revealed', null, [
                'cardKey' => $ageKey,
                'catastropheNumber' => $catCount,
            ]);

            if ($catCount >= 3) {
                // 3RD CATASTROPHE -> WORLD'S END! Do NOT rotate 1st player.
                $state['effectiveFinalCatastropheKey'] = $ageKey;
                $this->beginWorldsEnd($state, $catalog, $events);
                return;
            }

            // 1st or 2nd Catastrophe: rotate 1st player 1 clockwise, apply white effect
            $state['firstPlayerSeat'] = ((int) $state['firstPlayerSeat'] + 1) % (int) $state['playerCount'];
            $state['turnOrder'] = $this->clockwiseOrder((int) $state['firstPlayerSeat'], (int) $state['playerCount']);
            $state['turnOrderPos'] = 0;

            $this->applyCatastropheWhiteEffect($state, $ageKey, $catalog, $events);
            $this->startPlayerTurn($state, (int) $state['turnOrder'][0], $catalog, $events);
            return;
        }

        // Regular Age
        $this->emit($state, $events, 'age_revealed', null, ['cardKey' => $ageKey, 'era' => $state['currentEra']]);

        $order = $this->clockwiseOrder((int) $state['firstPlayerSeat'], (int) $state['playerCount']);
        if ($ageKey === 'age-the-messiah') {
            $order = array_reverse($order);
        }
        $state['turnOrder'] = $order;
        $state['turnOrderPos'] = 0;

        $this->applyRegularAgeImmediateEffect($state, $ageKey, $catalog, $events);
        $this->startPlayerTurn($state, (int) $state['turnOrder'][0], $catalog, $events);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function applyRegularAgeImmediateEffect(array &$state, string $ageKey, array $catalog, array &$events): void
    {
        $order = $state['turnOrder'];
        switch ($ageKey) {
            case 'age-flourish':
                foreach ($order as $s) {
                    $this->drawCards($state, $s, 2, $events);
                }
                break;

            case 'age-comet-showers':
                foreach ($order as $s) {
                    $this->discardRandomFromHand($state, $s, 1, $events);
                }
                break;

            case 'age-northern-winds':
                foreach ($order as $s) {
                    $this->drawCards($state, $s, 1, $events);
                    $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => 1, 'sourceCardKey' => $ageKey]);
                }
                break;

            case 'age-age-of-reason':
                foreach ($order as $s) {
                    $this->pushEffect($state, ['op' => 'age_of_reason_pick', 'seat' => $s, 'sourceCardKey' => $ageKey]);
                }
                break;

            case 'age-age-of-dracula':
                foreach ($order as $s) {
                    $this->discardRandomFromHand($state, $s, 1, $events);
                    if (in_array('trait-vampirism', $state['players'][$s]['traitPile'], true)) {
                        $this->pushEffect($state, ['op' => 'steal_random_hand', 'seat' => $s, 'count' => 1, 'sourceCardKey' => $ageKey]);
                    }
                }
                break;

            case 'age-alien-terraform':
                foreach ($order as $s) {
                    $this->pushEffect($state, ['op' => 'age_alien_terraform', 'seat' => $s, 'sourceCardKey' => $ageKey]);
                }
                break;

            case 'age-birth-of-a-hero':
                foreach ($order as $s) {
                    if (in_array('trait-heroic', $state['players'][$s]['hand'], true)) {
                        $this->removeCardFromHand($state, $s, 'trait-heroic');
                        // Exception in official rules: may play Heroic as 3rd Dominant without restriction!
                        $this->addTraitToPile($state, $s, 'trait-heroic', $catalog, $events);
                        $this->emit($state, $events, 'birth_of_a_hero_triggered', $s, []);
                    }
                }
                break;
        }
    }

    /**
     * Applies the 1st/2nd Catastrophe white effect (Gene Pool + penalty), respecting Denial.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function applyCatastropheWhiteEffect(array &$state, string $catKey, array $catalog, array &$events): void
    {
        $gpDelta = match ($catKey) {
            'catastrophe-deus-ex-machina', 'catastrophe-grey-goo' => 0,
            'catastrophe-nuclear-winter' => -2,
            'catastrophe-overpopulation' => 1,
            default => -1,
        };

        $order = $state['turnOrder'];
        $affected = [];
        foreach ($order as $s) {
            // Denial ignores the next catastrophe (EXCEPT The Four Horsemen!)
            if (!empty($state['players'][$s]['denialActive']) && $catKey !== 'catastrophe-the-four-horsemen') {
                $state['players'][$s]['denialActive'] = false;
                $this->emit($state, $events, 'denial_blocked_catastrophe', $s, ['cardKey' => $catKey]);
                continue;
            }
            $affected[] = $s;
            $this->adjustGenePool($state, $s, $gpDelta);
        }

        // Mega Tsunami: pass hand to the right (simultaneous among affected players)
        if ($catKey === 'catastrophe-mega-tsunami' && count($affected) >= 2) {
            $snapshot = [];
            foreach ($affected as $s) {
                $snapshot[$s] = $state['players'][$s]['hand'];
            }
            $n = count($affected);
            for ($i = 0; $i < $n; $i++) {
                $from = $affected[$i];
                $to = $affected[($i + $n - 1) % $n]; // right = counter-clockwise
                $state['players'][$to]['hand'] = $snapshot[$from];
            }
            return;
        }

        // The Big One: give 1 random/chosen card to left and right (auto-select random if >1 for smooth flow)
        if ($catKey === 'catastrophe-the-big-one') {
            $n = (int) $state['playerCount'];
            $transfers = [];
            foreach ($affected as $s) {
                $left = ($s + 1) % $n;
                $right = ($s + $n - 1) % $n;
                foreach (array_unique([$left, $right]) as $target) {
                    if ($target !== $s && $state['players'][$s]['hand'] !== []) {
                        $idx = $this->nextRand($state, count($state['players'][$s]['hand']));
                        $card = $state['players'][$s]['hand'][$idx];
                        array_splice($state['players'][$s]['hand'], $idx, 1);
                        $transfers[] = [$target, $card];
                    }
                }
            }
            foreach ($transfers as [$target, $card]) {
                $state['players'][$target]['hand'][] = $card;
            }
            return;
        }

        foreach ($affected as $s) {
            switch ($catKey) {
                case 'catastrophe-ai-takeover':
                    $excess = max(0, count($state['players'][$s]['hand']) - 1);
                    if ($excess > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $excess, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-deus-ex-machina':
                case 'catastrophe-nuclear-winter':
                    $this->pushEffect($state, ['op' => 'stabilize_now', 'seat' => $s, 'sourceCardKey' => $catKey]);
                    break;
                case 'catastrophe-glacial-meltdown':
                    $this->discardRandomFromHand($state, $s, 2, $events);
                    break;
                case 'catastrophe-grey-goo':
                    $this->discardEntireHand($state, $s, $events);
                    $this->pushEffect($state, ['op' => 'stabilize_now', 'seat' => $s, 'sourceCardKey' => $catKey]);
                    break;
                case 'catastrophe-ice-age':
                    $c = $this->countColorInPile($state['players'][$s]['traitPile'], 'red', $catalog);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-mass-extinction':
                    $c = $this->countColorInPile($state['players'][$s]['traitPile'], 'colorless', $catalog);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-overpopulation':
                    $distinct = 0;
                    foreach (self::BASE_COLORS as $bc) {
                        if ($this->countColorInPile($state['players'][$s]['traitPile'], $bc, $catalog) > 0) {
                            $distinct++;
                        }
                    }
                    if ($distinct > 0) {
                        $this->drawCards($state, $s, $distinct, $events);
                    }
                    break;
                case 'catastrophe-pulse-event':
                    $c = $this->countColorInPile($state['players'][$s]['traitPile'], 'purple', $catalog);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-retrovirus':
                    $c = $this->countColorInPile($state['players'][$s]['traitPile'], 'green', $catalog);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-solar-flare':
                    $c = (int) ceil(count($state['players'][$s]['hand']) / 2);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-super-volcano':
                    $c = $this->countColorInPile($state['players'][$s]['traitPile'], 'blue', $catalog);
                    if ($c > 0) {
                        $this->pushEffect($state, ['op' => 'discard_hand', 'seat' => $s, 'count' => $c, 'sourceCardKey' => $catKey]);
                    }
                    break;
                case 'catastrophe-the-four-horsemen':
                    $this->pushEffect($state, ['op' => 'discard_own_trait', 'seat' => $s, 'sourceCardKey' => $catKey]);
                    break;
            }
        }
    }

    /**
     * World's End sequence on 3rd catastrophe:
     * 1. All World's End traits in turn order (Eloquence, Sneaky, Prepper, Hyper-Intelligence, Faith, Sentience, Viral)
     * 2. Gold effect of the effective final catastrophe
     * 3. Scoring
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function beginWorldsEnd(array &$state, array $catalog, array &$events): void
    {
        $state['turnState']['traitsRemaining'] = 0;
        $state['turnState']['skipStabilize'] = true;
        $state['effectQueue'] = [];
        $order = $this->clockwiseOrder((int) $state['firstPlayerSeat'], (int) $state['playerCount']);

        foreach ($order as $s) {
            $pile = $state['players'][$s]['traitPile'];
            if (in_array('trait-eloquence', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_eloquence', 'seat' => $s]);
            }
            if (in_array('trait-sneaky', $state['players'][$s]['hand'], true)) {
                $this->pushEffect($state, ['op' => 'we_sneaky', 'seat' => $s]);
            }
            if (in_array('trait-prepper', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_prepper', 'seat' => $s]);
            }
            if (in_array('trait-hyper-intelligence', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_hyper_intelligence', 'seat' => $s]);
            }
            if (in_array('trait-faith', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_faith', 'seat' => $s]);
            }
            if (in_array('trait-sentience', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_sentience', 'seat' => $s]);
            }
            if (in_array('trait-viral', $pile, true)) {
                $this->pushEffect($state, ['op' => 'we_viral', 'seat' => $s]);
            }
        }

        $this->pushEffect($state, ['op' => 'resolve_final_catastrophe', 'seat' => (int) $state['firstPlayerSeat']]);
        $this->pushEffect($state, ['op' => 'finalize_scores', 'seat' => (int) $state['firstPlayerSeat']]);
    }

    /**
     * Resolves non-score Final Catastrophe gold actions (discards / Deus Ex Machina draw).
     * Pure point modifiers are computed cleanly in DoomlingsScoreCalculator.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function resolveFinalCatastropheGoldEffect(array &$state, array $catalog, array &$events): void
    {
        $catKey = (string) ($state['effectiveFinalCatastropheKey'] ?? '');
        $order = $this->clockwiseOrder((int) $state['firstPlayerSeat'], (int) $state['playerCount']);

        foreach ($order as $s) {
            // Denial blocks 3rd catastrophe gold effect unless Four Horsemen
            if (!empty($state['players'][$s]['denialActive']) && $catKey !== 'catastrophe-the-four-horsemen') {
                $state['players'][$s]['denialActive'] = false;
                $this->emit($state, $events, 'denial_blocked_catastrophe', $s, ['cardKey' => $catKey]);
                continue;
            }

            switch ($catKey) {
                case 'catastrophe-deus-ex-machina':
                    $drawn = $this->drawCards($state, $s, 1, $events);
                    if ($drawn !== []) {
                        $k = $drawn[0];
                        $this->removeCardFromHand($state, $s, $k);
                        $state['discardPile'][] = $k;
                        $pts = $catalog[$k]['points'] ?? 0;
                        $bonus = is_int($pts) ? $pts : 0;
                        $state['players'][$s]['deusExBonus'] = $bonus;
                        $this->emit($state, $events, 'deus_ex_machina_drawn', $s, ['cardKey' => $k, 'points' => $bonus]);
                    }
                    break;

                case 'catastrophe-glacial-meltdown':
                    $rem = $this->findRemovableTraits($state['players'][$s]['traitPile'], $catalog, colorFilter: 'blue');
                    if ($rem !== []) {
                        $pick = $rem[$this->nextRand($state, count($rem))];
                        $this->discardTraitFromPile($state, $s, $pick, $catalog, $events);
                    }
                    break;

                case 'catastrophe-mega-tsunami':
                    $rem = $this->findRemovableTraits($state['players'][$s]['traitPile'], $catalog, colorFilter: 'red');
                    if ($rem !== []) {
                        $pick = $rem[$this->nextRand($state, count($rem))];
                        $this->discardTraitFromPile($state, $s, $pick, $catalog, $events);
                    }
                    break;

                case 'catastrophe-mass-extinction':
                    $this->unshiftEffect($state, ['op' => 'discard_own_trait', 'seat' => $s, 'colorFilter' => 'green', 'sourceCardKey' => $catKey]);
                    break;

                case 'catastrophe-nuclear-winter':
                    $this->unshiftEffect($state, ['op' => 'discard_own_trait', 'seat' => $s, 'colorFilter' => 'colorless', 'sourceCardKey' => $catKey]);
                    break;

                case 'catastrophe-pulse-event':
                    $this->unshiftEffect($state, ['op' => 'discard_own_trait', 'seat' => $s, 'colorFilter' => 'purple', 'sourceCardKey' => $catKey]);
                    break;

                case 'catastrophe-the-four-horsemen':
                    $this->unshiftEffect($state, ['op' => 'discard_own_trait', 'seat' => $s, 'minFaceValue' => 4, 'sourceCardKey' => $catKey]);
                    break;
            }
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function finalizeMatch(array &$state, array $catalog, array &$events): void
    {
        $scoreInput = [];
        foreach ($state['players'] as $p) {
            $scoreInput[] = [
                'seatIndex' => (int) $p['seatIndex'],
                'traitKeys' => $p['traitPile'],
                'genePool' => (int) $p['genePool'],
                'handCount' => count($p['hand']),
                'faithColorMap' => $p['faithColorMap'],
                'sentienceColor' => $p['sentienceColor'],
                'viralColor' => $p['viralColor'],
                'deusExBonus' => (int) ($p['deusExBonus'] ?? 0),
            ];
        }

        $scores = $this->scorer->scoreAll(
            $scoreInput,
            $catalog,
            is_string($state['effectiveFinalCatastropheKey']) ? $state['effectiveFinalCatastropheKey'] : null,
        );

        $state['scores'] = $scores;
        $state['phase'] = 'finished';
        $state['pendingPrompt'] = null;
        $state['playWhenWindow'] = null;
        $state['effectQueue'] = [];

        $this->emit($state, $events, 'match_finished', null, ['scores' => $scores]);
    }

    // -------------------------------------------------------------------------
    // Low-Level Card & Pile Helpers (Gene Pool sync, Endurance, Regenerative Tissue)
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function addTraitToPile(array &$state, int $seat, string $cardKey, array $catalog, array &$events): void
    {
        $state['players'][$seat]['traitPile'][] = $cardKey;
        if ($cardKey === 'trait-denial') {
            $state['players'][$seat]['denialActive'] = true;
        }
        $this->applyTraitGenePoolModifier($state, $seat, $cardKey, +1);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function removeTraitFromPile(array &$state, int $seat, string $cardKey, array $catalog, array &$events): void
    {
        $idx = array_search($cardKey, $state['players'][$seat]['traitPile'], true);
        if ($idx === false) {
            return;
        }
        array_splice($state['players'][$seat]['traitPile'], (int) $idx, 1);
        $this->applyTraitGenePoolModifier($state, $seat, $cardKey, -1);
    }

    /**
     * Discards a trait from `$seat`'s pile, triggering Endurance & Regenerative Tissue!
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function discardTraitFromPile(array &$state, int $seat, string $cardKey, array $catalog, array &$events): void
    {
        if (!in_array($cardKey, $state['players'][$seat]['traitPile'], true)) {
            return;
        }
        $hadRegen = in_array('trait-regenerative-tissue', $state['players'][$seat]['traitPile'], true);

        // Endurance persistent: whenever discarded from trait pile, return it to trait pile
        if ($cardKey === 'trait-endurance') {
            $this->emit($state, $events, 'endurance_returned', $seat, []);
            return;
        }

        $this->removeTraitFromPile($state, $seat, $cardKey, $catalog, $events);
        $state['discardPile'][] = $cardKey;
        $this->emit($state, $events, 'trait_discarded', $seat, ['cardKey' => $cardKey]);

        // Regenerative Tissue persistent: play top card of deck (ignore actions)
        if ($hadRegen) {
            $drawn = $this->drawCards($state, $seat, 1, $events);
            if ($drawn !== []) {
                $top = $drawn[0];
                $this->removeCardFromHand($state, $seat, $top);
                if ($this->canPlayTrait($state, $seat, $top, $catalog)) {
                    $this->addTraitToPile($state, $seat, $top, $catalog, $events);
                    $this->emit($state, $events, 'regenerative_tissue_played', $seat, ['cardKey' => $top]);
                } else {
                    $state['discardPile'][] = $top;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param list<array<string, mixed>> $events
     */
    private function moveTraitBetweenPiles(
        array &$state,
        int $fromSeat,
        int $toSeat,
        string $cardKey,
        array $catalog,
        array &$events,
    ): void {
        if (!isset($state['players'][$fromSeat], $state['players'][$toSeat])) {
            throw new InvalidArgumentException('invalid_seat');
        }
        if (!in_array($cardKey, $state['players'][$fromSeat]['traitPile'], true)) {
            throw new InvalidArgumentException('trait_not_in_pile');
        }
        $subtypes = (array) ($catalog[$cardKey]['subtypes'] ?? []);
        if (in_array('dominant', $subtypes, true)) {
            throw new InvalidArgumentException('dominant_cannot_be_moved');
        }
        $this->removeTraitFromPile($state, $fromSeat, $cardKey, $catalog, $events);
        $this->addTraitToPile($state, $toSeat, $cardKey, $catalog, $events);
        $this->emit($state, $events, 'trait_moved', $fromSeat, ['toSeat' => $toSeat, 'cardKey' => $cardKey]);
    }

    /**
     * Applies (+1 on enter, -1 on leave) Gene Pool effects for 1st Edition Gene Pool traits.
     *
     * @param array<string, mixed> $state
     */
    private function applyTraitGenePoolModifier(array &$state, int $seat, string $cardKey, int $sign): void
    {
        if ($cardKey === 'trait-super-spreader') {
            for ($s = 0; $s < $state['playerCount']; $s++) {
                $this->adjustGenePool($state, $s, -1 * $sign);
            }
            return;
        }
        $delta = match ($cardKey) {
            'trait-brute-strength' => -1,
            'trait-camouflage',
            'trait-dreamer',
            'trait-fecundity',
            'trait-just',
            'trait-mitochondrion',
            'trait-saliva',
            'trait-teeth' => 1,
            'trait-warm-blood' => 2,
            default => 0,
        };
        if ($delta !== 0) {
            $this->adjustGenePool($state, $seat, $delta * $sign);
        }
    }

    /** @param array<string, mixed> $state */
    private function adjustGenePool(array &$state, int $seat, int $delta): void
    {
        $cur = (int) $state['players'][$seat]['genePool'];
        $state['players'][$seat]['genePool'] = max(self::MIN_GENE_POOL, min(self::MAX_GENE_POOL, $cur + $delta));
    }

    /**
     * Draws up to `$count` cards, reshuffling discardPile if traitDeck runs dry.
     *
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     * @return list<string>
     */
    private function drawCards(array &$state, int $seat, int $count, array &$events): array
    {
        $drawn = [];
        for ($i = 0; $i < $count; $i++) {
            if ($state['traitDeck'] === []) {
                if ($state['discardPile'] !== []) {
                    $state['traitDeck'] = $this->shuffleDeterministic($state['discardPile'], $state['rngState']);
                    $state['discardPile'] = [];
                    $this->emit($state, $events, 'deck_reshuffled', null, []);
                } else {
                    $state['deckExhausted'] = true;
                    break;
                }
            }
            $card = (string) array_shift($state['traitDeck']);
            $state['players'][$seat]['hand'][] = $card;
            $drawn[] = $card;
        }
        return $drawn;
    }

    /** @param array<string, mixed> $state */
    private function removeCardFromHand(array &$state, int $seat, string $cardKey): void
    {
        $idx = array_search($cardKey, $state['players'][$seat]['hand'], true);
        if ($idx !== false) {
            array_splice($state['players'][$seat]['hand'], (int) $idx, 1);
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    private function discardEntireHand(array &$state, int $seat, array &$events): void
    {
        $n = count($state['players'][$seat]['hand']);
        foreach ($state['players'][$seat]['hand'] as $k) {
            $state['discardPile'][] = $k;
        }
        $state['players'][$seat]['hand'] = [];
        if ($n > 0) {
            $this->emit($state, $events, 'hand_discarded', $seat, ['count' => $n]);
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    private function discardRandomFromHand(array &$state, int $seat, int $count, array &$events): void
    {
        $discarded = 0;
        for ($i = 0; $i < $count; $i++) {
            $n = count($state['players'][$seat]['hand']);
            if ($n === 0) {
                break;
            }
            $idx = $this->nextRand($state, $n);
            $card = $state['players'][$seat]['hand'][$idx];
            array_splice($state['players'][$seat]['hand'], $idx, 1);
            $state['discardPile'][] = $card;
            $discarded++;
        }
        if ($discarded > 0) {
            $this->emit($state, $events, 'random_cards_discarded', $seat, ['count' => $discarded]);
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    private function stealRandomFromHand(array &$state, int $toSeat, int $fromSeat, int $count, array &$events): void
    {
        $stolen = 0;
        for ($i = 0; $i < $count; $i++) {
            $n = count($state['players'][$fromSeat]['hand']);
            if ($n === 0) {
                break;
            }
            $idx = $this->nextRand($state, $n);
            $card = $state['players'][$fromSeat]['hand'][$idx];
            array_splice($state['players'][$fromSeat]['hand'], $idx, 1);
            $state['players'][$toSeat]['hand'][] = $card;
            $stolen++;
        }
        if ($stolen > 0) {
            $this->emit($state, $events, 'hand_cards_stolen', $toSeat, ['fromSeat' => $fromSeat, 'count' => $stolen]);
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    private function swapHands(array &$state, int $seatA, int $seatB, array &$events): void
    {
        $tmp = $state['players'][$seatA]['hand'];
        $state['players'][$seatA]['hand'] = $state['players'][$seatB]['hand'];
        $state['players'][$seatB]['hand'] = $tmp;
        $this->emit($state, $events, 'hands_swapped', $seatA, ['targetSeat' => $seatB]);
    }

    // -------------------------------------------------------------------------
    // Query & Utility Helpers
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function freshTurnState(): array
    {
        return [
            'traitsRemaining' => 1,
            'skipStabilize' => false,
            'mustPlayColor' => null,
            'mustPlayEffectless' => false,
            'extraPlayOptional' => false,
            'enlightenmentDone' => false,
            'playedTraitCountThisTurn' => 0,
        ];
    }

    /** @param array<string, mixed> $state */
    private function pushEffect(array &$state, array $step): void
    {
        $state['effectQueue'][] = $step;
    }

    /** @param array<string, mixed> $state */
    private function unshiftEffect(array &$state, array $step): void
    {
        array_unshift($state['effectQueue'], $step);
    }

    /** @param array<string, mixed> $state */
    private function openPrompt(array &$state, array $prompt): void
    {
        $state['phase'] = 'prompt';
        $state['pendingPrompt'] = $prompt;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     * @param array<string, mixed> $payload
     */
    private function emit(array &$state, array &$events, string $type, ?int $actorSeat, array $payload): void
    {
        $state['seq'] = (int) ($state['seq'] ?? 0) + 1;
        $events[] = [
            'seq' => $state['seq'],
            'eventType' => $type,
            'actorSeat' => $actorSeat,
            'payload' => $payload,
        ];
    }

    /**
     * @param list<string> $pile
     * @param array<string, array<string, mixed>> $catalog
     */
    private function countDominants(array $pile, array $catalog): int
    {
        $n = 0;
        foreach ($pile as $k) {
            if (in_array('dominant', (array) ($catalog[$k]['subtypes'] ?? []), true)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * @param list<string> $pile
     * @param array<string, array<string, mixed>> $catalog
     */
    private function countColorInPile(array $pile, string $color, array $catalog): int
    {
        $n = 0;
        foreach ($pile as $k) {
            if (in_array($color, (array) ($catalog[$k]['colors'] ?? ['colorless']), true)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Returns non-dominant traits in `$pile` matching optional filters.
     *
     * @param list<string> $pile
     * @param array<string, array<string, mixed>> $catalog
     * @return list<string>
     */
    private function findRemovableTraits(
        array $pile,
        array $catalog,
        ?string $colorFilter = null,
        bool $positiveOnly = false,
        ?int $minFaceValue = null,
        ?int $exactFaceValue = null,
    ): array {
        $out = [];
        foreach ($pile as $k) {
            $def = $catalog[$k] ?? [];
            $subs = (array) ($def['subtypes'] ?? []);
            if (in_array('dominant', $subs, true)) {
                continue;
            }
            $cols = (array) ($def['colors'] ?? ['colorless']);
            if ($colorFilter !== null && !in_array($colorFilter, $cols, true)) {
                continue;
            }
            $pts = $def['points'] ?? 0;
            $ptsInt = is_int($pts) ? $pts : 0;
            if ($positiveOnly && $ptsInt <= 0) {
                continue;
            }
            if ($minFaceValue !== null && (!is_int($pts) || $pts < $minFaceValue)) {
                continue;
            }
            if ($exactFaceValue !== null && (!is_int($pts) || $pts !== $exactFaceValue)) {
                continue;
            }
            $out[] = (string) $k;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @return list<array<string, mixed>>
     */
    private function collectOpponentTraitTargets(
        array $state,
        int $actorSeat,
        array $catalog,
        ?string $colorFilter = null,
        ?int $exactFaceValue = null,
    ): array {
        $targets = [];
        foreach ($this->opponentSeats($state, $actorSeat) as $opp) {
            foreach ($this->findRemovableTraits($state['players'][$opp]['traitPile'], $catalog, $colorFilter, false, null, $exactFaceValue) as $k) {
                $targets[] = ['id' => $opp . ':' . $k, 'seat' => $opp, 'cardKey' => $k];
            }
        }
        return $targets;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @return list<array<string, mixed>>
     */
    private function collectAllRemovableTraitTargets(array $state, array $catalog): array
    {
        $targets = [];
        for ($s = 0; $s < $state['playerCount']; $s++) {
            foreach ($this->findRemovableTraits($state['players'][$s]['traitPile'], $catalog) as $k) {
                $targets[] = ['id' => $s . ':' . $k, 'seat' => $s, 'cardKey' => $k];
            }
        }
        return $targets;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @return list<string>
     */
    private function traitBaseColors(string $cardKey, array $catalog): array
    {
        $cols = (array) ($catalog[$cardKey]['colors'] ?? ['colorless']);
        return array_values(array_intersect($cols, self::BASE_COLORS));
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     */
    private function matchesSwapColorRule(string $keyA, string $keyB, string $colorRule, array $catalog): bool
    {
        if ($colorRule === 'any') {
            return true;
        }
        $colsA = $this->traitBaseColors($keyA, $catalog);
        $colsB = $this->traitBaseColors($keyB, $catalog);
        if ($colsA === [] || $colsB === []) {
            // Colorless is not a color (cannot match "same color" or "different colors")
            return false;
        }
        if ($colorRule === 'same') {
            return array_intersect($colsA, $colsB) !== [];
        }
        if ($colorRule === 'different') {
            return array_intersect($colsA, $colsB) === [];
        }
        return true;
    }

    /**
     * @param list<array<string, mixed>> $targets
     * @param array<string, array<string, mixed>> $catalog
     */
    private function hasValidSwapPair(array $targets, string $colorRule, array $catalog): bool
    {
        $n = count($targets);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ((int) $targets[$i]['seat'] === (int) $targets[$j]['seat']) {
                    continue;
                }
                if ($this->matchesSwapColorRule((string) $targets[$i]['cardKey'], (string) $targets[$j]['cardKey'], $colorRule, $catalog)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<int>
     */
    private function opponentSeats(array $state, int $actorSeat): array
    {
        $seats = [];
        for ($offset = 1; $offset < $state['playerCount']; $offset++) {
            $seats[] = ($actorSeat + $offset) % (int) $state['playerCount'];
        }
        return $seats;
    }

    /** @return list<int> */
    private function clockwiseOrder(int $firstSeat, int $count): array
    {
        $order = [];
        for ($i = 0; $i < $count; $i++) {
            $order[] = ($firstSeat + $i) % $count;
        }
        return $order;
    }

    /**
     * @param list<string> $keys
     * @return list<array{id: string, cardKey: string}>
     */
    private function handCardOptions(array $keys): array
    {
        return array_values(array_map(
            static fn(string $k): array => ['id' => $k, 'cardKey' => $k],
            $keys
        ));
    }

    /**
     * @param list<string> $keys
     * @return list<array{id: string, cardKey: string}>
     */
    private function indexedCardOptions(array $keys): array
    {
        $out = [];
        foreach ($keys as $i => $k) {
            $out[] = ['id' => (string) $i, 'cardKey' => $k];
        }
        return $out;
    }

    /**
     * @param list<string> $colors
     * @return list<array{id: string, labelDe: string, labelEn: string}>
     */
    private function colorOptions(array $colors): array
    {
        $labels = [
            'blue' => ['Blau', 'Blue'],
            'green' => ['Grün', 'Green'],
            'red' => ['Rot', 'Red'],
            'purple' => ['Violett', 'Purple'],
            'colorless' => ['Farblos', 'Colorless'],
        ];
        return array_values(array_map(
            static fn(string $c): array => [
                'id' => $c,
                'labelDe' => $labels[$c][0] ?? $c,
                'labelEn' => $labels[$c][1] ?? $c,
            ],
            $colors
        ));
    }

    /**
     * @param array<string, mixed> $state
     * @param list<int> $seats
     * @return list<array{id: string, seat: int, userId: string}>
     */
    private function seatOptions(array $state, array $seats): array
    {
        return array_values(array_map(
            static fn(int $s): array => [
                'id' => (string) $s,
                'seat' => $s,
                'userId' => (string) ($state['players'][$s]['userId'] ?? ''),
            ],
            $seats
        ));
    }

    /** @return list<string> */
    private function normalizeStringList(mixed $selection): array
    {
        if (is_string($selection) && $selection !== '') {
            return [$selection];
        }
        if (is_array($selection)) {
            return array_values(array_map('strval', array_filter($selection, static fn(mixed $v): bool => is_scalar($v))));
        }
        return [];
    }

    /** @return array{0: int, 1: string} */
    private function parseSeatCard(mixed $selection): array
    {
        $raw = is_array($selection) ? (string) ($selection[0] ?? '') : (string) $selection;
        $parts = explode(':', $raw, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0]) || $parts[1] === '') {
            throw new InvalidArgumentException('invalid_target_selection');
        }
        return [(int) $parts[0], $parts[1]];
    }

    /**
     * Deterministic LCG shuffle so unit tests with a fixed seed are 100% reproducible.
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    private function shuffleDeterministic(array $items, int &$rngState): array
    {
        $list = array_values($items);
        $n = count($list);
        for ($i = $n - 1; $i > 0; $i--) {
            $rngState = ($rngState * 1103515245 + 12345) & 0x7FFFFFFF;
            $j = $rngState % ($i + 1);
            $tmp = $list[$i];
            $list[$i] = $list[$j];
            $list[$j] = $tmp;
        }
        return $list;
    }

    /** @param array<string, mixed> $state */
    private function nextRand(array &$state, int $bound): int
    {
        $rng = (int) ($state['rngState'] ?? 1);
        $rng = ($rng * 1103515245 + 12345) & 0x7FFFFFFF;
        $state['rngState'] = $rng;
        return $bound > 0 ? ($rng % $bound) : 0;
    }
}
