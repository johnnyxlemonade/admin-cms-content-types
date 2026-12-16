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

namespace Lemonade\Cms\ContentTypes\Tests\Integration;

use InvalidArgumentException;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\File\FileReadModel;
use Lemonade\Admin\File\PublishedMediaInterface;
use Lemonade\Admin\Presentation\AdminFileUsageRegistry;
use Lemonade\Admin\Presentation\Models\AdminFileModel;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordProjection;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Record\RecordValues;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Image\Value\ImageFormat;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Image\ImageOriginalMetadata;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

/**
 * Verifies custom and system media ownership and public projection
 */
final class RecordMediaIntegrationTest extends TestCase
{
    private ?ContentTypesIntegrationEnvironment $environment = null;

    /**
     * Starts each scenario with a fresh dedicated schema and technical services
     */
    protected function setUp(): void
    {
        parent::setUp();

        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);

        $this->environment = new ContentTypesIntegrationEnvironment($translator);
        $this->environment->migrate();
    }

    /**
     * Removes this scenario's schema and releases its database connection
     */
    protected function tearDown(): void
    {
        if (isset($this->environment)) {
            $this->environment->close();
        }

        parent::tearDown();
    }

    /**
     * Keeps file identities outside scalar storage across field archival
     */
    public function testCustomMediaSurvivesDefinitionArchiveAndRestore(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();
        $driver = $this->getEnvironment()->getDriver();

        $id = $lifecycle->createDraft(7, 'cs');
        $files = new AdminFileModel($driver, new FileReadModel($driver));

        foreach (['image', 'gallery', 'file', 'files'] as $kind) {
            $fieldId = $definitions->saveField(
                $typeId,
                null,
                [
                    'name' => $kind,
                    'code' => $kind === 'image' ? 'thumbnail' : 'media_' . $kind,
                    'kind' => $kind,
                    'row_id' => $rowId,
                    'span' => 6,
                    'required' => 0,
                    'localized' => 0,
                    'sort_order' => 100,
                ],
            );
            $field = array_column($definitions->fields($typeId), null, 'id')[$fieldId];
            $usage = $fieldTypes->mediaDefinition($module->code(), $field);

            self::assertNotNull($usage);

            $fileId = $files->createIdentity($module->code(), $id, $usage->usage(), $usage->kind());

            if ($kind === 'image') {
                $files->updateImageSource(
                    $fileId,
                    'custom-asset',
                    'custom-version',
                    'images/test/custom.png',
                    new ImageOriginalMetadata('custom.png', ImageFormat::Png, 10, 1, 1),
                );
            }

            $freshValues = new RecordValues(
                $module,
                $definitions,
                new RecordModel($database, $fieldTypes),
                $fieldTypes,
                $validation,
                new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
            );

            self::assertArrayNotHasKey('field_' . $fieldId, $freshValues->editorValues($id, 'cs'));
            self::assertNotContains($fieldId, array_column($freshValues->scalarFields(), 'id'));

            foreach (['2026-11-09 00:00:00', null] as $archivedAt) {
                $definitions->saveField(
                    $typeId,
                    $fieldId,
                    [
                        'name' => 'Renamed',
                        'span' => 12,
                        'sort_order' => 101,
                        'archived_at' => $archivedAt,
                    ],
                );
                $reloaded = array_column($definitions->fields($typeId), null, 'id')[$fieldId];

                self::assertSame($archivedAt === null, $fieldTypes->mediaDefinition($module->code(), $reloaded) !== null);
                self::assertSame([$fileId], array_column($files->listForEntity($module->code(), $id, $usage->usage()), 'id'));
            }

            self::assertSame(0, $database->table('cms_content_record_value')->where('field_id', $fieldId)->countAllResults());
            self::assertSame(
                0,
                $database->table('cms_content_record_translation_value')->where('field_id', $fieldId)->countAllResults(),
            );
        }
    }

    /**
     * Keeps media identity and ordering while capabilities are toggled
     */
    public function testSystemMediaCapabilitiesPreserveFilesAndOrdering(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);

        $driver = $this->getEnvironment()->getDriver();

        $id = $lifecycle->createDraft(7, 'cs');
        $files = new AdminFileModel($driver, new FileReadModel($driver));
        $thumbnailId = $files->createIdentity($module->code(), $id, 'thumbnail', 'image');
        $files->updateImageSource(
            $thumbnailId,
            'first-asset',
            'first-version',
            'images/test/first.png',
            new ImageOriginalMetadata('first.png', ImageFormat::Png, 10, 1, 1),
        );
        $files->updateImageSource(
            $thumbnailId,
            'second-asset',
            'second-version',
            'images/test/second.png',
            new ImageOriginalMetadata('second.png', ImageFormat::Png, 12, 2, 2),
        );

        self::assertSame([$thumbnailId], array_column($files->listForEntity($module->code(), $id, 'thumbnail'), 'id'));
        self::assertSame('second-version', $files->listForEntity($module->code(), $id, 'thumbnail')[0]['source_version']);

        $galleryIds = [
            $files->createIdentity($module->code(), $id, 'gallery', 'image'),
            $files->createIdentity($module->code(), $id, 'gallery', 'image'),
        ];
        $files->updateImageSource(
            $galleryIds[0],
            'gallery-first',
            'first-version',
            'images/test/gallery-first.png',
            new ImageOriginalMetadata('first.png', ImageFormat::Png, 10, 1, 1),
        );
        $files->updateImageSource(
            $galleryIds[1],
            'gallery-second',
            'second-version',
            'images/test/gallery-second.png',
            new ImageOriginalMetadata('second.png', ImageFormat::Png, 10, 1, 1),
        );
        $attachmentIds = [
            $files->createFile($module->code(), $id, 'attachment', 'one.pdf', 'pdf', 'application/pdf', 10, 'test/one.pdf'),
            $files->createFile($module->code(), $id, 'attachment', 'two.pdf', 'pdf', 'application/pdf', 20, 'test/two.pdf'),
        ];
        $files->reorder($module->code(), $id, 'attachment', array_reverse($attachmentIds));

        self::assertSame(
            array_reverse($attachmentIds),
            array_column($files->listForEntity($module->code(), $id, 'attachment'), 'id'),
        );

        foreach ([
            [false, false, false],
            [true, false, false],
            [false, true, false],
            [false, false, true],
            [true, true, false],
            [true, false, true],
            [false, true, true],
            [true, true, true],
            [false, false, false],
            [true, true, true],
        ] as $position => [$thumbnailEnabled, $galleryEnabled, $attachmentsEnabled]) {
            $definitions->updateType(
                $typeId,
                [
                    'thumbnail_enabled' => (int) $thumbnailEnabled,
                    'gallery_enabled' => (int) $galleryEnabled,
                    'attachments_enabled' => (int) $attachmentsEnabled,
                ],
                (int) $this->row($definitions->type($typeId))['revision'],
            );
            $currentModule = (new DefinitionModel($database))->modules()[0];
            $usages = new AdminFileUsageRegistry();
            $usages->registerCapabilities($currentModule->code(), $currentModule->fileCapabilities());

            foreach ([
                'thumbnail' => $thumbnailEnabled,
                'gallery' => $galleryEnabled,
                'attachment' => $attachmentsEnabled,
            ] as $usage => $allowed) {
                try {
                    $usages->require($currentModule->code(), $usage);

                    self::assertTrue($allowed);
                } catch (OutOfBoundsException) {
                    self::assertFalse($allowed);
                }
            }

            self::assertSame([$thumbnailId], array_column($files->listForEntity($module->code(), $id, 'thumbnail'), 'id'));
            self::assertSame($galleryIds, array_column($files->listForEntity($module->code(), $id, 'gallery'), 'id'));
            self::assertSame(
                array_reverse($attachmentIds),
                array_column($files->listForEntity($module->code(), $id, 'attachment'), 'id'),
            );
        }

        $files->remove($attachmentIds[0]);
        $files->remove($thumbnailId);

        self::assertSame([], $files->listForEntity($module->code(), $id, 'thumbnail'));
        self::assertSame([$attachmentIds[1]], array_column($files->listForEntity($module->code(), $id, 'attachment'), 'id'));
        self::assertSame($galleryIds, array_column($files->listForEntity($module->code(), $id, 'gallery'), 'id'));
    }

    /**
     * Projects separate system and custom media collections into published records
     */
    public function testPublicMediaSeparatesSystemAndCustomUsages(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $driver = $this->getEnvironment()->getDriver();

        $id = $lifecycle->createDraft(7, 'cs');
        $files = new AdminFileModel($driver, new FileReadModel($driver));

        $definitions->updateType($typeId, [
            'thumbnail_enabled' => 1,
            'gallery_enabled' => 1,
            'attachments_enabled' => 1,
        ], 1);
        $fieldId = $definitions->saveField($typeId, null, [
            'name' => 'Custom thumbnail',
            'code' => 'thumbnail',
            'kind' => 'image',
            'row_id' => $rowId,
        ]);
        $galleryFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Custom gallery',
            'code' => 'media_gallery',
            'kind' => 'gallery',
            'row_id' => $rowId,
        ]);
        $customId = $files->createIdentity($module->code(), $id, 'field_' . $fieldId, 'image');
        $files->updateImageSource($customId, 'custom-asset', 'v1', 'images/test/custom.png', new ImageOriginalMetadata('custom.png', ImageFormat::Png, 10, 1, 1));
        $files->createIdentity($module->code(), $id, 'field_' . $galleryFieldId, 'image');
        $galleryId = $files->createIdentity($module->code(), $id, 'gallery', 'image');
        $files->updateImageSource($galleryId, 'gallery-asset', 'v1', 'images/test/gallery.png', new ImageOriginalMetadata('gallery.png', ImageFormat::Png, 10, 1, 1));
        $secondGalleryId = $files->createIdentity($module->code(), $id, 'gallery', 'image');
        $files->updateImageSource(
            $secondGalleryId,
            'second-gallery-asset',
            'v1',
            'images/test/second-gallery.png',
            new ImageOriginalMetadata('second.png', ImageFormat::Png, 10, 1, 1),
        );
        $attachmentId = $files->createFile($module->code(), $id, 'attachment', 'one.pdf', 'pdf', 'application/pdf', 10, 'test/one.pdf');
        $removedAttachmentId = $files->createFile(
            $module->code(),
            $id,
            'attachment',
            'removed.pdf',
            'pdf',
            'application/pdf',
            10,
            'test/removed.pdf',
        );
        $removedThumbnailId = $files->createIdentity($module->code(), $id, 'thumbnail', 'image');
        $files->updateImageSource(
            $removedThumbnailId,
            'removed-thumbnail-asset',
            'v1',
            'images/test/removed-thumbnail.png',
            new ImageOriginalMetadata('removed.png', ImageFormat::Png, 10, 1, 1),
        );
        $files->remove($removedAttachmentId);
        $files->remove($removedThumbnailId);

        $input = [
            'locale' => 'cs',
            'title' => 'Media',
            'publication_state' => '2',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $locale = PublicLocaleResolution::route('cs', 'cs', '');
        $record = $this->getEnvironment()->createPublicReader()->record('integration', $id, $locale);

        self::assertNotNull($record);
        self::assertInstanceOf(PublishedMediaInterface::class, $record);
        self::assertNull($record->getThumbnail());
        self::assertSame(
            [$galleryId, $secondGalleryId],
            array_map(static fn($file): int => $file->id(), $record->getGallery()),
        );
        self::assertSame([$attachmentId], array_map(static fn($file): int => $file->id(), $record->getAttachments()));
        self::assertSame([$customId], array_map(static fn($file): int => $file->id(), $record->getFieldFiles('thumbnail')));
        self::assertSame([], $record->getFieldFiles('media_gallery'));

        $thumbnailId = $files->createIdentity($module->code(), $id, 'thumbnail', 'image');
        $files->updateImageSource($thumbnailId, 'replacement', 'v2', 'images/test/thumbnail.png', new ImageOriginalMetadata('thumbnail.png', ImageFormat::Png, 12, 2, 2));

        $reader = $this->getEnvironment()->createPublicReader();
        $card = $reader->items('integration', $locale, new PublishedRecordProjection([], thumbnail: true))[0];
        self::assertSame($thumbnailId, $card->getThumbnail()?->id());
        self::assertSame([], $card->getGallery());
        self::assertSame([], $card->getAttachments());
        self::assertNull($reader->items('integration', $locale, new PublishedRecordProjection([]))[0]->getThumbnail());
        $detail = $reader->record('integration', $id, $locale);
        self::assertNotNull($detail);
        self::assertCount(2, $detail->getGallery());
        self::assertSame($attachmentId, $detail->getAttachments()[0]->id());
        $this->expectException(InvalidArgumentException::class);
        $record->getFieldFiles('missing');
    }

    /**
     * Requires the database row being asserted
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    private function row(?array $row): array
    {
        self::assertNotNull($row);

        return $row;
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
