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
use Lemonade\Framework\Cache\Exception\CacheStorageException;
use Lemonade\Framework\Cache\Store\FileCacheItemPool;
use Lemonade\Framework\Core\Context\ApplicationContext;
use Lemonade\Framework\Core\Diagnostics\ExceptionLogger;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Filesystem\Contract\LockManagerInterface;
use Lemonade\Framework\Filesystem\Exception\FilesystemException;
use RuntimeException;
use Throwable;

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
    private const string KEY = 'cms.content-types.catalog.v2';

    private const string LOG_SOURCE = 'cms.content-types.catalog';

    private string $lockFile;

    public function __construct(
        private CacheManager $cache,
        private CacheConfig $config,
        private Database $database,
        private LockManagerInterface $locks,
        ApplicationContext $context,
        private ?ExceptionLogger $logger = null,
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

        try {
            /** @var array{version:string,catalog:StoredCatalog}|null $stored */
            $stored = $this->cache->get(self::KEY);
            if ($stored !== null && $stored['version'] === $this->version()) {
                return $stored['catalog'];
            }

            return $this->locks->lock($this->lockFile, function () use ($load): array {
                return $this->database->transaction(function () use ($load): array {
                    $version = $this->version();
                    /** @var array{version:string,catalog:StoredCatalog}|null $stored */
                    $stored = $this->cache->get(self::KEY);
                    if ($stored !== null && $stored['version'] === $version) {
                        return $stored['catalog'];
                    }

                    $catalog = $load();
                    $packed = [
                        'modules' => $catalog['modules'],
                        'fields' => array_map(self::packFields(...), $catalog['fields']),
                    ];
                    try {
                        if (!$this->cache->put(
                            self::KEY,
                            ['version' => $version, 'catalog' => $packed],
                            $this->config->fileStore()->ttl,
                        )) {
                            throw new CacheStorageException('Could not cache Content Type definitions.');
                        }
                    } catch (CacheStorageException $exception) {
                        $this->logger?->log($exception, self::LOG_SOURCE);
                    }

                    return $packed;
                });
            });
        } catch (CacheStorageException | FilesystemException $exception) {
            $this->logger?->log($exception, self::LOG_SOURCE);

            return $this->database->transaction($load);
        }
    }

    /**
     * Identifies the committed definitions even if the previous invalidation failed
     */
    private function version(): string
    {
        $revisions = $this->database->table('cms_content_type')
            ->select(['id', 'revision'])
            ->orderBy('id', 'ASC')
            ->getArray();

        return hash('sha256', serialize($revisions));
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
            try {
                $this->locks->lock($this->lockFile, function (): void {
                    if (!$this->cache->forget(self::KEY)) {
                        throw new RuntimeException('Could not delete the cached Content Type definitions.');
                    }
                });
            } catch (Throwable $exception) {
                $this->logger?->log($exception, self::LOG_SOURCE . '.invalidate');
            }
        });
    }
}
