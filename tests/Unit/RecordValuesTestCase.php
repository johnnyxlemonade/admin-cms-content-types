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

use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Record\RecordValues;
use Lemonade\Framework\Database\Connection\ConnectionInterface;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;
use Lemonade\Framework\Database\DatabaseResultInterface;

/**
 * Builds real record value services over explicitly supplied database rows
 */
abstract class RecordValuesTestCase extends DefinitionTestCase
{
    /**
     * Supplies field metadata without creating records or choosing validation rules
     *
     * @param list<array<string,mixed>> $fields
     * @param list<array<string,mixed>> $options
     */
    protected function createRecordValues(RecordModule $module, array $fields, array $options = []): RecordValues
    {
        $types = $this->types();
        $fields = array_map(static fn(array $field): array => $field + $types->emptyValues(), $fields);
        $driver = self::createStub(DatabaseDriverInterface::class);
        $driver->method('protect_identifiers')->willReturnArgument(0);
        $driver->method('escape')->willReturnArgument(0);
        $driver->method('query')->willReturnCallback(function (string $sql) use ($fields, $options, $module): DatabaseResultInterface {
            $rows = [];

            if (str_contains($sql, 'FROM cms_content_field ')) {
                $rows = $fields;
            } elseif (str_contains($sql, 'FROM cms_content_field_option ')) {
                $rows = $options;
            } elseif (str_contains($sql, 'FROM cms_content_type ')) {
                $rows = [['id' => $module->id(), 'enabled' => (int) $module->enabled()]];
            }

            $result = self::createStub(DatabaseResultInterface::class);
            $result->method('result_array')->willReturn($rows);
            $result->method('row_array')->willReturn($rows[0] ?? null);

            return $result;
        });
        $database = new Database(self::createStub(ConnectionInterface::class), $driver);

        return new RecordValues(
            $module,
            new DefinitionModel($database),
            new RecordModel($database, $types),
            $types,
            $this->fieldValidation(),
            new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
        );
    }
}
