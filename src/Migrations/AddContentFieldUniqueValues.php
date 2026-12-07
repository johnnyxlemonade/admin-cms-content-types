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
 * Adds optional uniqueness metadata to scalar dynamic field values
 */
final readonly class AddContentFieldUniqueValues implements MigrationInterface
{
    public static function identifier(): string
    {
        return '20261207120000_add_cms_content_field_unique_values';
    }

    public function up(Schema $schema): void
    {
        $schema->table('cms_content_field', static function (TableBlueprint $table): void {
            $table->boolean('unique_value')->default(0);
        });

        foreach (['cms_content_record_value', 'cms_content_record_translation_value'] as $tableName) {
            $schema->table($tableName, static function (TableBlueprint $table) use ($tableName): void {
                $table->binary('unique_value_hash', 32)->nullable();
                $table->unique(
                    'unique_value_hash',
                    $tableName === 'cms_content_record_value'
                        ? 'uq_cms_content_record_unique_value'
                        : 'uq_cms_content_translation_unique_value',
                );
            });
        }
    }
}
