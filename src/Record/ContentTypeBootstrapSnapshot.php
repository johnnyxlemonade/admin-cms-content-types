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

namespace Lemonade\Cms\ContentTypes\Record;

/**
 * Shares one catalog between models and Admin contributions within a single runtime scope
 *
 * Each scope captures one catalog on first access
 *
 * @phpstan-import-type FieldRows from ContentTypeDefinitionCache
 * @phpstan-import-type Catalog from ContentTypeDefinitionCache
 * @phpstan-import-type StoredCatalog from ContentTypeDefinitionCache
 */
final class ContentTypeBootstrapSnapshot
{
    /** @var list<RecordModule>|null */
    private ?array $modules = null;

    /** @var array<int,FieldRows|string> */
    private array $fields = [];

    /** @var (\Closure():(Catalog|StoredCatalog))|null */
    private ?\Closure $loader = null;

    private bool $loading = false;

    private ?\Throwable $failure = null;

    /**
     * Defers database-backed catalog loading until its first runtime consumer
     *
     * @param \Closure():(Catalog|StoredCatalog) $loader
     */
    public function defer(\Closure $loader): void
    {
        if ($this->modules !== null || $this->loader !== null || $this->loading || $this->failure !== null) {
            throw new \LogicException('Content Type bootstrap snapshot is already configured.');
        }

        $this->loader = $loader;
    }

    /** @return list<RecordModule> */
    public function modules(): array
    {
        $this->load();

        return $this->modules ?? throw new \LogicException('Content Type snapshot was not loaded.');
    }

    /**
     * Expands only requested types; Admin registration consumes the full catalog
     *
     * @param list<int>|null $typeIds
     * @return array<int,FieldRows>
     */
    public function fields(?array $typeIds = null): array
    {
        $this->load();

        $result = [];
        foreach ($typeIds ?? array_keys($this->fields) as $id) {
            $fields = $this->fields[$id] ?? null;
            if ($fields === null) {
                continue;
            }
            if (is_string($fields)) {
                $fields = ContentTypeDefinitionCache::unpackFields($fields);
                $this->fields[$id] = $fields;
            }
            $result[$id] = $fields;
        }

        return $result;
    }

    /**
     * Materializes the catalog once and reuses it for the rest of the request
     */
    private function load(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->modules !== null) {
            return;
        }
        if ($this->loading || $this->loader === null) {
            throw new \LogicException('Content Type snapshot is loading or has not been configured.');
        }

        $this->loading = true;
        try {
            $snapshot = ($this->loader)();
            $this->modules = $snapshot['modules'];
            $this->fields = $snapshot['fields'];
        } catch (\Throwable $failure) {
            $this->failure = $failure;
            throw $failure;
        } finally {
            $this->loading = false;
            $this->loader = null;
        }
    }
}
