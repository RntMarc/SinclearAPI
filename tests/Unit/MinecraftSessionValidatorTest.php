<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Minecraft\MinecraftSessionValidator;
use Sinclear\Api\Services\Minecraft\MinecraftValidationException;

final class MinecraftSessionValidatorTest extends TestCase
{
    private MinecraftSessionValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new MinecraftSessionValidator(maxSessions: 200, maxStatsPerSession: 10000);
    }

    public function testValidPayloadIsNormalized(): void
    {
        $result = $this->validator->validate($this->payload());

        self::assertSame('MedionSMP', $result['serverId']);
        self::assertSame('world', $result['world']);
        self::assertCount(1, $result['sessions']);
        $session = $result['sessions'][0];
        self::assertSame('11111111-1111-1111-1111-111111111111', $session['sessionId']);
        self::assertSame('f6d584ff-9577-472b-9aa2-88b7878eac37', $session['playerUuid']);
        self::assertSame('Notch', $session['playerName']);
        self::assertSame('2026-12-14 18:00:00.000', $session['startedAt']);
        self::assertSame('2026-12-14 19:00:00.000', $session['endedAt']);
        self::assertSame(144000, $session['durationTicks']);
        self::assertSame([
            ['category' => 'minecraft:custom', 'stat' => 'minecraft:play_time', 'value' => 144000],
        ], $session['stats']);
    }

    public function testUnsupportedSchemaVersion(): void
    {
        $payload = $this->payload();
        $payload['schemaVersion'] = 2;

        $this->expectException(MinecraftValidationException::class);
        $this->validator->validate($payload);
    }

    public function testInvalidAndDuplicateSessionId(): void
    {
        $payload = $this->payload();
        $payload['sessions'][0]['sessionId'] = 'bad';
        self::assertSame('invalid_uuid', $this->details($payload)['sessions.0.sessionId']);

        $payload = $this->payload();
        $payload['sessions'][] = $payload['sessions'][0];
        self::assertSame('duplicate_uuid', $this->details($payload)['sessions.1.sessionId']);
    }

    public function testEndedBeforeStartedIsRejected(): void
    {
        $payload = $this->payload();
        $payload['sessions'][0]['endedAt'] = '2026-12-14T17:00:00Z';

        self::assertSame('ended_before_started', $this->details($payload)['sessions.0.endedAt']);
    }

    public function testInvalidDurationAndStats(): void
    {
        $payload = $this->payload();
        $payload['sessions'][0]['durationTicks'] = -1;
        $payload['sessions'][0]['stats']['minecraft:custom']['minecraft:play_time'] = -5;

        $details = $this->details($payload);
        self::assertSame('invalid_duration', $details['sessions.0.durationTicks']);
        self::assertSame('invalid_stat_value', $details['sessions.0.stats']);
    }

    public function testEmptySessionsIsRejected(): void
    {
        $payload = $this->payload();
        $payload['sessions'] = [];

        self::assertSame('too_few_sessions', $this->details($payload)['sessions']);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function details(array $payload): array
    {
        try {
            $this->validator->validate($payload);
        } catch (MinecraftValidationException $e) {
            $map = [];
            foreach ($e->details as $detail) {
                $map[$detail['field']] = $detail['error'];
            }
            return $map;
        }

        self::fail('expected validation exception');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'schemaVersion' => 1,
            'serverId' => 'MedionSMP',
            'world' => 'world',
            'sessions' => [[
                'sessionId' => '11111111-1111-1111-1111-111111111111',
                'playerUuid' => 'f6d584ff9577472b9aa288b7878eac37',
                'playerName' => 'Notch',
                'startedAt' => '2026-12-14T18:00:00Z',
                'endedAt' => '2026-12-14T20:00:00+01:00',
                'durationTicks' => 144000,
                'stats' => [
                    'minecraft:custom' => ['minecraft:play_time' => 144000],
                ],
            ]],
        ];
    }
}
