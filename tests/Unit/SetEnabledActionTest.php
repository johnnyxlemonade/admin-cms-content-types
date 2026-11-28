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
use Lemonade\Cms\ContentTypes\Actions\SetEnabledAction;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies action feedback and translation of service failures into transport errors
 */
final class SetEnabledActionTest extends DefinitionServiceTestCase
{
    /**
     * Provides independent identity scenarios
     *
     * @return iterable<string,array{int|null}>
     */
    public static function missingIdentities(): iterable
    {
        yield 'no identity' => [null];
        yield 'unknown identity' => [7];
    }

    /**
     * Requests a page refresh after disabling a type
     */
    public function testDisableRequestsPageRefresh(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );
        $action = new SetEnabledAction($service, enabled: false);

        $result = $action->execute(7, []);

        self::assertTrue($result->refreshPage());
    }

    /**
     * Returns translated success and page refresh after enabling a type
     */
    public function testEnableActionRestoresAvailability(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 0, 'deleted_at' => null,
            ],
        );
        $action = new SetEnabledAction($service, enabled: true);

        $result = $action->execute(7, []);

        self::assertTrue($result->successful());
        self::assertSame('content-types.actions.enabled', $result->messageKey());
        self::assertTrue($result->refreshPage());
    }

    /**
     * Maps service authorization failure to a forbidden action response
     */
    public function testActionMapsPermissionDenialToForbidden(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );
        $action = new SetEnabledAction($service, enabled: false);

        try {
            $action->execute(7, []);
            self::fail('Read-only user changed availability.');
        } catch (ModuleActionException $exception) {
            self::assertSame(403, $exception->status());
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Maps missing action identities to a not-found response
     */
    #[DataProvider('missingIdentities')]
    public function testActionMapsMissingTypeToNotFound(?int $id): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
        );
        $action = new SetEnabledAction($service, enabled: false);

        try {
            $action->execute($id, []);
            self::fail('Missing type was accepted.');
        } catch (ModuleActionException $exception) {
            self::assertSame(404, $exception->status());
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }
}
