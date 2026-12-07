<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\DiscoverReviewRepository;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\ExploreService;
use Sinclear\Api\Services\ReviewService;

final readonly class AdminApiExploreController
{
    use AdminApiConcern;

    public function __construct(
        private ExploreService $exploreService,
        private ReviewService $reviewService,
        private DiscoverReviewRepository $reviewRepo,
        private AdminAuditService $auditService,
    ) {}

    public function deletePlace(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        $place = $this->exploreService->getPlace($id);
        if ($place === null) {
            return ResponseFactory::noContent($response);
        }

        $this->exploreService->deletePlace($id);
        $this->auditService->record($user, 'delete', 'explore_place', $id, $request);

        return ResponseFactory::noContent($response);
    }

    public function deleteReview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $placeId = (string) $args['placeId'];
        $reviewId = (string) $args['reviewId'];

        $review = $this->reviewRepo->findById($reviewId);
        if ($review === null) {
            return ResponseFactory::noContent($response);
        }

        if ((string) $review['placeId'] !== $placeId) {
            return ResponseFactory::json(['error' => 'object_not_found'], 404, $response);
        }

        $this->reviewService->deleteReview($reviewId);
        $this->auditService->record($user, 'delete', 'explore_review', $reviewId, $request);

        return ResponseFactory::noContent($response);
    }
}
