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
use Lemonade\Admin\Editor\AdminEditor\Field\Field;
use Lemonade\Cms\ContentTypes\Field\FieldTypeInterface;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;

final readonly class RichTextFieldType implements FieldTypeInterface
{
    public function code(): string
    {
        return 'richtext';
    }

    public function storage(): string
    {
        return 'text';
    }

    public function ruleControls(): array
    {
        return [
            'min_length' => Field::number('min_length', labelKey: 'content-types.fields.min_length')->attributes(['min' => '0', 'step' => '1']),
            'max_length' => Field::number('max_length', labelKey: 'content-types.fields.max_length')->attributes(['min' => '0', 'step' => '1']),
        ];
    }

    public function control(string $name, ?string $labelKey = null): AdminEditorInputFieldDefinition
    {
        return Field::textarea($name, labelKey: $labelKey)->richText(imageUpload: true, fileUpload: true);
    }

    public function validate(array $input, FieldValidation $validation): array
    {
        return $validation->textDefinition($input, formatted: true);
    }

    public function editorValues(array $field): array
    {
        return ['default_value' => $field['default_text'] ?? ''];
    }
}
