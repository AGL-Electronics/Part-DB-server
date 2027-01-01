<?php

declare(strict_types=1);

namespace App\Services\Staging;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Services\LabelSystem\BarcodeScanner\AmazonBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanHelper;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanResultHandler;
use App\Services\LabelSystem\BarcodeScanner\BarcodeSourceType;
use App\Services\LabelSystem\BarcodeScanner\EIGP114BarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\GTINBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\LCSCBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\LocalBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\TMEBarcodeScanResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class ScanResolver
{
    public function __construct(
        private BarcodeScanHelper $scanner,
        private BarcodeScanResultHandler $handler,
        private EntityManagerInterface $em,
        private AuthorizationCheckerInterface $auth,
    ) {
    }

    public function scan(string $query): array
    {
        if ($query === '') {
            throw new StagingException('invalid_request');
        }
        try {
            $parsed = $this->scanner->scanBarcodeContent($query);
        } catch (\InvalidArgumentException) {
            return $this->result([]);
        }

        // Only native Part-DB labels contain an unambiguous entity ID. Never pick the
        // first matching IPN or supplier number, or use a part ID as a lot ID.
        $matches = match (true) {
            $parsed instanceof LocalBarcodeScanResult => match ($parsed->source_type) {
                BarcodeSourceType::INTERNAL => array_filter([$this->handler->resolveEntity($parsed)]),
                BarcodeSourceType::USER_DEFINED => $this->em->getRepository(PartLot::class)->createQueryBuilder('lot')
                    ->where('LOWER(lot.user_barcode) = LOWER(:code)')->setParameter('code', $query)
                    ->orderBy('lot.id', 'ASC')->getQuery()->getResult(),
                default => [],
            },
            $parsed instanceof GTINBarcodeScanResult => $this->em->getRepository(Part::class)
                ->findBy(['gtin' => $parsed->gtin], ['id' => 'ASC']),
            $parsed instanceof EIGP114BarcodeScanResult => $this->supplierParts($parsed->digikeyPartNumber, $parsed->supplierPartNumber, $parsed->mouserManufacturer),
            $parsed instanceof LCSCBarcodeScanResult => $this->supplierParts($parsed->lcscCode, $parsed->mpn),
            $parsed instanceof AmazonBarcodeScanResult => $this->supplierParts($parsed->asin),
            $parsed instanceof TMEBarcodeScanResult => $this->supplierParts($parsed->tmePartNumber, $parsed->mpn, $parsed->manufacturer),
            default => [],
        };

        return $this->result($matches);
    }

    private function supplierParts(?string $code, ?string $mpn = null, ?string $manufacturer = null): array
    {
        if (!$code && !$mpn) {
            return [];
        }
        $qb = $this->em->getRepository(Part::class)->createQueryBuilder('part')->distinct();
        if ($code) {
            $qb->leftJoin('part.orderdetails', 'details')
                ->orWhere('LOWER(part.providerReference.provider_id) = LOWER(:code)')
                ->orWhere('LOWER(details.supplierpartnr) = LOWER(:code)')
                ->setParameter('code', $code);
        }
        if ($mpn) {
            $condition = 'LOWER(part.manufacturer_product_number) = LOWER(:mpn)';
            if ($manufacturer) {
                $qb->leftJoin('part.manufacturer', 'manufacturer')->setParameter('manufacturer', $manufacturer);
                $condition .= ' AND LOWER(manufacturer.name) = LOWER(:manufacturer)';
            }
            $qb->orWhere($condition)->setParameter('mpn', $mpn);
        }

        return $qb->orderBy('part.id', 'ASC')->getQuery()->getResult();
    }

    /** @param iterable<Part|PartLot|StorageLocation> $matches */
    private function result(iterable $matches): array
    {
        $candidates = [];
        foreach ($matches as $entity) {
            if (!$this->auth->isGranted('read', $entity)) {
                continue;
            }
            $id = (string) $entity->getID();
            if ($entity instanceof PartLot) {
                $part = $entity->getPart();
                $candidates[] = [
                    'kind' => 'lot', 'id' => $id, 'part_id' => (string) $part?->getID(),
                    'label' => $part?->getName() ?? $id,
                    'location_id' => (string) $entity->getStorageLocation()?->getID(),
                ];
            } elseif ($entity instanceof Part) {
                $candidates[] = ['kind' => 'part', 'id' => $id, 'part_id' => $id, 'label' => $entity->getName()];
            } else {
                $candidates[] = ['kind' => 'location', 'id' => $id, 'label' => $entity->getFullPath()];
            }
        }

        return [
            'status' => match (count($candidates)) { 0 => 'unknown', 1 => 'resolved', default => 'ambiguous' },
            'kind' => $candidates[0]['kind'] ?? '',
            'candidates' => $candidates,
        ];
    }
}
