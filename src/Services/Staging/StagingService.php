<?php

declare(strict_types=1);

namespace App\Services\Staging;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\UserSystem\User;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class StagingService
{
    public function __construct(
        private EntityManagerInterface $em,
        private PartLotWithdrawAddHelper $stock,
        private AuthorizationCheckerInterface $auth,
        private ValidatorInterface $validator,
        private StagingReceipts $receipts,
    ) {
    }

    public function locationLots(int $id): array
    {
        $location = $this->location($id);
        $lots = $this->em->getRepository(PartLot::class)->createQueryBuilder('lot')
            ->addSelect('part', 'reservation')
            ->join('lot.part', 'part')
            ->leftJoin('lot.reservations', 'reservation')
            ->where('lot.storage_location = :location')
            ->setParameter('location', $location)
            ->orderBy('lot.id', 'ASC')
            ->getQuery()->getResult();

        $items = [];
        foreach ($lots as $lot) {
            // Never make a partially readable container appear empty.
            $this->requireGranted('read', $lot);
            $part = $lot->getPart();
            $items[] = [
                'lot_id' => (string) $lot->getID(),
                'part_id' => (string) $part->getID(),
                'part_name' => $part->getName(),
                'ipn' => $part->getIpn() ?? '',
                'description' => $lot->getDescription(),
                'amount' => $lot->getAmount(),
                'reserved' => $lot->getReservedAmount(),
                'available' => $lot->isInstockUnknown() ? 0 : $lot->getWithdrawableAmount(),
                'instock_unknown' => $lot->isInstockUnknown(),
                'unit' => self::unitOf($part),
            ];
        }

        return ['location_id' => (string) $id, 'full_path' => $location->getFullPath(), 'items' => $items];
    }

    public function createLocation(User $user, array $input): array
    {
        $id = StagingInput::uuid($input['request_id']);
        $name = StagingInput::text($input['name']);
        $comment = StagingInput::text($input['comment'] ?? '', 4096);
        $parentId = StagingInput::parent($input['parent_id'] ?? null);
        if ($name === '') {
            throw new StagingException('invalid_request');
        }

        return $this->receipts->run($user, $id, 'location_create', [$name, $comment, $parentId], function () use ($name, $comment, $parentId): array {
            $location = new StorageLocation();
            $location->setName($name);
            $location->setComment($comment);
            if ($parentId !== null) {
                $location->setParent($this->location($parentId, true));
            }
            $this->requireGranted('create', $location);
            $this->em->persist($location);

            return $this->saveLocation($location);
        });
    }

    public function moveLocation(User $user, int $locationId, array $input): array
    {
        $id = StagingInput::uuid($input['request_id']);
        $parentId = StagingInput::parent($input['parent_id']);
        $expected = StagingInput::parent($input['expected_parent_id']);

        return $this->receipts->run($user, $id, 'location_move', [$locationId, $parentId, $expected], function () use ($locationId, $parentId, $expected): array {
            $location = $this->location($locationId, true);
            $this->requireGranted('edit', $location);
            if ($location->getParent()?->getID() !== $expected) {
                throw new StagingException('stale_location');
            }

            // Lock the entire proposed parent chain; a concurrent reparent must not form a cycle.
            $seen = [$locationId => true];
            $parent = null;
            for ($next = $parentId; $next !== null; $next = $ancestor->getParent()?->getID()) {
                if (isset($seen[$next])) {
                    throw new StagingException('cycle');
                }
                $seen[$next] = true;
                $ancestor = $this->location($next, true);
                $parent ??= $ancestor;
            }
            $location->setParent($parent);

            return $this->saveLocation($location);
        });
    }

    public function transfer(User $user, array $input): array
    {
        $id = StagingInput::uuid($input['request_id']);
        $payload = [
            'source_lot_id' => StagingInput::id($input['source_lot_id']),
            'destination_location_id' => StagingInput::id($input['destination_location_id']),
            'expected_source_location_id' => StagingInput::id($input['expected_source_location_id']),
            'expected_source_amount' => StagingInput::amount($input['expected_source_amount']),
            'quantity' => StagingInput::amount($input['quantity']),
            'unit' => StagingInput::text($input['unit']),
            'initiator' => StagingInput::text($input['initiator']),
            'work_order' => StagingInput::text($input['work_order'] ?? ''),
            'reason' => StagingInput::text($input['reason'] ?? '', 1024),
            'correction_of' => isset($input['correction_of']) ? StagingInput::uuid($input['correction_of']) : null,
        ];
        if ($payload['quantity'] <= 0 || $payload['unit'] === '' || $payload['initiator'] === ''
            || round($payload['quantity'], PartLot::AMOUNT_PRECISION) !== $payload['quantity']) {
            throw new StagingException('invalid_request');
        }

        return $this->receipts->run($user, $id, 'transfer', $payload, fn () => $this->moveStock($user, $id, $payload));
    }

