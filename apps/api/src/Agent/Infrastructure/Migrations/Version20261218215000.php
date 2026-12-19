<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218215000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plan and tariff snapshots for shared platform AI accounting';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE agent_usage_entries ADD plan_snapshot VARCHAR(16) NOT NULL DEFAULT 'starter', ADD platform_sync_pending BOOLEAN NOT NULL DEFAULT TRUE");
        $this->addSql('UPDATE agent_usage_entries e SET plan_snapshot = t.plan FROM tenants t WHERE e.tenant_id = t.id');
        $this->addSql('ALTER TABLE agent_token_reservations ADD pricing_snapshot JSONB DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_agent_usage_platform_sync ON agent_usage_entries (tenant_id, platform_sync_pending, recorded_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_agent_usage_platform_sync');
        $this->addSql('ALTER TABLE agent_usage_entries DROP plan_snapshot, DROP platform_sync_pending');
        $this->addSql('ALTER TABLE agent_token_reservations DROP pricing_snapshot');
    }
}
