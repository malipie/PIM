<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218214000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent AI allowance alert state and run-ledger reporting index';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE agent_quota_alert_states (
                id UUID NOT NULL PRIMARY KEY,
                tenant_id UUID NOT NULL,
                window_name VARCHAR(16) NOT NULL,
                period_key VARCHAR(16) NOT NULL,
                level INT NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                CONSTRAINT fk_agent_quota_alert_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE,
                CONSTRAINT agent_quota_alert_level CHECK (level IN (0, 50, 80, 95))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_agent_quota_alert_window ON agent_quota_alert_states (tenant_id, window_name)');
        $this->addSql('ALTER TABLE agent_quota_alert_states ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE agent_quota_alert_states FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY tenant_isolation_agent_quota_alert_states ON agent_quota_alert_states USING (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid)");
        $this->addSql("CREATE POLICY super_admin_bypass_agent_quota_alert_states ON agent_quota_alert_states USING (current_setting('app.is_super_admin', true) = 'true') WITH CHECK (current_setting('app.is_super_admin', true) = 'true')");
        $this->addSql('CREATE INDEX idx_agent_usage_tenant_run ON agent_usage_entries (tenant_id, run_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_agent_usage_tenant_run');
        $this->addSql('DROP TABLE agent_quota_alert_states');
    }
}
