<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store encrypted integration credentials by project and source.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE source_credential (
                project_id UUID NOT NULL REFERENCES project (id) ON DELETE CASCADE,
                source TEXT NOT NULL CHECK (source IN ('better-stack', 'search-console', 'ga4')),
                reference VARCHAR(48) NOT NULL,
                ciphertext TEXT NOT NULL,
                PRIMARY KEY (project_id, source)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $managedSource = $this->connection->fetchOne(
            <<<'SQL'
                SELECT 1 FROM better_stack_connection WHERE token_env LIKE '@dashboard:%'
                UNION ALL SELECT 1 FROM search_console_connection WHERE credential_env LIKE '@dashboard:%'
                UNION ALL SELECT 1 FROM ga4_connection WHERE credential_env LIKE '@dashboard:%'
                LIMIT 1
                SQL,
        );
        $this->abortIf($managedSource !== false, 'Move active dashboard credentials to legacy configuration before downgrading.');
        $this->addSql('DROP TABLE source_credential');
    }
}
