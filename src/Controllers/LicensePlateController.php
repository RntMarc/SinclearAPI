<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\LicensePlatePolicy;
use Sinclear\Api\Services\LicensePlateService;

final readonly class LicensePlateController
{
    public function __construct(
        private LicensePlateService $service,
        private LicensePlatePolicy $policy,
    ) {}

    public function listCountries(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->service->listCountries($user->id)], 200, $response);
    }

    public function listCatalog(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $country = is_string($query['country'] ?? null) ? $query['country'] : 'DE';
        $subdivision = is_string($query['subdivision'] ?? null) ? $query['subdivision'] : null;
        $category = is_string($query['category'] ?? null) ? $query['category'] : null;
        $search = is_string($query['search'] ?? null) ? $query['search'] : null;
        $rarity = is_string($query['rarity'] ?? null) ? $query['rarity'] : null;

        try {
            $result = $this->service->listCatalog($user->id, $country, $subdivision, $category, $search, $rarity);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }

    /** @param array<string, string> $args */
    public function getPlate(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $detail = $this->service->getPlateDetail($args['plateId'], $user);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    public function listMyCatches(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $country = is_string($query['country'] ?? null) ? $query['country'] : null;

        return ResponseFactory::json(
            ['data' => $this->service->listMyCatches($user->id, $country)],
            200,
            $response,
        );
    }

    public function createCatch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canCreate($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $created = $this->service->createCatch($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $created], 201, $response);
    }

    /** @param array<string, string> $args */
    public function deleteCatch(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $deleted = $this->service->deleteCatch($args['catchId'], $user);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        if (!$deleted) {
            return ResponseFactory::json(['error' => 'catch_not_found'], 404, $response);
        }

        return ResponseFactory::noContent($response);
    }

    /** @param array<string, string> $args */
    public function getCatchPhoto(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $photo = $this->service->getCatchPhoto($args['catchId']);
        if ($photo === null) {
            return ResponseFactory::json(['error' => 'photo_not_found'], 404, $response);
        }

        return ResponseFactory::json(['data' => $photo], 200, $response)
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable');
    }

    public function map(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $country = is_string($query['country'] ?? null) ? $query['country'] : 'DE';
        $scope = is_string($query['scope'] ?? null) ? $query['scope'] : 'me';
        $userId = is_string($query['userId'] ?? null) ? $query['userId'] : null;

        try {
            $pins = $this->service->getMapPins($user, $country, $scope, $userId);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $pins], 200, $response);
    }

    /** @param array<string, string> $args */
    public function getUserProfile(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $country = is_string($query['country'] ?? null) ? $query['country'] : 'DE';

        try {
            $profile = $this->service->getUserProfile($user, $args['userId'], $country);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $profile], 200, $response);
    }

    public function leaderboard(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $country = is_string($query['country'] ?? null) ? $query['country'] : 'DE';
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));

        try {
            $result = $this->service->leaderboard($country, $page, $limit, $user->id);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }

    public function recognize(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $result = $this->service->recognizePlate($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        } catch (\RuntimeException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 502, $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function getSettings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->service->getSettings($user->id)], 200, $response);
    }

    public function updateSettings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $updated = $this->service->updateSettings($user->id, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $updated], 200, $response);
    }

    private function requireUser(ServerRequestInterface $request): AuthenticatedUser
    {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Missing authenticated user');
        }
        return $user;
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'forbidden' => 403,
            'ocr_disabled' => 503,
            'country_not_found', 'plate_not_found', 'catch_not_found', 'photo_not_found', 'user_not_found' => 404,
            'plate_already_caught' => 409,
            'plate_required',
            'invalid_user_id',
            'invalid_category',
            'invalid_image',
            'invalid_image_encoding',
            'invalid_image_format',
            'unsupported_image_format',
            'image_too_large',
            'image_dimensions_too_large',
            'Invalid timezone',
            'Invalid datetime',
            'invalid_coordinates',
            'invalid_gps_mode',
            'invalid_gps_visibility',
            'invalid_apply_to_existing',
            'invalid_rarity',
            'invalid_display_mode',
            'invalid_notification_mode',
            'invalid_default_tab',
            'invalid_default_collection_view' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
