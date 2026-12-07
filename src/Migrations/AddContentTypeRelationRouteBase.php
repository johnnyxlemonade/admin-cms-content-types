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

namespace Lemonade\Cms\ContentTypes\Migrations;

use Lemonade\Framework\Database\Migration\MigrationInterface;
use Lemonade\Framework\Database\Schema\Blueprint\TableBlueprint;
use Lemonade\Framework\Database\Schema\Schema;

/**
 * Adds the optional relation field used as the canonical route base
 */
final readonly class AddContentTypeRelationRouteBase implements MigrationInterface
{
    public static function identifier(): string
    {
        return '20261207102000_add_cms_content_type_relation_route_base';
    }

    public function up(Schema $schema): void
    {
        $schema->table('cms_content_type', static function (TableBlueprint $table): void {
            $table->unsignedBigInteger('route_base_relation_field_id')->nullable();
            $table->foreign('route_base_relation_field_id', 'fk_cms_content_type_route_base_relation_field')
                ->references('id')->on('cms_content_field')->restrictOnDelete()->restrictOnUpdate();
        });
    }
}
