<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\ColorHuntPolicy;
use Sinclear\Api\Services\ColorHuntService;

final readonly class ColorHuntController
{
    public function __construct(
        private ColorHuntService $service,
        private ColorHuntPolicy $policy,
    ) {}

    public function palette(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->service->getPalette()], 200, $response);
    }

    public function listRounds(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $filter = is_string($query['filter'] ?? null) ? $query['filter'] : 'mine';
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = min(50, max(1, (int) ($query['limit'] ?? 20)));

        try {
            $result = $this->service->listRounds($user, $filter, $page, $limit);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }

    public function createRound(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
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
            $created = $this->service->createRound($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $created], 201, $response);
    }

    /** @param array<string, string> $args */
    public function getRound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $detail = $this->service->getRoundDetail($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function joinRound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $detail = $this->service->joinRound($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function declineRound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $this->service->declineRound($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => ['declined' => true]], 200, $response);
    }

    /** @param array<string, string> $args */
    public function inviteUsers(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['userIds']) || !is_array($body['userIds'])) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        $ids = array_values(array_filter($body['userIds'], static fn(mixed $v): bool => is_string($v)));

        try {
            $detail = $this->service->inviteUsers($user, $args['roundId'], $ids);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function rerollColor(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $detail = $this->service->rerollColor($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function finishRound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $detail = $this->service->finishRound($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteRound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $this->service->deleteRound($user, $args['roundId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return $response->withStatus(204);
    }

    /** @param array<string, string> $args */
    public function uploadSlotPhoto(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        if (!ctype_digit($args['slotIndex'])) {
            return ResponseFactory::json(['error' => 'invalid_slot_index'], 400, $response);
        }

        try {
            $result = $this->service->uploadSlotPhoto($user, $args['roundId'], (int) $args['slotIndex'], $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteSlotPhoto(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!ctype_digit($args['slotIndex'])) {
            return ResponseFactory::json(['error' => 'invalid_slot_index'], 400, $response);
        }

        try {
            $result = $this->service->deleteSlotPhoto($user, $args['roundId'], (int) $args['slotIndex']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    /** @param array<string, string> $args */
    public function getPlayerBoard(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $board = $this->service->getPlayerBoard($user, $args['roundId'], $args['userId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $board], 200, $response);
    }

    /** @param array<string, string> $args */
    public function getEntryPhoto(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        $query = $request->getQueryParams();
        $variant = is_string($query['variant'] ?? null) ? $query['variant'] : 'full';

        try {
            $photo = $this->service->getEntryPhoto($user, $args['entryId'], $variant);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $photo], 200, $response)
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'round_not_found', 'entry_not_found', 'participant_not_found' => 404,
            'forbidden', 'not_invited', 'not_a_participant', 'round_still_active' => 403,
            'round_ended', 'reroll_already_used', 'reroll_after_first_photo_forbidden', 'reroll_not_allowed' => 409,
            'photos_purged' => 410,
            default => 400,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }

    private function requireUser(ServerRequestInterface $request): AuthenticatedUser
    {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }

        return $user;
    }
}
