<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261121100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow fractional weight measurements and food macronutrients.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weight_parameters ALTER real_weight TYPE DOUBLE PRECISION');
        $this->addSql('ALTER TABLE food ALTER proteins TYPE DOUBLE PRECISION, ALTER fats TYPE DOUBLE PRECISION, ALTER carbohydrates TYPE DOUBLE PRECISION');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE weight_parameters ALTER real_weight TYPE INT USING ROUND(real_weight)::INT');
        $this->addSql('ALTER TABLE food ALTER proteins TYPE INT USING ROUND(proteins)::INT, ALTER fats TYPE INT USING ROUND(fats)::INT, ALTER carbohydrates TYPE INT USING ROUND(carbohydrates)::INT');
    }
}
