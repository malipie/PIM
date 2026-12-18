<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent public asset capabilities and opt-in public URLs in spreadsheet exports.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE assets ADD public_token VARCHAR(64) DEFAULT NULL, ADD public_enabled BOOLEAN DEFAULT FALSE NOT NULL');
        // Two independent v4 UUIDs provide 244 bits of entropy using built-in PostgreSQL functions.
        $this->addSql("UPDATE assets SET public_token = replace(gen_random_uuid()::text, '-', '') || replace(gen_random_uuid()::text, '-', ''), public_enabled = mime_type LIKE 'image/%'");
        $this->addSql('ALTER TABLE assets ALTER public_token SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX assets_public_token_uniq ON assets (public_token)');
        $this->addSql('ALTER TABLE export_sessions ADD asset_urls BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE export_sessions DROP asset_urls');
        $this->addSql('DROP INDEX assets_public_token_uniq');
        $this->addSql('ALTER TABLE assets DROP public_token, DROP public_enabled');
    }
}
