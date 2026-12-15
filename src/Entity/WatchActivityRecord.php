<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WatchActivityRecordRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WatchActivityRecordRepository::class)]
#[ORM\UniqueConstraint(name: 'watch_activity_identity', columns: ['user_id', 'installation_id', 'external_id', 'kind'])]
#[ORM\Index(name: 'watch_activity_user_time', columns: ['user_id', 'kind', 'start_ms', 'end_ms'])]
class WatchActivityRecord
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private int $id;
    #[ORM\ManyToOne(targetEntity: User::class), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;
    #[ORM\Column(length: 36)]
    private string $installationId;
    #[ORM\Column(length: 128)]
    private string $externalId;
    #[ORM\Column(length: 16)]
    private string $kind;
    #[ORM\Column(length: 255)]
    private string $sourcePackage;
    #[ORM\Column(type: Types::BIGINT)]
    private int $sequence;
    #[ORM\Column(length: 64)]
    private string $payloadHash;
    #[ORM\Column]
    private bool $deleted;
    #[ORM\Column(options: ['default' => false])]
    private bool $hidden = false;
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $startMs = null;
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $endMs = null;
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $modifiedMs = null;
    #[ORM\Column(nullable: true)]
    private ?int $exerciseType = null;
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $title = null;
    #[ORM\Column(nullable: true)]
    private ?float $energyKcal = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getPayloadHash(): string
    {
        return $this->payloadHash;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSourcePackage(): string
    {
        return $this->sourcePackage;
    }

    public function getStartMs(): ?int
    {
        return $this->startMs;
    }

    public function getEndMs(): ?int
    {
        return $this->endMs;
    }

    public function getExerciseType(): ?int
    {
        return $this->exerciseType;
    }

    public function hide(): void
    {
        $this->hidden = true;
    }

    public function applyImport(array $record): void
    {
        $this->sequence = $record['sequence'];
        $this->payloadHash = $record['hash'];
        $this->deleted = $record['deleted'];
        // Keep the last identity of a deleted workout for account-level suppressions.
        if ($record['deleted']) {
            return;
        }
        $this->startMs = $record['startMs'];
        $this->endMs = $record['endMs'];
        $this->modifiedMs = $record['modifiedMs'];
        $this->exerciseType = $record['exerciseType'] ?? null;
        $this->title = $record['title'] ?? null;
        $this->energyKcal = $record['energyKcal'] ?? null;
    }
}
