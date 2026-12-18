<?php

declare(strict_types=1);

namespace AgentMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218212000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Atomic AI call reservations, including uncertain requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE agent_token_reservations (
                id UUID NOT NULL PRIMARY KEY,
                tenant_id UUID NOT NULL,
                user_id UUID DEFAULT NULL,
                run_id UUID DEFAULT NULL,
                operation VARCHAR(64) NOT NULL,
                funding VARCHAR(16) NOT NULL,
                model VARCHAR(128) NOT NULL,
                reserved_microtokens BIGINT NOT NULL,
                reserved_provider_tokens INT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                state VARCHAR(16) NOT NULL,
                resolution TEXT DEFAULT NULL,
                reconciliation_reason TEXT DEFAULT NULL,
                global_sync_pending BOOLEAN NOT NULL DEFAULT FALSE,
                CONSTRAINT fk_agent_token_reservations_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE,
                CONSTRAINT agent_reservation_valid CHECK (reserved_microtokens >= 0 AND reserved_provider_tokens >= 0 AND funding IN ('cloud', 'byok') AND state IN ('active', 'uncertain', 'settled', 'released'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_agent_reservations_tenant_state ON agent_token_reservations (tenant_id, state, created_at)');
        $this->addSql('ALTER TABLE agent_token_reservations ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE agent_token_reservations FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY tenant_isolation_agent_token_reservations ON agent_token_reservations USING (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant', true), '')::uuid)");
        $this->addSql("CREATE POLICY super_admin_bypass_agent_token_reservations ON agent_token_reservations USING (current_setting('app.is_super_admin', true) = 'true') WITH CHECK (current_setting('app.is_super_admin', true) = 'true')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_token_reservations');
    }
}
