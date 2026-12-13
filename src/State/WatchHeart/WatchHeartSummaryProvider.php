<?php

declare(strict_types=1);

namespace App\State\WatchHeart;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\WatchHeartSummaryResource;
use App\Security\SecurityHelperTrait;
use App\WatchHeart\WatchHeartStorage;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProviderInterface<WatchHeartSummaryResource>
 */
final readonly class WatchHeartSummaryProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(private Security $security, private WatchHeartStorage $storage)
    {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): WatchHeartSummaryResource
    {
        $user = $this->getUserStrict();
        $filters = $context['filters'] ?? [];
        $from = $this->queryInteger($filters, 'fromMs', 946684800000, 253402300799999);
        $to = $this->queryInteger($filters, 'toMs', $from + 1, $from + 366 * 86400000);
        $points = $this->queryInteger($filters, 'maxPoints', 16, 1000, 512);
        $source = $filters['sourcePackage'] ?? null;
        if (null !== $source && (!\is_string($source) || \strlen($source) > 255 || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D', $source))) {
            throw new BadRequestHttpException('Invalid sourcePackage.');
        }

        return new WatchHeartSummaryResource(...$this->storage->summary($user->getId(), $from, $to, $points, $source));
    }

    private function queryInteger(array $filters, string $name, int $min, int $max, ?int $default = null): int
    {
        $raw = $filters[$name] ?? null;
        if (null === $raw && null !== $default) {
            return $default;
        }
        if (null === $raw || !\is_string($raw) || !ctype_digit($raw) || false === ($value = filter_var($raw, FILTER_VALIDATE_INT)) || $value < $min || $value > $max) {
            throw new BadRequestHttpException('Invalid '.$name.'.');
        }

        return $value;
    }
}
