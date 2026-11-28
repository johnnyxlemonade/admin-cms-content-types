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

use Lemonade\Admin\Http\Middleware\AdminAuthenticationMiddleware;
use Lemonade\Admin\Routing\AdminRouteRegistrarInterface;
use Lemonade\Framework\Routing\ControllerAction;
use Lemonade\Framework\Routing\Router;

/**
 * Registers the authenticated relation option endpoint
 */
final readonly class RelationOptionsRouteRegistrar implements AdminRouteRegistrarInterface
{
    public function id(): string
    {
        return 'cms.content-types.relation-options';
    }

    public function priority(): int
    {
        return 350;
    }

    public function registerRoutes(Router $router): void
    {
        $router->getNamed(
            name: 'admin.cms.content-types.relation-options',
            path: '/cms/content-types/relation-options',
            action: ControllerAction::for(RelationOptionsController::class, 'index'),
        )->middleware(AdminAuthenticationMiddleware::class);
    }
}
