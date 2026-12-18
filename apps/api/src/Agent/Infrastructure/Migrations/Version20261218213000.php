<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent AI bulk run checkpoints and pause-after-budget status';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE agent_runs ADD bulk_total INT DEFAULT NULL, ADD bulk_processed INT NOT NULL DEFAULT 0, ADD bulk_resume_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE agent_runs SET status = 'error', error_message = 'Bulk generation was interrupted by a rollback of the billing schema.' WHERE status = 'paused_budget'");
        $this->addSql('ALTER TABLE agent_runs DROP bulk_total, DROP bulk_processed, DROP bulk_resume_at');
    }
}
