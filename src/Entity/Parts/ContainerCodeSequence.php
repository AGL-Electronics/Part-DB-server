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

namespace App\Entity\Parts;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Single-row counter for CNT eurobox numbers. Numbers are never reused.
 */
#[ORM\Entity]
#[ORM\Table(name: 'container_code_sequence')]
class ContainerCodeSequence
{
    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id = 1;

    #[ORM\Column(name: 'last_number', type: Types::INTEGER)]
    private int $lastNumber = 0;

    public function getId(): int
    {
        return $this->id;
    }

    public function getLastNumber(): int
    {
        return $this->lastNumber;
    }

    public function setLastNumber(int $lastNumber): self
    {
        $this->lastNumber = $lastNumber;

        return $this;
    }
}
