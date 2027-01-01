<?php

declare(strict_types=1);

namespace App\Controller\Staging;

use App\Entity\UserSystem\User;
use App\Services\Staging\CatalogueLookupService;
use App\Services\Staging\ScanResolver;
use App\Services\Staging\StagingException;
use App\Services\Staging\StagingInput;
use App\Services\Staging\StagingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/api/staging', defaults: ['_format' => 'json'])]
final class StagingApiController extends AbstractController
{
    public function __construct(
        private readonly StagingService $staging,
        private readonly CatalogueLookupService $catalogue,
        private readonly ScanResolver $scanner,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/capabilities', methods: ['GET'])]
    public function capabilities(): JsonResponse
    {
        // These describe the server implementation, not the privileges of the read token.
        return $this->run(static fn () => ['staging' => true, 'transfers' => true, 'location_writes' => true]);
    }

    #[Route('/locations/{id}/lots', methods: ['GET'])]
    public function lots(string $id): JsonResponse
    {
        return $this->run(fn () => $this->staging->locationLots(StagingInput::id($id)));
    }

    #[Route('/scan', methods: ['GET'])]
    public function scan(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->scanner->scan(StagingInput::text($request->query->all()['q'] ?? null, 4096)));
    }

    #[Route('/parts/bulk', methods: ['POST'])]
    public function bulk(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->catalogue->bulk($this->body($request, ['ids'])['ids']));
    }

    #[Route('/parts/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function part(string $id): JsonResponse
    {
        return $this->run(fn () => $this->catalogue->part(StagingInput::id($id)));
    }

    #[Route('/parts/{id}/purchases', methods: ['GET'])]
    public function purchases(string $id): JsonResponse
    {
        return $this->run(fn () => $this->catalogue->purchases(StagingInput::id($id)));
    }

    #[Route('/locations', methods: ['POST'])]
    public function createLocation(Request $request): JsonResponse
    {
        return $this->run(fn (User $user) => $this->staging->createLocation(
            $user, $this->body($request, ['request_id', 'name'], ['parent_id', 'comment'])
        ), 201, '@storelocations.create');
    }

    #[Route('/locations/{id}/parent', methods: ['POST'])]
    public function moveLocation(string $id, Request $request): JsonResponse
    {
        return $this->run(fn (User $user) => $this->staging->moveLocation(
            $user, StagingInput::id($id), $this->body($request, ['request_id', 'parent_id', 'expected_parent_id'])
        ), 200, '@storelocations.edit');
    }

    #[Route('/transfers', methods: ['POST'])]
    public function transfer(Request $request): JsonResponse
    {
        return $this->run(fn (User $user) => $this->staging->transfer($user, $this->body($request, [
            'request_id', 'source_lot_id', 'destination_location_id', 'quantity', 'unit',
            'expected_source_amount', 'expected_source_location_id', 'initiator',
        ], ['work_order', 'correction_of', 'reason'])), 201, '@parts_stock.move');
    }

    #[Route('/transfers/{requestId}', methods: ['GET'])]
    public function transferStatus(string $requestId): JsonResponse
    {
        return $this->run(fn (User $user) => $this->staging->transferStatus($user, StagingInput::uuid($requestId)));
    }

    private function run(callable $operation, int $success = 200, ?string $writePermission = null): JsonResponse
    {
        try {
            $user = $this->getUser();
            if (!$user instanceof User || !$this->isGranted('ROLE_API_READ_ONLY')
                || !$this->isGranted('@parts.read') || !$this->isGranted('@storelocations.read')
                || ($writePermission !== null && !$this->isGranted($writePermission))) {
                throw new StagingException('forbidden');
            }

            return new JsonResponse($operation($user), $success);
        } catch (StagingException $e) {
            return new JsonResponse(['error' => [
                'code' => $e->errorCode,
                'message' => $this->translator->trans($e->getMessage()),
            ]], $e->getCode());
        }
    }

    private function body(Request $request, array $required, array $optional = []): array
    {
        $data = json_decode($request->getContent(), false, 8);
        if (!$data instanceof \stdClass || $request->getContentTypeFormat() !== 'json') {
            throw new StagingException('invalid_request');
        }
        $body = (array) $data;
        $keys = array_keys($body);
        if (array_diff($required, $keys) || array_diff($keys, $required, $optional)) {
            throw new StagingException('invalid_request');
        }

        return $body;
    }
}
