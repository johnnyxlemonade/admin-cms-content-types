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

namespace Lemonade\Cms\ContentTypes\Actions;

use Lemonade\Admin\Action\Contract\ModuleActionHandlerInterface;
use Lemonade\Admin\Action\Exception\ModuleActionException;
use Lemonade\Admin\Action\ModuleActionResult;
use Lemonade\Admin\Editor\Exception\EditorCapabilityException;
use Lemonade\Admin\Editor\Exception\EditorEntityNotFoundException;
use Lemonade\Admin\Http\AdminErrorCode;
use Lemonade\Admin\Identity\LocalActorRequiredException;
use Lemonade\Cms\ContentTypes\DefinitionService;
use Lemonade\Framework\Http\HttpStatus;

final readonly class SetDeletedAction implements ModuleActionHandlerInterface
{
    public function __construct(private DefinitionService $definitions, private bool $deleted) {}

    public function execute(?int $id, array $payload): ModuleActionResult
    {
        if ($id === null) {
            throw new ModuleActionException(HttpStatus::NOT_FOUND, AdminErrorCode::NOT_FOUND, 'Content type not found.');
        }
        try {
            $this->definitions->setDeleted($id, $this->deleted);
        } catch (EditorCapabilityException $exception) {
            throw new ModuleActionException($exception->statusCode(), $exception->error(), $exception->getMessage());
        } catch (EditorEntityNotFoundException $exception) {
            throw new ModuleActionException(HttpStatus::NOT_FOUND, AdminErrorCode::NOT_FOUND, $exception->getMessage());
        } catch (LocalActorRequiredException $exception) {
            throw new ModuleActionException(HttpStatus::FORBIDDEN, AdminErrorCode::LOCAL_ACTOR_REQUIRED, $exception->getMessage());
        }

        return ModuleActionResult::success(
            $this->deleted ? 'content-types.actions.deleted' : 'content-types.actions.restored',
            refreshPage: true,
        );
    }
}
