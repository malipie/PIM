<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218211000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Audited per-tenant AI quota overrides';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE agent_token_quota_changes (
                id UUID NOT NULL PRIMARY KEY,
                tenant_id UUID NOT NULL,
                monthly INT DEFAULT NULL,
                daily INT DEFAULT NULL,
                weekly INT DEFAULT NULL,
                reason TEXT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                CONSTRAINT fk_agent_token_quota_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE,
                CONSTRAINT agent_token_quota_valid CHECK (
                    (monthly IS NULL AND daily IS NULL AND weekly IS NULL)
                    OR (monthly IS NOT NULL AND daily IS NOT NULL AND weekly IS NOT NULL AND daily >= 0 AND weekly >= daily AND monthly >= weekly AND monthly <= 1000000000)
                )
            )
            SQL);
        $this->addSql('CREATE INDEX idx_agent_token_quota_tenant_time ON agent_token_quota_changes (tenant_id, created_at, id)');
        $this->addSql('ALTER TABLE agent_token_quota_changes ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE agent_token_quota_changes FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY tenant_isolation_agent_token_quota_changes ON agent_token_quota_changes USING (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid)");
        $this->addSql("CREATE POLICY super_admin_bypass_agent_token_quota_changes ON agent_token_quota_changes USING (current_setting('app.is_super_admin', true) = 'true') WITH CHECK (current_setting('app.is_super_admin', true) = 'true')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_token_quota_changes');
    }
}
