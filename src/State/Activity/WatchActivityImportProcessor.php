<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\WatchActivityImportResource;
use App\Entity\User;
use App\Repository\WatchActivityRecordRepository;
use App\Security\SecurityHelperTrait;
use App\WatchActivity\ActivityImportValidator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @implements ProcessorInterface<WatchActivityImportResource, WatchActivityImportResource> */
final readonly class WatchActivityImportProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private EntityManagerInterface $em,
        private WatchActivityRecordRepository $records,
        private ActivityImportValidator $validator,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /** @param WatchActivityImportResource $data */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): WatchActivityImportResource {
        $userId = $this->getUserStrict()->getId();
        $batch = $this->validator->validate($data->installationId, $data->records);

        return $this->em->wrapInTransaction(function () use ($userId, $batch, $data): WatchActivityImportResource {
            // Serialize imports and user deletions across this account, including new phone copies.
            $this->em->find(User::class, $userId, LockMode::PESSIMISTIC_WRITE);
            $out = new WatchActivityImportResource();
            $out->installationId = $data->installationId;
            foreach ($batch as $record) {
                $stored = $this->records->lockForImport($userId, $data->installationId, $record);
                $out->acknowledged[] = [
                    'kind' => $record['kind'],
                    'recordId' => $record['recordId'],
                    'sequence' => $record['sequence'],
                ];
                if ($stored->getSequence() > $record['sequence']) {
                    continue;
                }
                if ($stored->getSequence() === $record['sequence']) {
                    if ($stored->getPayloadHash() !== $record['hash']) {
                        throw new ConflictHttpException('A sequence was reused with different content.');
                    }
                    continue;
                }
                $stored->applyImport($record);
                if (
                    'exercise' === $record['kind']
                    && !$record['deleted']
                    && $this->records->suppressed($stored, $userId)
                ) {
                    $stored->hide();
                }
                ++$out->applied;
            }

            return $out;
        });
    }
}
