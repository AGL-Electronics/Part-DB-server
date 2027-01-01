<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep caller-scoped staging receipts in the same transaction as stock and location changes';
    }

    public function up(Schema $schema): void
    {
        // Internal protocol state, not a catalogue entity. The composite key also serializes retries.
        $this->addSql('CREATE TABLE internal_staging_requests (
            caller_id INTEGER NOT NULL,
            request_id VARCHAR(36) NOT NULL,
            operation VARCHAR(24) NOT NULL,
            payload_hash VARCHAR(64) NOT NULL,
            receipt TEXT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (caller_id, request_id)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE internal_staging_requests');
    }
}
