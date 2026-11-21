<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\State\Pagination\PaginatorInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * @implements PaginatorInterface<object>
 */
#[Exclude]
readonly class MappedPaginator implements PaginatorInterface, \IteratorAggregate
{
    public function __construct(private PaginatorInterface $paginator, private \Closure $mapper)
    {
    }

    public function getCurrentPage(): float
    {
        return $this->paginator->getCurrentPage();
    }

    public function getLastPage(): float
    {
        return $this->paginator->getLastPage();
    }

    public function getItemsPerPage(): float
    {
        return $this->paginator->getItemsPerPage();
    }

    public function getTotalItems(): float
    {
        return $this->paginator->getTotalItems();
    }

    public function count(): int
    {
        return count($this->paginator);
    }

    public function getIterator(): \Traversable
    {
        foreach ($this->paginator as $entity) {
            yield ($this->mapper)($entity);
        }
    }
}
