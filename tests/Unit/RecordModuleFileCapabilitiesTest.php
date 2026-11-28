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

use Lemonade\Admin\Presentation\AdminFilePresentation;
use Lemonade\Admin\Presentation\AdminFileUsageRegistry;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies enabled system media usages independently of their rendering
 */
final class RecordModuleFileCapabilitiesTest extends TestCase
{
    /**
     * Provides all combinations of independently enabled system media
     *
     * @return iterable<string,array{bool,bool,bool}>
     */
    public static function mediaCombinations(): iterable
    {
        yield 'none' => [false, false, false];
        yield 'thumbnail' => [true, false, false];
        yield 'gallery' => [false, true, false];
        yield 'attachments' => [false, false, true];
        yield 'thumbnail and gallery' => [true, true, false];
        yield 'thumbnail and attachments' => [true, false, true];
        yield 'gallery and attachments' => [false, true, true];
        yield 'all' => [true, true, true];
    }

    /**
     * Registers only enabled usages with their upload cardinality and profile
     */
    #[DataProvider('mediaCombinations')]
    public function testRegistersEnabledSystemMedia(bool $thumbnail, bool $gallery, bool $attachments): void
    {
        $module = new RecordModule(
            1,
            'Type',
            'type',
            true,
            galleryEnabled: $gallery,
            attachmentsEnabled: $attachments,
            thumbnailEnabled: $thumbnail,
        );
        $usages = new AdminFileUsageRegistry();
        $usages->registerCapabilities($module->code(), $module->fileCapabilities());

        foreach (['thumbnail' => $thumbnail, 'gallery' => $gallery, 'attachment' => $attachments] as $usage => $enabled) {
            try {
                $fileUsage = $usages->require($module->code(), $usage);
                self::assertTrue($enabled);
                self::assertSame($usage, $fileUsage->usage());
                self::assertSame($usage !== 'thumbnail', $fileUsage->multiple());
                self::assertSame($usage !== 'thumbnail', $fileUsage->sortable());

                if ($usage === 'thumbnail') {
                    self::assertSame('image', $fileUsage->kind());
                    self::assertSame('admin-image', $fileUsage->profile());
                    self::assertSame(AdminFilePresentation::Landscape, $fileUsage->presentation());
                }
            } catch (OutOfBoundsException) {
                self::assertFalse($enabled);
            }
        }
    }
}
