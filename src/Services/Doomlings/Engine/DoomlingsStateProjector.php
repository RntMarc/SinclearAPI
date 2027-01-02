<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings\Engine;

/**
 * Projects raw server game state into a safe, anti-cheat per-player view.
 *
 * Opponents' hands and the unrevealed age deck are NEVER sent to clients.
 */
final readonly class DoomlingsStateProjector
{
    public function __construct(
        private DoomlingsEngine $engine = new DoomlingsEngine(),
    ) {}

    /**
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, array<string, mixed>> $usersById
     * @return array<string, mixed>
     */
    public function projectForSeat(
        array $state,
        ?int $viewerSeat,
        array $catalog,
        array $usersById = [],
    ): array {
        $playersView = [];
        foreach ($state['players'] as $p) {
            $seat = (int) $p['seatIndex'];
            $uid = (string) ($p['userId'] ?? '');
            $u = $usersById[$uid] ?? null;
            $isViewer = $viewerSeat !== null && $seat === $viewerSeat;

            $domCount = 0;
            foreach ($p['traitPile'] as $k) {
                if (in_array('dominant', (array) ($catalog[$k]['subtypes'] ?? []), true)) {
                    $domCount++;
                }
            }

            $playersView[] = [
                'seatIndex' => $seat,
                'userId' => $uid,
                'username' => is_array($u) ? (string) ($u['username'] ?? $uid) : $uid,
                'displayName' => is_array($u) ? (string) ($u['displayName'] ?? $u['username'] ?? $uid) : $uid,
                'avatarUrl' => is_array($u) ? ($u['avatarUrl'] ?? null) : null,
                'genePool' => (int) $p['genePool'],
                'handCount' => count($p['hand']),
                'hand' => $isViewer ? array_values($p['hand']) : null,
                'traitPile' => array_values($p['traitPile']),
                'dominantCount' => $domCount,
                'denialActive' => !empty($p['denialActive']),
                'faithColorMap' => $p['faithColorMap'] ?? null,
                'sentienceColor' => $p['sentienceColor'] ?? null,
                'viralColor' => $p['viralColor'] ?? null,
                'deusExBonus' => (int) ($p['deusExBonus'] ?? 0),
            ];
        }

        // Only show pending prompt to its owner; other players see who is deciding
        $prompt = $state['pendingPrompt'] ?? null;
        $promptView = null;
        $waitingOnSeat = null;
        if (is_array($prompt)) {
            $waitingOnSeat = (int) $prompt['seatIndex'];
            if ($viewerSeat !== null && $waitingOnSeat === $viewerSeat) {
                $promptView = $prompt;
            }
        }

        // Play-when window visibility
        $pw = $state['playWhenWindow'] ?? null;
        $pwView = null;
        if (is_array($pw)) {
            $entry = $pw['queue'][(int) $pw['currentIdx']] ?? null;
            if (is_array($entry)) {
                $waitingOnSeat = (int) $entry['seat'];
                if ($viewerSeat !== null && $waitingOnSeat === $viewerSeat) {
                    $pwView = [
                        'sourceSeat' => (int) $pw['sourceSeat'],
                        'cardKey' => (string) $pw['cardKey'],
                        'options' => $entry['options'],
                    ];
                }
            }
        }

        if ($waitingOnSeat === null && ($state['phase'] ?? '') === 'player_turn') {
            $waitingOnSeat = (int) $state['activePlayerSeat'];
        }

        $playableCards = [];
        $canSkipUnplayable = false;
        $canDiscardHandDraw3 = false;
        $canSkipOptionalPlay = false;
        $canPlaySelfAwareness = false;

        if ($viewerSeat !== null && isset($state['players'][$viewerSeat])) {
            $viewerHand = $state['players'][$viewerSeat]['hand'];
            if (($state['phase'] ?? '') !== 'finished' && in_array('trait-self-awareness', $viewerHand, true)) {
                $canPlaySelfAwareness = true;
            }
            if (($state['phase'] ?? '') === 'player_turn' && (int) $state['activePlayerSeat'] === $viewerSeat) {
                $playableCards = $this->engine->getPlayableCardKeys($state, $viewerSeat, $catalog);
                $canSkipOptionalPlay = !empty($state['turnState']['extraPlayOptional']);
                if ($playableCards === [] && !$canSkipOptionalPlay) {
                    $canSkipUnplayable = true;
                    $canDiscardHandDraw3 = count($viewerHand) > 0;
                }
            }
        }

        $peekedAge = ($viewerSeat !== null && isset($state['players'][$viewerSeat]))
            ? ($state['players'][$viewerSeat]['peekedAgeKey'] ?? null)
            : null;

        return [
            'phase' => (string) ($state['phase'] ?? 'player_turn'),
            'currentEra' => (int) ($state['currentEra'] ?? 1),
            'currentAgeKey' => (string) ($state['currentAgeKey'] ?? ''),
            'eras' => $state['eras'] ?? [],
            'catastrophesRevealed' => array_values((array) ($state['catastrophesRevealed'] ?? [])),
            'effectiveFinalCatastropheKey' => $state['effectiveFinalCatastropheKey'] ?? null,
            'traitDeckCount' => count((array) ($state['traitDeck'] ?? [])),
            'discardPile' => array_values((array) ($state['discardPile'] ?? [])),
            'discardPileCount' => count((array) ($state['discardPile'] ?? [])),
            'discardTopCardKey' => ($state['discardPile'] ?? []) !== []
                ? $state['discardPile'][count($state['discardPile']) - 1]
                : null,
            'ageDeckRemaining' => count((array) ($state['ageDeck'] ?? [])),
            'firstPlayerSeat' => (int) ($state['firstPlayerSeat'] ?? 0),
            'activePlayerSeat' => (int) ($state['activePlayerSeat'] ?? 0),
            'waitingOnSeat' => $waitingOnSeat,
            'turnOrder' => array_values((array) ($state['turnOrder'] ?? [])),
            'viewerSeat' => $viewerSeat,
            'peekedNextAgeKey' => $peekedAge,
            'playableCardKeys' => $playableCards,
            'canSkipUnplayable' => $canSkipUnplayable,
            'canDiscardHandDraw3' => $canDiscardHandDraw3,
            'canSkipOptionalPlay' => $canSkipOptionalPlay,
            'canPlaySelfAwareness' => $canPlaySelfAwareness,
            'pendingPrompt' => $promptView,
            'playWhenWindow' => $pwView,
            'players' => $playersView,
            'scores' => $state['scores'] ?? null,
            'seq' => (int) ($state['seq'] ?? 0),
        ];
    }
}
