<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Per-provider-response AI usage ledger with fixed-point billing tokens and tariff snapshots';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE agent_usage_entries (
                id UUID NOT NULL PRIMARY KEY,
                tenant_id UUID NOT NULL,
                provider_message_id VARCHAR(128) NOT NULL,
                user_id UUID DEFAULT NULL,
                run_id UUID DEFAULT NULL,
                operation VARCHAR(64) NOT NULL,
                funding VARCHAR(16) NOT NULL,
                model VARCHAR(128) NOT NULL,
                tariff_version VARCHAR(32) NOT NULL,
                rates JSONB NOT NULL,
                input_tokens INT NOT NULL,
                output_tokens INT NOT NULL,
                cache_read_tokens INT NOT NULL,
                cache_creation_tokens INT NOT NULL,
                billing_microtokens BIGINT NOT NULL,
                cost_pico_usd BIGINT NOT NULL,
                recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                CONSTRAINT fk_agent_usage_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE,
                CONSTRAINT agent_usage_funding_chk CHECK (funding IN ('byok', 'cloud')),
                CONSTRAINT agent_usage_positive_chk CHECK (input_tokens >= 0 AND output_tokens >= 0 AND cache_read_tokens >= 0 AND cache_creation_tokens >= 0 AND billing_microtokens >= 0 AND cost_pico_usd >= 0)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_agent_usage_provider ON agent_usage_entries (tenant_id, provider_message_id)');
        $this->addSql('CREATE INDEX idx_agent_usage_tenant_time ON agent_usage_entries (tenant_id, recorded_at)');
        $this->addSql('ALTER TABLE agent_usage_entries ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE agent_usage_entries FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY tenant_isolation_agent_usage_entries ON agent_usage_entries USING (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid)");
        $this->addSql("CREATE POLICY super_admin_bypass_agent_usage_entries ON agent_usage_entries USING (current_setting('app.is_super_admin', true) = 'true') WITH CHECK (current_setting('app.is_super_admin', true) = 'true')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_usage_entries');
    }
}
