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

final readonly class IntegerFieldType implements FieldTypeInterface
{
    public function code(): string
    {
        return 'integer';
    }

    public function storage(): string
    {
        return 'integer';
    }

    public function ruleControls(): array
    {
        return ['min_number' => $this->control('min_number', 'content-types.fields.min_number'), 'max_number' => $this->control('max_number', 'content-types.fields.max_number')];
    }

    public function control(string $name, ?string $labelKey = null): AdminEditorInputFieldDefinition
    {
        return Field::number($name, labelKey: $labelKey)->attributes(['step' => '1']);
    }

    public function validate(array $input, FieldValidation $validation): array
    {
        return $validation->numberDefinition($input);
    }

    public function editorValues(array $field): array
    {
        $values = [
            'default_value' => $field['default_integer'] ?? null,
            'min_number' => $field['min_number'] ?? null,
            'max_number' => $field['max_number'] ?? null,
        ];
        foreach ($values as &$value) {
            if (is_string($value) && str_contains($value, '.')) {
                $value = rtrim(rtrim($value, '0'), '.');
            }
        }
        unset($value);

        return $values;
    }
}
