<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use GuzzleHttp\Client;
use JsonException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\Settings;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Prueft das offizielle Mojang-Version-Manifest (Java Edition) auf ein neues
 * Release und informiert den Admin per E-Mail.
 *
 * Es werden keine Daten heruntergeladen oder veraendert; die eigentliche
 * Aktualisierung der gebuendelten Assets erfolgt in SinclearApp ueber
 * `python3 tool/minecraft_advancements.py --update`.
 */
final readonly class MinecraftReleaseWatcher
{
    private const string DEFAULT_MANIFEST_URL = 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json';
    private const string USER_AGENT = 'SinclearBeyondAPI/2.0 (https://sinclear.app)';
    private const int HTTP_TIMEOUT = 15;

    private Client $httpClient;
    private string $manifestUrl;

    public function __construct(
        private Settings $settings,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        private string $stateFile = __DIR__ . '/../../../var/cache/minecraft-release.json',
        ?Client $httpClient = null,
    ) {
        $manifestUrl = trim((string) ($settings->minecraft['version_manifest_url'] ?? ''));
        $this->manifestUrl = $manifestUrl !== '' ? $manifestUrl : self::DEFAULT_MANIFEST_URL;
        $this->httpClient = $httpClient ?? new Client([
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * @return array{status: string, version?: string, releaseTime?: string|null}
     */
    public function checkAndNotify(): array
    {
        try {
            $release = $this->fetchLatestRelease();
        } catch (Throwable $e) {
            $this->logger->warning('Minecraft release check failed', [
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'fetch_failed'];
        }

        $version = $release['version'];
        $releaseTime = $release['releaseTime'];
        $state = $this->readState();

        if ($state === null || !isset($state['notifiedVersion']) || !is_string($state['notifiedVersion']) || $state['notifiedVersion'] === '') {
            $this->writeState([
                'notifiedVersion' => $version,
                'checkedAt' => self::now(),
            ]);
            $this->logger->info('Minecraft release watcher initialized', [
                'version' => $version,
            ]);

            return [
                'status' => 'initialized',
                'version' => $version,
                'releaseTime' => $releaseTime,
            ];
        }

        if ($state['notifiedVersion'] === $version) {
            $state['checkedAt'] = self::now();
            $this->writeState($state);

            return [
                'status' => 'unchanged',
                'version' => $version,
                'releaseTime' => $releaseTime,
            ];
        }

        $adminEmail = trim((string) ($this->settings->smtp['admin_email'] ?? ''));
        if ($adminEmail === '') {
            $this->logger->warning('Minecraft release notification skipped: SMTP_ADMIN_EMAIL is empty', [
                'version' => $version,
            ]);

            return [
                'status' => 'no_admin_email',
                'version' => $version,
                'releaseTime' => $releaseTime,
            ];
        }

        $fromAddress = trim((string) ($this->settings->smtp['from'] ?? 'noreply@sinclear.app'));
        if ($fromAddress === '') {
            $fromAddress = 'noreply@sinclear.app';
        }

        try {
            $this->mailer->send(
                (new Email())
                    ->from($fromAddress)
                    ->to($adminEmail)
                    ->subject("Neue Minecraft-Java-Version {$version} verfügbar")
                    ->text($this->buildText($version, $releaseTime))
                    ->html($this->buildHtml($version, $releaseTime)),
            );
        } catch (Throwable $e) {
            $this->logger->error('Minecraft release notification failed', [
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'mail_failed',
                'version' => $version,
                'releaseTime' => $releaseTime,
            ];
        }

        $this->writeState([
            'notifiedVersion' => $version,
            'checkedAt' => self::now(),
            'lastNotifiedAt' => self::now(),
        ]);
        $this->logger->info('Minecraft release notification sent', [
            'version' => $version,
        ]);

        return [
            'status' => 'notified',
            'version' => $version,
            'releaseTime' => $releaseTime,
        ];
    }

    /**
     * @return array{version: string, releaseTime: string|null}
     */
    private function fetchLatestRelease(): array
    {
        $response = $this->httpClient->get($this->manifestUrl);
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('manifest_not_an_object');
        }

        $latest = $data['latest'] ?? null;
        $version = is_array($latest) ? ($latest['release'] ?? null) : null;
        if (!is_string($version) || trim($version) === '') {
            throw new \RuntimeException('manifest_without_release');
        }

        $releaseTime = null;
        $versions = $data['versions'] ?? null;
        if (is_array($versions)) {
            foreach ($versions as $entry) {
                if (is_array($entry) && ($entry['id'] ?? null) === $version) {
                    if (is_string($entry['releaseTime'] ?? null)) {
                        $releaseTime = $entry['releaseTime'];
                    }
                    break;
                }
            }
        }

        return ['version' => $version, 'releaseTime' => $releaseTime];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readState(): ?array
    {
        if (!is_file($this->stateFile)) {
            return null;
        }
        try {
            $raw = file_get_contents($this->stateFile);
            if ($raw === false || trim($raw) === '') {
                return null;
            }
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('Minecraft release state directory could not be created', [
                'stateFile' => $this->stateFile,
            ]);
            return;
        }
        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($this->stateFile, $encoded . "\n") === false) {
            $this->logger->error('Minecraft release state could not be written', [
                'stateFile' => $this->stateFile,
            ]);
        }
    }

    private function buildText(string $version, ?string $releaseTime): string
    {
        $released = $releaseTime !== null ? "Releasedatum: {$releaseTime}\n\n" : '';

        return "Auf Mojang wurde eine neue Minecraft-Java-Version veröffentlicht: {$version}\n\n"
            . $released
            . "Bitte aktualisiere die Advancement-Texte und Icon-Atlanten in SinclearApp:\n\n"
            . "  python3 tool/minecraft_advancements.py --update\n"
            . "  python3 tool/minecraft_assets.py --build --upload\n\n"
            . "Das Deploy-Script kann beide Updates vor dem Build ebenfalls ausführen; "
            . "für Advancement-Texte ist ein App-Release nötig, Icon-Atlanten greifen direkt.\n";
    }

    private function buildHtml(string $version, ?string $releaseTime): string
    {
        $escapedVersion = htmlspecialchars($version, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $released = $releaseTime !== null
            ? '<p><strong>Releasedatum:</strong> '
                . htmlspecialchars($releaseTime, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p>'
            : '';

        return '<p>Auf Mojang wurde eine neue Minecraft-Java-Version veröffentlicht: '
            . "<strong>{$escapedVersion}</strong></p>"
            . $released
            . '<p>Bitte aktualisiere die Advancement-Texte und Icon-Atlanten in SinclearApp:</p>'
            . "<pre>python3 tool/minecraft_advancements.py --update\n"
            . 'python3 tool/minecraft_assets.py --build --upload</pre>'
            . '<p>Das Deploy-Script kann beide Updates vor dem Build ebenfalls ausführen; '
            . 'für Advancement-Texte ist ein App-Release nötig, Icon-Atlanten greifen direkt.</p>';
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
