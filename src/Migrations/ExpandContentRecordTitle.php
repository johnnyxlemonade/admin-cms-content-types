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
use Lemonade\Framework\Database\Schema\Enum\ColumnType;
use Lemonade\Framework\Database\Schema\Schema;

/**
 * Expands Content Type record titles for long bibliographic names
 */
final readonly class ExpandContentRecordTitle implements MigrationInterface
{
    public static function identifier(): string
    {
        return '20261207101000_expand_cms_content_record_title';
    }

    public function up(Schema $schema): void
    {
        $schema->table('cms_content_record_translation', static function (TableBlueprint $table): void {
            $table->modify('title', ColumnType::String, 255)->nullable();
        });
    }
}
