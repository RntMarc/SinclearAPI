<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use Sinclear\Api\Repository\ChatConversationRepository;
use Sinclear\Api\Repository\ChatParticipantRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\GameAccountRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\Centrifugo\CentrifugoTokenService;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Services\Games\Minecraft\MinecraftIntegration;
use Sinclear\Api\Services\Games\Minecraft\MinecraftProfileResolver;
use Sinclear\Api\Services\RateLimiter;
use Sinclear\Api\Services\UserPreferenceService;

/**
 * DM-Bridge fuer das Minecraft-Server-Plugin (BeyondMC).
 *
 * Das Plugin ist ein normaler Centrifugo-Client des jeweiligen Beyond-Nutzers.
 * Diese Klasse liefert nur den Bootstrap (kurzlebiger Connection-JWT +
 * bestehende 1:1-Konversationen mit Ungelesen-Stand) und synchronisiert den
 * Lesestand ueber den vorhandenen DirectMessageService.
 *
 * Es werden ausschliesslich bestehende 1:1-Konversationen (type = 'direct')
 * eines verknuepften Minecraft-Accounts (GameAccount game = 'minecraft',
 * accountId = Spieler-UUID) zurueckgegeben. Gruppenchats und neue
 * Konversationen sind nicht Teil der Bridge.
 */
final readonly class MinecraftChatService
{
    private const int MAX_CONVERSATIONS = 100;
    private const int UNREAD_MESSAGES_PER_CONVERSATION = 5;

    public function __construct(
        private GameAccountRepository $gameAccountRepo,
        private UserRepository $userRepo,
        private UserPreferenceService $preferenceService,
        private CentrifugoTokenService $tokenService,
        private ChatConversationRepository $conversationRepo,
        private ChatParticipantRepository $participantRepo,
        private DirectMessageRepository $messageRepo,
        private DirectMessageService $messageService,
        private RateLimiter $rateLimiter,
        private bool $centrifugoAvailable,
        private string $centrifugoWsUrl,
        private int $tokenTtl,
        private int $sessionRateLimitPerMinute,
    ) {}

    /**
     * Bootstrap fuer einen Spieler: Connection-JWT und bestehende DMs.
     *
     * @return array{
     *     token: string,
     *     url: string,
     *     expiresAt: string,
     *     userId: string,
     *     displayName: string,
     *     conversations: list<array<string, mixed>>
     * }
     */
    public function session(string $playerUuid): array
    {
        $uuid = $this->normalizeUuid($playerUuid);

        if (!$this->rateLimiter->isAllowed(
            'minecraft_chat_session:' . $uuid,
            $this->sessionRateLimitPerMinute,
            60,
        )) {
            throw new \RuntimeException('rate_limit_exceeded');
        }

        $userId = $this->requireLinkedUserId($uuid);

        if (!$this->preferenceService->isMinecraftChatEnabled($userId)) {
            throw new \RuntimeException('chat_disabled');
        }

        if (!$this->centrifugoAvailable) {
            throw new \RuntimeException('centrifugo_unavailable');
        }

        $user = $this->userRepo->findById($userId);
        $token = $this->tokenService->generateConnectionToken(
            $userId,
            $this->tokenTtl,
            ['source' => 'minecraft'],
            ['source' => 'minecraft'],
        );

        return [
            'token' => $token,
            'url' => $this->centrifugoWsUrl,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + $this->tokenTtl),
            'userId' => $userId,
            'displayName' => (string) ($user['displayName'] ?? ''),
            'conversations' => $this->loadConversations($userId),
        ];
    }

    /**
     * Konversationsliste neu laden (z. B. fuer /dm inbox oder unbekannte Namen).
     *
     * @return list<array<string, mixed>>
     */
    public function conversations(string $playerUuid): array
    {
        $uuid = $this->normalizeUuid($playerUuid);
        $userId = $this->requireLinkedUserId($uuid);

        if (!$this->preferenceService->isMinecraftChatEnabled($userId)) {
            throw new \RuntimeException('chat_disabled');
        }

        return $this->loadConversations($userId);
    }

    /**
     * Lesestand einer 1:1-Konversation setzen. Nutzt denselben Pfad wie
     * POST /chat/conversations/{id}/read (inkl. Centrifugo-Read-Event).
     */
    public function markRead(string $playerUuid, string $conversationId, int $seq): void
    {
        $uuid = $this->normalizeUuid($playerUuid);
        $userId = $this->requireLinkedUserId($uuid);

        if (!$this->preferenceService->isMinecraftChatEnabled($userId)) {
            throw new \RuntimeException('chat_disabled');
        }

        if ($conversationId === '' || !$this->participantRepo->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('forbidden');
        }

        $conversation = $this->conversationRepo->findById($conversationId);
        if ($conversation === null || ($conversation['type'] ?? '') !== 'direct') {
            throw new \RuntimeException('forbidden');
        }

        $this->messageService->markRead($userId, $conversationId, max(0, $seq));
    }

    private function normalizeUuid(string $playerUuid): string
    {
        $uuid = MinecraftProfileResolver::normalizeUuid(trim($playerUuid));
        if ($uuid === null) {
            throw new \RuntimeException('invalid_uuid');
        }
        return $uuid;
    }

    private function requireLinkedUserId(string $uuid): string
    {
        $account = $this->gameAccountRepo->findByGameAndAccountId(MinecraftIntegration::SLUG, $uuid);
        if ($account === null) {
            throw new \RuntimeException('not_linked');
        }
        return (string) $account['userId'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadConversations(string $userId): array
    {
        $rows = $this->conversationRepo->listForUser($userId, self::MAX_CONVERSATIONS, 0);

        $conversations = [];
        foreach ($rows as $row) {
            if (($row['type'] ?? '') !== 'direct' || ($row['otherUserId'] ?? null) === null) {
                continue;
            }

            $conversationId = (string) $row['id'];
            $lastReadSeq = (int) ($row['lastReadSeq'] ?? 0);
            $unreadCount = (int) ($row['unreadCount'] ?? 0);

            $unreadMessages = [];
            if ($unreadCount > 0) {
                $unreadMessages = array_map(
                    static fn (array $message): array => [
                        'id' => (string) $message['id'],
                        'seq' => (int) $message['seq'],
                        'senderId' => (string) $message['senderId'],
                        'senderName' => $message['senderName'] !== null ? (string) $message['senderName'] : null,
                        'type' => (string) $message['type'],
                        'content' => (string) $message['content'],
                        'createdAt' => self::stripFractionalSeconds((string) $message['createdAt']),
                    ],
                    $this->messageRepo->findUnreadForParticipant(
                        $conversationId,
                        $userId,
                        $lastReadSeq,
                        self::UNREAD_MESSAGES_PER_CONVERSATION,
                    ),
                );
            }

            $conversations[] = [
                'id' => $conversationId,
                'otherUser' => [
                    'id' => (string) $row['otherUserId'],
                    'displayName' => $row['otherUserDisplayName'] !== null
                        ? (string) $row['otherUserDisplayName']
                        : null,
                ],
                'unreadCount' => $unreadCount,
                'lastReadSeq' => $lastReadSeq,
                'lastSeq' => (int) ($row['lastSeq'] ?? 0),
                'unreadMessages' => $unreadMessages,
            ];
        }

        return $conversations;
    }

    private static function stripFractionalSeconds(string $datetime): string
    {
        $dot = strpos($datetime, '.');
        return $dot !== false ? substr($datetime, 0, $dot) : $datetime;
    }
}
