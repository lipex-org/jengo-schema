<?php

declare(strict_types=1);

namespace Jengo\Schema\Query\DTO;

final class QueryOptions
{
    public function __construct(
        public readonly ParamOptions $params = new ParamOptions(),
        public readonly SelectOptions $select = new SelectOptions(),
        public readonly PaginationOptions $pagination = new PaginationOptions(),
        public readonly array $derive = [],
        public readonly SortOptions $sort = new SortOptions(),
        public readonly SearchOptions $search = new SearchOptions(),
        public readonly ?bool $logger = null,
        public readonly bool $first = false,
        public readonly array $allowedCapabilities = ['pagination'],
        public readonly ?string $entityClass = null,
    ) {
    }

    /**
     * Returns a copy of these options with the pagination page overridden.
     */
    public function withPage(int $page): QueryOptions
    {
        return new QueryOptions(
            params: $this->params,
            select: $this->select,
            pagination: new PaginationOptions(
                limit: $this->pagination->limit,
                page: $page,
                linksMax: $this->pagination->linksMax,
                withQuery: $this->pagination->withQuery,
                group: $this->pagination->group,
                after: $this->pagination->after,
                clamp: $this->pagination->clamp,
                clampPage: $this->pagination->clampPage,
                clampForce: $this->pagination->clampForce,
                clamped: $this->pagination->clamped,
                requestedPage: $this->pagination->requestedPage,
            ),
            derive: $this->derive,
            sort: $this->sort,
            search: $this->search,
            logger: $this->logger,
            first: $this->first,
            allowedCapabilities: $this->allowedCapabilities,
            entityClass: $this->entityClass,
        );
    }
}
