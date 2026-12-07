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
 * Adds optional organizational tabs to the dynamic field layout
 */
final readonly class AddContentLayoutTabs implements MigrationInterface
{
    public static function identifier(): string
    {
        return '20261207110000_add_cms_content_layout_tabs';
    }

    public function up(Schema $schema): void
    {
        $schema->create('cms_content_layout_tab', static function (TableBlueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('type_id');
            $table->string('name', 180);
            $table->unsignedInteger('sort_order');
            $table->unique(['id', 'type_id'], 'uq_cms_layout_tab_type');
            $table->index(['type_id', 'sort_order'], 'idx_cms_layout_tab_order');
            $table->foreign('type_id', 'fk_cms_layout_tab_type')->references('id')->on('cms_content_type')->restrictOnDelete()->restrictOnUpdate();
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
        });

        $schema->table('cms_content_layout_row', static function (TableBlueprint $table): void {
            $table->unsignedBigInteger('tab_id')->nullable();
            $table->index(['type_id', 'tab_id', 'sort_order'], 'idx_cms_layout_row_tab_order');
            $table->foreign(['tab_id', 'type_id'], 'fk_cms_layout_row_tab')
                ->references(['id', 'type_id'])->on('cms_content_layout_tab')->restrictOnDelete()->restrictOnUpdate();
        });
    }
}
