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
 * Adds independently configurable system content capabilities
 */
final readonly class AddContentTypeOptionalSystemFeatures implements MigrationInterface
{
    public static function identifier(): string
    {
        return '20261207100000_add_cms_content_type_optional_system_features';
    }

    public function up(Schema $schema): void
    {
        $schema->table('cms_content_type', static function (TableBlueprint $table): void {
            $table->boolean('canonical_url_enabled')->default(1);
            $table->boolean('seo_enabled')->default(1);
            $table->boolean('display_settings_enabled')->default(1);
        });
    }
}
