<?php

namespace Sinclear\Api\Repository;

use DateTimeImmutable;
use PDO;
use Ramsey\Uuid\Uuid;
use Sinclear\Api\Support\DateTimeValue;

final readonly class TravelTripRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM TravelTrip WHERE id = ?');
        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Wie findById, sperrt die Zeile aber bis zum Transaktionsende
     * (`SELECT ... FOR UPDATE`). Serialisiert konkurrierende Aktivierungen
     * derselben Reise. Nur innerhalb einer laufenden Transaktion sinnvoll.
     */
    public function findByIdForUpdate(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM TravelTrip WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM TravelTrip ORDER BY COALESCE(startAt, TIMESTAMP(startDate)) DESC, id ASC'
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countAll(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM TravelTrip');
        return (int) $stmt->fetchColumn();
    }

    public function findByParticipant(string $userId, int $page, int $limit): array
    {
        $params = [$userId];

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT t.id)
             FROM TravelTrip t
             JOIN TravelRelation r ON r.tripid = t.id
             WHERE r.userid = ?'
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $dataStmt = $this->pdo->prepare(
            'SELECT DISTINCT t.*
             FROM TravelTrip t
             JOIN TravelRelation r ON r.tripid = t.id
             WHERE r.userid = ?
             ORDER BY COALESCE(t.startAt, TIMESTAMP(t.startDate)) DESC, t.id ASC
             LIMIT ? OFFSET ?'
        );
        $dataStmt->execute([...$params, $limit, $offset]);
        $trips = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'data' => $trips,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    /**
     * Planungsreisen des Nutzers: Reisen im Zustand 'planning', bei denen der
     * Nutzer als aktives Planungsmitglied (status != 'inactive') eingetragen
     * ist. Bewusst getrennt von findByParticipant (TravelRelation).
     */
    public function findPlanningByParticipant(string $userId, int $page, int $limit): array
    {
        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT t.id)
             FROM TravelTrip t
             JOIN TravelPlanMember m ON m.tripId = t.id
             WHERE m.userId = ? AND m.status <> 'inactive' AND t.state = 'planning'"
        );
        $countStmt->execute([$userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $dataStmt = $this->pdo->prepare(
            "SELECT DISTINCT t.*
             FROM TravelTrip t
             JOIN TravelPlanMember m ON m.tripId = t.id
             WHERE m.userId = ? AND m.status <> 'inactive' AND t.state = 'planning'
             ORDER BY t.name ASC, t.id ASC
             LIMIT ? OFFSET ?"
        );
        $dataStmt->execute([$userId, $limit, $offset]);

        return [
            'data' => $dataStmt->fetchAll(PDO::FETCH_ASSOC),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function create(array $data): string
    {
        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            'INSERT INTO TravelTrip (id, name, description, allDay, timezone, startAt, endAt, startDate, endDate, hastickets, ticket, ticketUrl, forumId, state)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $data['name'],
            $data['description'] ?? null,
            (int) ($data['allDay'] ?? 1),
            DateTimeValue::normalizeTimeZone($data['timezone'] ?? null),
            self::instant($data['startAt'] ?? null),
            self::instant($data['endAt'] ?? null),
            self::date($data['startDate'] ?? null),
            self::date($data['endDate'] ?? null),
            $data['hastickets'] ?? '0',
            $data['ticket'] ?? null,
            $data['ticketUrl'] ?? null,
            $data['forumId'] ?? null,
            self::normalizeState($data['state'] ?? null),
        ]);
        return $id;
    }

    /**
     * Setzt den Reisezustand. Bewusst ein eigener, dedizierter Schreibpfad:
     * der Zustand darf nicht ueber einen beliebigen Reise-PATCH geaendert
     * werden (siehe `update()`, das `state` nicht kennt).
     */
    public function setState(string $id, string $state): void
    {
        $stmt = $this->pdo->prepare('UPDATE TravelTrip SET state = ? WHERE id = ?');
        $stmt->execute([self::normalizeState($state), $id]);
    }

    public function update(string $id, array $data): void
    {
        $sets = [];
        $values = [];

        foreach (['name', 'description', 'allDay', 'timezone', 'startAt', 'endAt', 'startDate', 'endDate', 'hastickets', 'ticket', 'ticketUrl', 'forumId'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $sets[] = "`$field` = ?";
            $values[] = match ($field) {
                'allDay' => (int) $data[$field],
                'timezone' => DateTimeValue::normalizeTimeZone($data[$field]),
                'startAt', 'endAt' => self::instant($data[$field]),
                'startDate', 'endDate' => self::date($data[$field]),
                default => $data[$field],
            };
        }

        if ($sets === []) {
            return;
        }

        $values[] = $id;
        $sql = 'UPDATE TravelTrip SET ' . implode(', ', $sets) . ' WHERE id = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
    }

    public function delete(string $id): void
    {
        $this->pdo->beginTransaction();
        try {
            // Explizite Bereinigung verknüpfter Story-Erinnerungen vor dem Löschen
            // der Reise; fk_story_trip (ON DELETE CASCADE) und fk_dm_reply_to_story
            // (ON DELETE SET NULL) dienen als Sicherheitsnetz.
            $this->pdo->prepare(
                'UPDATE DirectMessage
                 SET replyToStoryId = NULL
                 WHERE replyToStoryId IN (SELECT id FROM Story WHERE tripId = ?)'
            )->execute([$id]);

            $this->pdo->prepare('DELETE FROM Story WHERE tripId = ?')->execute([$id]);

            $this->pdo->prepare('DELETE FROM TravelTrip WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Alle aktiven Reisen eines Nutzers (über TravelRelation).
     * Die Zeitfenster-Filterung (± 1 Tag in der Reise-Zeitzone) erfolgt in
     * TripMemoryService, damit Sommer-/Winterzeit exakt behandelt wird.
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveByParticipant(string $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT t.*
             FROM TravelTrip t
             JOIN TravelRelation r ON r.tripid = t.id
             WHERE r.userid = ? AND t.state = 'active'
             ORDER BY COALESCE(t.startAt, TIMESTAMP(t.startDate)) DESC, t.id ASC"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByForumId(string $forumId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM TravelTrip WHERE forumId = ? LIMIT 1');
        $stmt->execute([$forumId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Alle Reisen des Nutzers (ueber TravelRelation), die den Zeitraum
     * ueberlappen. Der Zeitraum ist in zivilen Tagen der Zone
     * `$rangeTimezone` definiert.
     *
     * @return list<array<string, mixed>>
     */
    public function findByParticipantInRange(string $userId, string $start, string $end, string $rangeTimezone, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT t.*
             FROM TravelTrip t
             JOIN TravelRelation r ON r.tripid = t.id
             WHERE r.userid = ?
               AND (
                 (t.allDay = 0 AND t.endAt >= ?)
                 OR (t.allDay = 1 AND t.endDate >= ?)
               )
               AND (
                 (t.allDay = 0 AND t.startAt < ?)
                 OR (t.allDay = 1 AND t.startDate <= ?)
               )
             ORDER BY COALESCE(t.startAt, TIMESTAMP(t.startDate)) ASC, t.id ASC
             LIMIT ?'
        );
        $stmt->execute([
            $userId,
            DateTimeValue::civilDayStartUtc($start, $rangeTimezone),
            DateTimeValue::formatDate(DateTimeValue::parseDate($start)),
            DateTimeValue::civilDayEndUtcExclusive($end, $rangeTimezone),
            DateTimeValue::formatDate(DateTimeValue::parseDate($end)),
            $limit,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function instant(DateTimeImmutable|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return DateTimeValue::toDatabase($value);
        }

        try {
            return DateTimeValue::toDatabase(DateTimeValue::parseInstant($value));
        } catch (\InvalidArgumentException) {
            $instant = DateTimeValue::fromDatabase($value);
            if ($instant === null) {
                throw new \InvalidArgumentException('Invalid datetime');
            }

            return DateTimeValue::toDatabase($instant);
        }
    }

    private static function date(DateTimeImmutable|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return DateTimeValue::formatDate(
            $value instanceof DateTimeImmutable ? $value : DateTimeValue::parseDate($value),
        );
    }

    private static function normalizeState(?string $state): string
    {
        return in_array($state, ['planning', 'active', 'cancelled'], true) ? $state : 'active';
    }
}
