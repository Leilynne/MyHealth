<?php

declare(strict_types=1);

namespace App\State\WatchHeart;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\WatchHeartImportResource;
use App\Security\SecurityHelperTrait;
use App\WatchHeart\ImportValidator;
use App\WatchHeart\WatchHeartStorage;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<WatchHeartImportResource, WatchHeartImportResource>
 */
final readonly class WatchHeartImportProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(private Security $security, private ImportValidator $validator, private WatchHeartStorage $storage)
    {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /** @param WatchHeartImportResource $data */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): WatchHeartImportResource
    {
        $user = $this->getUserStrict();
        $batch = $this->validator->validate(['installationId' => $data->installationId, 'records' => $data->records]);
        $result = $this->storage->import($user->getId(), $batch);
        $output = new WatchHeartImportResource();
        $output->installationId = $result['installationId'];
        $output->acknowledged = $result['acknowledged'];
        $output->applied = $result['applied'];

        return $output;
    }
}
