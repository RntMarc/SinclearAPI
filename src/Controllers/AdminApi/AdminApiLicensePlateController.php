<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers\AdminApi;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\LicensePlateAdminService;

final readonly class AdminApiLicensePlateController
{
    use AdminApiConcern;

    public function __construct(
        private LicensePlateAdminService $service,
        private AdminAuditService $auditService,
    ) {}

    public function listCountries(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        return ResponseFactory::json(['data' => $this->service->listCountries()], 200, $response);
    }

    public function createCountry(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $country = $this->service->createCountry($this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'create', 'license_plate_country', (string) $country['code'], $request);
        return ResponseFactory::json(['data' => $country], 201, $response);
    }

    /** @param array<string, string> $args */
    public function updateCountry(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        try {
            $country = $this->service->updateCountry($args['code'], $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'update', 'license_plate_country', strtoupper($args['code']), $request);
        return ResponseFactory::json(['data' => $country], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteCountry(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->service->deleteCountry($args['code'])) {
            return ResponseFactory::json(['error' => 'country_not_found'], 404, $response);
        }
        $this->auditService->record($user, 'delete', 'license_plate_country', strtoupper($args['code']), $request);
        return ResponseFactory::noContent($response);
    }

    public function listCatalog(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $q = $request->getQueryParams();
        $result = $this->service->listCatalog(
            is_string($q['country'] ?? null) ? $q['country'] : null,
            is_string($q['subdivision'] ?? null) ? $q['subdivision'] : null,
            is_string($q['category'] ?? null) ? $q['category'] : null,
            is_string($q['search'] ?? null) ? $q['search'] : null,
            max(1, (int) ($q['page'] ?? 1)),
            max(1, min(200, (int) ($q['limit'] ?? 50))),
        );
        return ResponseFactory::json($result, 200, $response);
    }

    public function createPlate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $plate = $this->service->createPlate($this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'create', 'license_plate_catalog', (string) $plate['id'], $request);
        return ResponseFactory::json(['data' => $plate], 201, $response);
    }

    /** @param array<string, string> $args */
    public function updatePlate(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        try {
            $plate = $this->service->updatePlate($args['id'], $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'update', 'license_plate_catalog', $args['id'], $request);
        return ResponseFactory::json(['data' => $plate], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deletePlate(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->service->deletePlate($args['id'])) {
            return ResponseFactory::json(['error' => 'plate_not_found'], 404, $response);
        }
        $this->auditService->record($user, 'delete', 'license_plate_catalog', $args['id'], $request);
        return ResponseFactory::noContent($response);
    }

    /** @param array<string, string> $args */
    public function deleteCatch(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->service->deleteCatch($args['catchId'])) {
            return ResponseFactory::json(['error' => 'catch_not_found'], 404, $response);
        }
        $this->auditService->record($user, 'delete', 'license_plate_entry', $args['catchId'], $request);
        return ResponseFactory::noContent($response);
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'country_not_found', 'plate_not_found', 'catch_not_found' => 404,
            'country_code_taken', 'plate_code_taken' => 409,
            'invalid_country_code',
            'invalid_country_name',
            'invalid_plate_code',
            'invalid_region_name',
            'invalid_subdivision',
            'invalid_category',
            'invalid_is_active',
            'invalid_sort_order',
            'no_fields_to_update' => 400,
            default => 500,
        };
        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
