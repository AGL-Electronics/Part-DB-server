<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261230230000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Allow each category to opt in to expansion when the tree opens';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories ADD expanded_by_default TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories ADD COLUMN expanded_by_default BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories ADD expanded_by_default BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories DROP COLUMN expanded_by_default');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories DROP COLUMN expanded_by_default');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories DROP COLUMN expanded_by_default');
    }
}
