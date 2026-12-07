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

namespace Lemonade\Cms\ContentTypes\Tests\Unit;

use Lemonade\Admin\Audit\AuditLogWriterInterface;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Admin\Auth\LocalAdminPrincipal;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\Event\DomainEvent;
use Lemonade\Admin\Event\DomainEventDispatcher;
use Lemonade\Admin\Event\TransactionalEventProcessor;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Cms\ContentTypes\DefinitionService;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Framework\Database\Connection\ConnectionInterface;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;
use Lemonade\Framework\Database\DatabaseResultInterface;
use Psr\Log\NullLogger;

/**
 * Composes definition services with observable database and audit boundaries
 */
abstract class DefinitionServiceTestCase extends DefinitionTestCase
{
    /**
     * @var list<array{sql:string,bindings:array<mixed>|false}>
     */
    protected array $writes = [];

    /**
     * @var list<DomainEvent>
     */
    protected array $audits = [];

    /**
     * Supplies explicit persisted rows and permissions without simulating transactional storage
     *
     * @param list<string> $permissions
     * @param array{id:int,code:string,name:string,sort_order:int,revision:int,enabled:int,deleted_at:string|null,route_base_relation_field_id?:int|null}|null $type
     * @param list<array<string,mixed>> $fields
     * @param list<array<string,mixed>> $layoutRows
     */
    protected function createService(
        array $permissions,
        ?array $type = null,
        array $fields = [],
        array $layoutRows = [],
    ): DefinitionService {
        $type = $type === null ? null : $type + ['route_base_relation_field_id' => null];
        $fields = array_map(
            static fn(array $field): array => $field + ['row_id' => null],
            $fields,
        );
        $driver = self::createStub(DatabaseDriverInterface::class);
        $driver->method('protect_identifiers')->willReturnArgument(0);
        $driver->method('escape')->willReturnArgument(0);
        $driver->method('query')->willReturnCallback(function (string $sql, array|false $bindings) use ($type, $fields, $layoutRows): DatabaseResultInterface {
            $rows = [];

            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'DELETE')) {
                $this->writes[] = ['sql' => $sql, 'bindings' => $bindings];
            } elseif ($type !== null) {
                if (str_contains($sql, 'FROM cms_content_type')) {
                    $rows = [$type];

                    if ($type['deleted_at'] !== null && str_contains($sql, 'deleted_at IS NULL')) {
                        $rows = [];
                    }
                } elseif (str_contains($sql, 'FROM cms_content_field ')) {
                    $rows = $fields;
                } elseif (str_contains($sql, 'FROM cms_content_layout_row')) {
                    $rows = $layoutRows;
                }
            }

            $result = self::createStub(DatabaseResultInterface::class);
            $result->method('result_array')->willReturn($rows);
            $result->method('row_array')->willReturn($rows[0] ?? null);

            return $result;
        });

        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('select')->willReturnCallback(static function (string $sql) use ($permissions): array {
            if (!str_contains($sql, 'SELECT DISTINCT p.code')) {
                return [];
            }

            return array_map(static fn(string $code): array => ['code' => $code, 'module_code' => 'cms.content-types', 'name_key' => $code], $permissions);
        });
        $connection->method('lastInsertId')->willReturn(41);

        // Executes orchestration only; rollback is covered by the database integration suite
        $connection->method('transaction')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $database = new Database($connection, $driver);

        $principals = self::createStub(CurrentPrincipalProviderInterface::class);
        $user = new AuthenticatedUser(1, 'admin@example.test');
        $principals->method('currentUser')->willReturn($user);
        $principals->method('currentPrincipal')->willReturn(new LocalAdminPrincipal($user));

        $audit = self::createStub(AuditLogWriterInterface::class);
        $audit->method('record')->willReturnCallback(function (DomainEvent $event): void {
            $this->audits[] = $event;
        });

        return new DefinitionService(
            new DefinitionModel($database),
            $this->validation(),
            $this->types(),
            new TransactionalEventProcessor($database, $audit, new DomainEventDispatcher(new NullLogger())),
            new LocalActorGuard($principals),
            new AuthorizationService($principals, $database),
        );
    }
}
