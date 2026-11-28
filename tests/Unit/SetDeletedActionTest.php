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

use Lemonade\Admin\Action\Exception\ModuleActionException;
use Lemonade\Cms\ContentTypes\Actions\SetDeletedAction;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies action feedback and translation of service failures into transport errors
 */
final class SetDeletedActionTest extends DefinitionServiceTestCase
{
    /**
     * Provides independent operation scenarios
     *
     * @return iterable<string,array{bool}>
     */
    public static function deniedOperations(): iterable
    {
        yield 'delete' => [true];
        yield 'restore' => [false];
    }

    /**
     * Returns the deletion message after a successful service operation
     */
    public function testDeleteReturnsTranslatedSuccess(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );
        $action = new SetDeletedAction($service, deleted: true);

        $result = $action->execute(7, []);

        self::assertTrue($result->successful());
        self::assertSame('content-types.actions.deleted', $result->messageKey());
    }

    /**
     * Returns the restoration message after a successful service operation
     */
    public function testRestoreReturnsTranslatedSuccess(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 0, 'deleted_at' => '2026-11-06 12:00:00',
            ],
        );
        $action = new SetDeletedAction($service, deleted: false);

        $result = $action->execute(7, []);

        self::assertTrue($result->successful());
        self::assertSame('content-types.actions.restored', $result->messageKey());
    }

    /**
     * Maps denied deletion and restoration to forbidden responses
     */
    #[DataProvider('deniedOperations')]
    public function testDeleteAndRestoreRequireManagement(bool $deleted): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );
        $action = new SetDeletedAction($service, deleted: $deleted);

        try {
            $action->execute(7, []);
            self::fail('Read-only user changed deletion state.');
        } catch (ModuleActionException $exception) {
            self::assertSame(403, $exception->status());
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }
}
