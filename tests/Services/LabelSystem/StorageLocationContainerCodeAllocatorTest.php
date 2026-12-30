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

namespace App\Tests\Services\LabelSystem;

use App\Entity\Parts\StorageLocation;
use App\Services\LabelSystem\StorageLocationContainerCodeAllocator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
final class StorageLocationContainerCodeAllocatorTest extends KernelTestCase
{
    public function testTwelveMillimetreLabelsDoNotAssignAContainerCode(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $allocator = self::getContainer()->get(StorageLocationContainerCodeAllocator::class);

        $location = new StorageLocation();
        $location->setName('Shelf 12mm');
        $em->persist($location);
        $em->flush();

        $allocator->ensureForLabel([$location], 12.0);

        $em->refresh($location);
        $this->assertNull($location->getContainerCode());
    }

    public function testTwentyFourMillimetreLabelsAssignPermanentContainerCodes(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $allocator = self::getContainer()->get(StorageLocationContainerCodeAllocator::class);

        $first = new StorageLocation();
        $first->setName('Eurobox A');
        $second = new StorageLocation();
        $second->setName('Eurobox B');
        $em->persist($first);
        $em->persist($second);
        $em->flush();

        $allocator->ensureForLabel([$first, $second], 24.0);

        $this->assertSame('CNT-000001', $first->getContainerCode());
        $this->assertSame('CNT-000002', $second->getContainerCode());

        $allocator->ensureForLabel([$first], 24.0);
        $this->assertSame('CNT-000001', $first->getContainerCode());
    }

    public function testPreviewLocationsGetTheExampleCodeWithoutConsumingANumber(): void
    {
        self::bootKernel();
        $allocator = self::getContainer()->get(StorageLocationContainerCodeAllocator::class);

        $preview = new StorageLocation();
        $preview->setName('Preview');

        $allocator->ensureForLabel([$preview], 24.0);

        $this->assertSame(StorageLocationContainerCodeAllocator::PREVIEW_CODE, $preview->getContainerCode());
    }
}
