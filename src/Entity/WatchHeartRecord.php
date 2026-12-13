<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Import envelope. Tombstones retain the sequence so delayed batches cannot resurrect deleted data. */
#[ORM\Entity]
#[ORM\Index(name: 'IDX_D5F71D75A76ED395', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'watch_heart_identity', columns: ['user_id', 'installation_id', 'external_id'])]
class WatchHeartRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private int $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 36)]
    private string $installationId;

    #[ORM\Column(length: 128)]
    private string $externalId;

    #[ORM\Column(length: 255)]
    private string $sourcePackage;

    #[ORM\Column(type: Types::BIGINT)]
    private int $sequence;

    #[ORM\Column(length: 64)]
    private string $payloadHash;

    #[ORM\Column]
    private bool $deleted;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $startMs = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $endMs = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $modifiedMs = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $device = null;
}
