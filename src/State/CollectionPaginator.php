<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\PaginatorInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;

readonly class CollectionPaginator
{
    public function __construct(private Pagination $pagination)
    {
    }

    public function paginate(QueryBuilder $queryBuilder, Operation $operation, array $context, \Closure $mapper): PaginatorInterface
    {
        [, $offset, $limit] = $this->pagination->getPagination($operation, $context);
        $queryBuilder->setFirstResult($offset)->setMaxResults($limit);

        return new MappedPaginator(new Paginator(new DoctrinePaginator($queryBuilder, fetchJoinCollection: false)), $mapper);
    }
}
