<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers\AdminApi;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\Doomlings\DoomlingsPackService;

/**
 * Admin API endpoints for managing the Doomlings card pack:
 * - Pack status (card count, edition, packHash, cacheGeneration)
 * - ZIP export (manifest.json + cards.json + cards/* + assets/*)
 * - ZIP import (multipart file upload, raw application/zip body, or JSON zipBase64)
 * - Remote client cache invalidation (bumps cacheGeneration for all apps)
 */
final readonly class AdminApiDoomlingsController
{
    use AdminApiConcern;

    public function __construct(
        private DoomlingsPackService $packService,
        private AdminAuditService $auditService,
    ) {}

    public function status(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        return ResponseFactory::json(
            ['data' => $this->packService->getAdminStatus()],
            200,
            $response,
        );
    }

    public function exportPack(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $exported = $this->packService->exportZip();
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 404, $response);
        }

        $bytes = file_get_contents($exported['path']);
        @unlink($exported['path']);
        if ($bytes === false) {
            return ResponseFactory::json(['error' => 'export_read_failed'], 500, $response);
        }

        $this->auditService->record($user, 'export', 'doomlings_pack', 'pack', $request);

        $response->getBody()->write($bytes);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $exported['filename'] . '"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'no-store');
    }

    public function importPack(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $tmpFile = tempnam(sys_get_temp_dir(), 'doomlings_import_');
        if ($tmpFile === false) {
            return ResponseFactory::json(['error' => 'import_temp_failed'], 500, $response);
        }

        try {
            $this->extractUploadedZip($request, $tmpFile);
            $result = $this->packService->importZip($tmpFile, $user->id);
        } catch (InvalidArgumentException $e) {
            @unlink($tmpFile);
            return ResponseFactory::json(['error' => $e->getMessage()], 422, $response);
        } catch (\Throwable $e) {
            @unlink($tmpFile);
            return ResponseFactory::json(['error' => 'import_failed', 'detail' => $e->getMessage()], 500, $response);
        }

        @unlink($tmpFile);
        $this->auditService->record($user, 'import', 'doomlings_pack', 'pack', $request);

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function invalidateCache(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $meta = $this->packService->invalidateClientCaches($user->id);
        $this->auditService->record($user, 'invalidate_cache', 'doomlings_pack', 'cache', $request);

        return ResponseFactory::json(['data' => $meta], 200, $response);
    }

    private function extractUploadedZip(ServerRequestInterface $request, string $destPath): void
    {
        $files = $request->getUploadedFiles();
        $uploaded = $files['file'] ?? $files['pack'] ?? null;
        if ($uploaded instanceof UploadedFileInterface) {
            if ($uploaded->getError() !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('upload_failed');
            }
            $uploaded->moveTo($destPath);
            return;
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/zip') || str_contains($contentType, 'application/octet-stream')) {
            $raw = (string) $request->getBody();
            if ($raw === '') {
                throw new InvalidArgumentException('zip_file_missing');
            }
            file_put_contents($destPath, $raw);
            return;
        }

        $body = $this->parsedBody($request);
        if (is_string($body['zipBase64'] ?? null) && $body['zipBase64'] !== '') {
            $b64 = $body['zipBase64'];
            if (str_contains($b64, ',')) {
                $b64 = explode(',', $b64, 2)[1];
            }
            $decoded = base64_decode($b64, true);
            if ($decoded === false || $decoded === '') {
                throw new InvalidArgumentException('invalid_zip_base64');
            }
            file_put_contents($destPath, $decoded);
            return;
        }

        throw new InvalidArgumentException('zip_file_missing');
    }
}
