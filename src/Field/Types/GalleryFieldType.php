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

namespace Lemonade\Cms\ContentTypes\Field\Types;

use Lemonade\Admin\Editor\AdminEditor\Field\AdminEditorInputFieldDefinition;
use Lemonade\Cms\ContentTypes\Field\FieldTypeInterface;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;

final readonly class GalleryFieldType implements FieldTypeInterface
{
    public function code(): string
    {
        return 'gallery';
    }

    public function storage(): ?string
    {
        return null;
    }

    public function ruleControls(): array
    {
        return [];
    }

    public function control(string $name, ?string $labelKey = null): ?AdminEditorInputFieldDefinition
    {
        return null;
    }

    public function validate(array $input, FieldValidation $validation): array
    {
        return $validation->mediaDefinition($input);
    }

    public function editorValues(array $field): array
    {
        return [];
    }
}
