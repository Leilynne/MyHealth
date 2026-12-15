<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WatchHeartSampleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WatchHeartSampleRepository::class)]
#[ORM\Index(name: 'IDX_5143C2176B2E2D7B', columns: ['record_id'])]
#[ORM\Index(name: 'IDX_5143C217A76ED395', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'watch_heart_sample_position', columns: ['record_id', 'position'])]
#[ORM\Index(name: 'watch_heart_user_time', columns: ['user_id', 'time_ms'])]
class WatchHeartSample
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private int $id;

    #[ORM\ManyToOne(targetEntity: WatchHeartRecord::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchHeartRecord $record;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(type: Types::BIGINT)]
    private int $timeMs;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $bpm;
}
