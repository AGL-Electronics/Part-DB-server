<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2026 Part-DB contributors
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

namespace App\Services\LabelSystem;

use App\Entity\Parts\ContainerCodeSequence;
use App\Entity\Parts\StorageLocation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Assigns permanent CNT numbers when a 24 mm storage-location label is generated.
 * 12 mm labels never receive or print a container number.
 */
final readonly class StorageLocationContainerCodeAllocator
{
    public const MIN_HEIGHT_MM = 24.0;
    public const PREVIEW_CODE = 'CNT-000025';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param iterable<object> $elements
     */
    public function ensureForLabel(iterable $elements, float $heightMm): void
    {
        if ($heightMm < self::MIN_HEIGHT_MM) {
            return;
        }

        $needsPersist = false;
        foreach ($elements as $element) {
            if (!$element instanceof StorageLocation) {
                continue;
            }
            if ($element->getContainerCode() !== null) {
                continue;
            }
            if ($element->getID() === null) {
                $element->setContainerCode(self::PREVIEW_CODE);
                continue;
            }

            $element->setContainerCode($this->nextCode());
            $needsPersist = true;
        }

        if ($needsPersist) {
            $this->entityManager->flush();
        }
    }

    public static function usesContainerCode(float $heightMm): bool
    {
        return $heightMm >= self::MIN_HEIGHT_MM;
    }

    private function nextCode(): string
    {
        return $this->entityManager->wrapInTransaction(function (): string {
            $sequence = $this->entityManager->find(ContainerCodeSequence::class, 1);
            if (!$sequence instanceof ContainerCodeSequence) {
                $sequence = new ContainerCodeSequence();
                $this->entityManager->persist($sequence);
            }

            $next = $sequence->getLastNumber() + 1;
            $sequence->setLastNumber($next);
            $this->entityManager->flush();

            return sprintf('CNT-%06d', $next);
        });
    }
}
