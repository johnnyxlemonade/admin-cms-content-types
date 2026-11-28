<?php

declare(strict_types=1);

/*
 * This file is part of the Lemonade Framework.
 *
 * (c) Jan Mudrak <honzamudrak@gmail.com>
 *
 * This source file is licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lemonade\Cms\ContentTypes\Public\Internal;

/**
 * Carries the requested filters, search, ordering and page of a published selection
 *
 * @internal
 */
final readonly class PublishedRecordCriteria
{
    /**
     * Collects selection inputs without changing their validation timing
     *
     * @param array<string,string> $filters
     * @param array<string,int|list<int>> $relations
     * @param array<string,bool> $relationPresence
     * @param list<string> $searchFields
     * @param list<string> $searchRelations
     * @param array<string,list<PublishedRecordRangeBound>> $ranges
     */
    public function __construct(
        private array $filters = [],
        private array $relations = [],
        private array $relationPresence = [],
        private ?string $search = null,
        private array $searchFields = [],
        private array $searchRelations = [],
        private array $ranges = [],
        private ?string $sortBy = null,
        private string $sortDirection = 'desc',
        private int $page = 1,
        private int $perPage = 25,
        private ?string $tag = null,
    ) {}

    /**
     * Returns exact scalar filters indexed by field code
     *
     * @return array<string,string>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * Returns relation targets indexed by field code
     *
     * @return array<string,int|list<int>>
     */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /**
     * Returns required relation presence indexed by field code
     *
     * @return array<string,bool>
     */
    public function getRelationPresence(): array
    {
        return $this->relationPresence;
    }

    /**
     * Returns the requested search term
     */
    public function getSearch(): ?string
    {
        return $this->search;
    }

    /**
     * Returns scalar field codes included in search
     *
     * @return list<string>
     */
    public function getSearchFields(): array
    {
        return $this->searchFields;
    }

    /**
     * Returns relation field codes included in search
     *
     * @return list<string>
     */
    public function getSearchRelations(): array
    {
        return $this->searchRelations;
    }

    /**
     * Returns ordered range bounds indexed by field code
     *
     * @return array<string,list<PublishedRecordRangeBound>>
     */
    public function getRanges(): array
    {
        return $this->ranges;
    }

    /**
     * Returns the requested sort key
     */
    public function getSortBy(): ?string
    {
        return $this->sortBy;
    }

    /**
     * Returns the requested sort direction
     */
    public function getSortDirection(): string
    {
        return $this->sortDirection;
    }

    /**
     * Returns the requested page number
     */
    public function getPage(): int
    {
        return $this->page;
    }

    /**
     * Returns the requested page size
     */
    public function getPerPage(): int
    {
        return $this->perPage;
    }

    /**
     * Returns the optional tag filter
     */
    public function getTag(): ?string
    {
        return $this->tag;
    }
}
