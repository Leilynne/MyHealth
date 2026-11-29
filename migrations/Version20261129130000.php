<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow fractional target weight during registration and profile updates.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ALTER target_weight TYPE DOUBLE PRECISION');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Converting target weights to integers would lose fractional data.');
    }
}
