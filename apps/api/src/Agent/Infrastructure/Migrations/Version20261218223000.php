<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218223000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Token package reservation and consumption ledger';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE agent_token_reservations ADD package_holds JSONB DEFAULT NULL, ADD package_consumed JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE agent_token_reservations DROP package_holds, DROP package_consumed');
    }
}
