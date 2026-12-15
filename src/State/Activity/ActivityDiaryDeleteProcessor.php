<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Repository\ExerciseSessionRepository;
use App\Repository\WatchActivityRecordRepository;
use App\Security\SecurityHelperTrait;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/** @implements ProcessorInterface<mixed, void> */
final readonly class ActivityDiaryDeleteProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private EntityManagerInterface $em,
        private ExerciseSessionRepository $manual,
        private WatchActivityRecordRepository $watch,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): void {
        $user = $this->getUserStrict()->getId();
        $id = (int) $uriVariables['id'];
        $this->em->wrapInTransaction(function () use ($user, $id, $uriVariables): void {
            $this->em->find(User::class, $user, LockMode::PESSIMISTIC_WRITE);
            if ('manual' === $uriVariables['source']) {
                $this->em->remove($this->manual->findByIdAndUserId($id, $user));
            } else {
                $this->watch->hideWorkout($this->watch->findWorkout($user, $id), $user);
            }
        });
    }
}
