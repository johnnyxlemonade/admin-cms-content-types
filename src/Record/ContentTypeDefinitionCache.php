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

use Closure;
use Lemonade\Framework\Cache\CacheManager;
use Lemonade\Framework\Cache\Config\CacheConfig;
use Lemonade\Framework\Cache\Store\FileCacheItemPool;
use Lemonade\Framework\Core\Context\ApplicationContext;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Filesystem\Contract\LockManagerInterface;
use RuntimeException;

/**
 * Shares definition metadata across requests in the installation's file cache
 *
 * @internal
 * @phpstan-type FieldRows list<array<string,mixed>>
 * @phpstan-type Catalog array{modules:list<RecordModule>,fields:array<int,FieldRows>}
 * @phpstan-type StoredCatalog array{modules:list<RecordModule>,fields:array<int,string>}
 */
final readonly class ContentTypeDefinitionCache
{
    private const string KEY = 'cms.content-types.catalog.v1';

    private string $lockFile;

    public function __construct(
        private CacheManager $cache,
        private CacheConfig $config,
        private Database $database,
        private LockManagerInterface $locks,
        ApplicationContext $context,
    ) {
        $this->lockFile = $context->resolveWritablePath('locks/content-type-definitions.lock');
    }

    /**
     * Reads hits without locking and publishes a consistent database snapshot on a miss
     *
     * @param Closure():Catalog $load
     * @return Catalog|StoredCatalog
     */
    public function remember(Closure $load): array
    {
        if (!$this->cache->pool() instanceof FileCacheItemPool || $this->database->connection()->inTransaction()) {
            return $load();
        }

        /** @var StoredCatalog|null $catalog */
        $catalog = $this->cache->get(self::KEY);
        if ($catalog !== null) {
            return $catalog;
        }

        return $this->locks->lock($this->lockFile, fn(): array => $this->cache->remember(
            self::KEY,
            $this->config->fileStore()->ttl,
            function () use ($load): array {
                $catalog = $this->database->transaction($load);

                return [
                    'modules' => $catalog['modules'],
                    'fields' => array_map(self::packFields(...), $catalog['fields']),
                ];
            },
        ));
    }

    /**
     * Stores the common SQL projection's column names once per type
     *
     * @param FieldRows $fields
     */
    private static function packFields(array $fields): string
    {
        return json_encode([
            array_keys($fields[0] ?? []),
            array_map(array_values(...), $fields),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Restores the original named rows, including nested options and repeater children
     *
     * @return FieldRows
     */
    public static function unpackFields(string $fields): array
    {
        /** @var array{list<string>,list<list<mixed>>} $projection */
        $projection = json_decode($fields, true, flags: JSON_THROW_ON_ERROR);
        [$columns, $values] = $projection;

        return array_map(static fn(array $row): array => array_combine($columns, $row), $values);
    }

    /**
     * Orders committed invalidations after any cold reader already building the previous snapshot
     */
    public function invalidateAfterCommit(): void
    {
        if (!$this->cache->pool() instanceof FileCacheItemPool) {
            return;
        }
        $this->database->afterCommit(function (): void {
            $this->locks->lock($this->lockFile, function (): void {
                if (!$this->cache->forget(self::KEY)) {
                    throw new RuntimeException('Could not invalidate Content Type definitions.');
                }
            });
        });
    }
}
