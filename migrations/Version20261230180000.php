<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261230180000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add CNT container numbers for eurobox storage locations';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `storelocations` ADD container_code VARCHAR(16) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE ON `storelocations` (container_code)');
        $this->addSql(<<<'SQL'
            CREATE TABLE container_code_sequence (
                id INT NOT NULL,
                last_number INT NOT NULL,
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
        $this->addSql('INSERT INTO container_code_sequence (id, last_number) VALUES (1, 0)');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE container_code_sequence');
        $this->addSql('DROP INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE ON `storelocations`');
        $this->addSql('ALTER TABLE `storelocations` DROP container_code');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE storelocations ADD COLUMN container_code VARCHAR(16) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE ON storelocations (container_code)');
        $this->addSql(<<<'SQL'
            CREATE TABLE container_code_sequence (
                id INTEGER NOT NULL,
                last_number INTEGER NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('INSERT INTO container_code_sequence (id, last_number) VALUES (1, 0)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE container_code_sequence');
        $this->addSql('DROP INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE');
        $this->addSql('ALTER TABLE storelocations DROP COLUMN container_code');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE storelocations ADD container_code VARCHAR(16) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE ON storelocations (container_code)');
        $this->addSql(<<<'SQL'
            CREATE TABLE container_code_sequence (
                id INT NOT NULL,
                last_number INT NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('INSERT INTO container_code_sequence (id, last_number) VALUES (1, 0)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE container_code_sequence');
        $this->addSql('DROP INDEX UNIQ_STORELOCATIONS_CONTAINER_CODE');
        $this->addSql('ALTER TABLE storelocations DROP container_code');
    }
}
