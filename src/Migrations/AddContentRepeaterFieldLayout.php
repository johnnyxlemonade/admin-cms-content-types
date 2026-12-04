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
 * Adds row grouping and column widths to repeatable child fields
 */
final readonly class AddContentRepeaterFieldLayout implements MigrationInterface
{
    /**
     * Returns the stable migration identifier
     */
    public static function identifier(): string
    {
        return '20261204100000_add_cms_content_repeater_field_layout';
    }

    /**
     * Adds optional layout metadata while preserving full-width legacy fields
     */
    public function up(Schema $schema): void
    {
        $schema->table('cms_content_repeater_field', static function (TableBlueprint $table): void {
            $table->unsignedInteger('row_id')->nullable();
            $table->unsignedInteger('span')->default(12);
            $table->index(['field_id', 'row_id', 'sort_order'], 'idx_cms_repeater_field_layout');
        });
    }
}