    public function transferStatus(User $user, string $id): array
    {
        return $this->receipts->transfer($user, $id);
    }

    private function moveStock(User $user, string $id, array $payload): array
    {
        // Lock before reading amounts, reservations or destination occupancy.
        $destination = $this->location($payload['destination_location_id'], true);
        $lotId = $payload['source_lot_id'];
        $source = $this->em->getRepository(PartLot::class)->findAndLockByIDs([$lotId])[$lotId] ?? null;
        if (!$source instanceof PartLot || !$source->getPart() instanceof Part) {
            throw new StagingException('not_found');
        }
        $this->requireGranted('read', $source);
        $this->requireGranted('move', $source);
        $part = $source->getPart();
        $quantity = $payload['quantity'];
        if ($source->isInstockUnknown() || $payload['unit'] !== self::unitOf($part)
            || (!$part->useFloatAmount() && floor($quantity) !== $quantity)) {
            throw new StagingException('invalid_request');
        }
        if ($source->getStorageLocation()?->getID() !== $payload['expected_source_location_id']
            || $source->getAmount() !== $payload['expected_source_amount']) {
            throw new StagingException('stale_stock');
        }
        if ($quantity > $source->getWithdrawableAmount()) {
            throw new StagingException($source->getReservedAmount() > 0 ? 'reserved_stock' : 'insufficient_stock');
        }
        if ($destination->getID() === $payload['expected_source_location_id'] || $destination->isFull()
            || ($destination->getStorageType() && $destination->getStorageType() !== $part->getPartUnit())) {
            throw new StagingException('invalid_destination');
        }

        // A location can hold multiple lots for the same part. Never merge unrelated batches
        // or copy their unique barcode, stocktake, or reservations.
        $target = new PartLot();
        $target->setStorageLocation($destination);
        $target->setOwner($source->getOwner());
        $target->setExpirationDate($source->getExpirationDate());
        $target->setDescription($source->getDescription());
        $target->setComment($source->getComment());
        $part->addPartLot($target);
        $this->requireGranted('create', $target);
        $this->requireGranted('move', $target);
        if (count($this->validator->validate($target)) !== 0) {
            throw new StagingException('invalid_destination');
        }
        // The stock log records the destination ID immediately. Both flushes are inside
        // the receipt transaction, so even a failure after this point rolls everything back.
        $this->em->persist($target);
        $this->em->flush();
        $comment = trim(implode(' ', ['4QT', $id, $payload['initiator'], $payload['work_order'], $payload['reason']]));
        $this->stock->move($source, $target, $quantity, $comment);
        $this->em->flush();

        return [
            'request_id' => $id,
            'status' => 'confirmed',
            'source_lot_id' => (string) $lotId,
            'destination_lot_id' => (string) $target->getID(),
            'destination_location_id' => (string) $destination->getID(),
            'part_id' => (string) $part->getID(),
            'quantity' => $quantity,
            'unit' => $payload['unit'],
            'source_amount' => $source->getAmount(),
            'destination_amount' => $target->getAmount(),
            'service_user' => $user->getUserIdentifier(),
            'initiator' => $payload['initiator'],
            'work_order' => $payload['work_order'],
            'reason' => $payload['reason'],
            'correction_of' => $payload['correction_of'],
        ];
    }

    private function location(int $id, bool $lock = false): StorageLocation
    {
        $repo = $this->em->getRepository(StorageLocation::class);
        $location = $lock ? ($repo->findAndLockByIDs([$id])[$id] ?? null) : $repo->find($id);
        if (!$location instanceof StorageLocation) {
            throw new StagingException('not_found');
        }
        $this->requireGranted('read', $location);

        return $location;
    }

    private function saveLocation(StorageLocation $location): array
    {
        if (count($this->validator->validate($location)) !== 0) {
            throw new StagingException('invalid_request');
        }
        $this->em->flush();

        return [
            'id' => (string) $location->getID(),
            'name' => $location->getName(),
            'parent_id' => $location->getParent() ? (string) $location->getParent()->getID() : null,
            'full_path' => $location->getFullPath(),
        ];
    }

    private function requireGranted(string $attribute, object $subject): void
    {
        if (!$this->auth->isGranted($attribute, $subject)) {
            throw new StagingException('forbidden');
        }
    }

    public static function unitOf(Part $part): string
    {
        return $part->getPartUnit()?->getUnit() ?: 'pcs';
    }
}
