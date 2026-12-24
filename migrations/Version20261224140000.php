<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261224140000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Store every tag name in lowercase';
    }

    public function mySQLUp(Schema $schema): void
    {
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Lowercased tag names cannot be restored to their previous spelling.');
    }

    public function sqLiteUp(Schema $schema): void
    {
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Lowercased tag names cannot be restored to their previous spelling.');
    }

    public function postgreSQLUp(Schema $schema): void
    {
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Lowercased tag names cannot be restored to their previous spelling.');
    }

    public function postUp(Schema $schema): void
    {
        parent::postUp($schema);

        $quote = $this->getDatabaseType() === 'mysql' ? '`%s`' : '"%s"';
        $tagsTable = sprintf($quote, 'tags');

        foreach ($this->connection->fetchAllAssociative(sprintf('SELECT id, name FROM %s', $tagsTable)) as $row) {
            $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $row['name'])));
            $key = mb_convert_case($name, MB_CASE_FOLD_SIMPLE);
            $this->connection->executeStatement(
                sprintf('UPDATE %s SET name = ?, name_key = ? WHERE id = ?', $tagsTable),
                [$name, $key, $row['id']]
            );
        }
    }
}
