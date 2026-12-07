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

namespace Lemonade\Cms\ContentTypes\Field;

use DateTimeImmutable;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Validation\UniqueFieldValuesRule;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Support\Slug\Slugger;
use Lemonade\Framework\Validation\FormValidation;
use Lemonade\Framework\Validation\ValidationSchema;

final readonly class FieldValidation
{
    public function __construct(
        private FormValidation $validation,
        private Slugger $slugger,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param array<string,mixed> $input
     * @return array{values:array<string,int|string|null>,options:list<array{code:string,name:string}>}
     */
    public function mediaDefinition(array $input): array
    {
        foreach (['required', 'localized'] as $flag) {
            if (!in_array($input[$flag] ?? 0, [0, '0', false, ''], true)) {
                $this->fail($flag, 'irrelevant');
            }
        }
        foreach ($input as $name => $value) {
            if (str_starts_with($name, 'default_') && $value !== null && $value !== '') {
                $this->fail($name, 'irrelevant');
            }
        }

        return ['values' => [], 'options' => []];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{name:string,code:string}
     */
    public function identity(array $input): array
    {
        $name = $this->text($input, 'name');
        $code = $this->text($input, 'code');
        if ($code === '') {
            $code = str_replace('-', '_', $this->slugger->slug($name, 64));
        }
        $schema = ValidationSchema::create()
            ->field('name', $this->translator->get('content-types.fields.name'))->required()->maxLength(180)
            ->field('code', $this->translator->get('content-types.fields.code'))->required()->maxLength(64)->regex('/^[a-z][a-z0-9_]*$/D')
            ->end();
        $this->check(['name' => $name, 'code' => $code], $schema);

        return ['name' => $name, 'code' => $code];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{values:array<string,int|string|null>,options:list<array{code:string,name:string}>}
     */
    public function textDefinition(array $input, bool $formatted = false): array
    {
        $min = $this->naturalRule($input, 'min_length', 1000000);
        $max = $this->naturalRule($input, 'max_length', 1000000);
        if ($min !== null && $max !== null && $min > $max) {
            $this->fail('max_length', 'range');
        }
        $default = $this->text($input, 'default_value');
        if ($default !== '') {
            $schema = ValidationSchema::create();
            $rule = $schema->field('default_value', $this->translator->get('content-types.fields.default_value'));
            if ($min !== null) {
                $rule->minLength($min);
            }
            if ($max !== null) {
                $rule->maxLength($max);
            }
            $this->check(['default_value' => $formatted ? strip_tags($default) : $default], $schema);
        }

        return ['values' => ['min_length' => $min, 'max_length' => $max, 'default_text' => $default === '' ? null : $default], 'options' => []];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{values:array<string,int|string|null>,options:list<array{code:string,name:string}>}
     */
    public function numberDefinition(array $input, bool $decimal = false): array
    {
        $scale = $decimal ? ($this->naturalRule($input, 'decimal_places', 8) ?? 2) : 0;
        $numbers = [];
        foreach (['min_number', 'max_number', 'default_value'] as $key) {
            $value = $this->text($input, $key);
            $numbers[$key] = $value === '' ? null : $this->number($value, $scale, $key);
        }
        $min = $numbers['min_number'];
        $max = $numbers['max_number'];
        $default = $numbers['default_value'];
        if ($min !== null && $max !== null && self::compareNumbers($min, $max) > 0) {
            $this->fail('max_number', 'range');
        }
        if ($default !== null && (($min !== null && self::compareNumbers($default, $min) < 0) || ($max !== null && self::compareNumbers($default, $max) > 0))) {
            $this->fail('default_value', 'range');
        }

        $defaultValue = $default;
        if ($default !== null && !$decimal) {
            $defaultValue = (int) $default;
        }

        return [
            'values' => [
                'min_number' => $min,
                'max_number' => $max,
                'decimal_places' => $decimal ? $scale : null,
                'default_' . ($decimal ? 'decimal' : 'integer') => $defaultValue,
            ],
            'options' => [],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{values:array<string,int|string|null>,options:list<array{code:string,name:string}>}
     */
    public function dateDefinition(array $input, bool $withTime = false): array
    {
        $dates = [];
        foreach (['min_date', 'max_date', 'default_value'] as $key) {
            $value = $this->text($input, $key);
            $dates[$key] = $value === '' ? null : $this->date($value, $withTime, $key);
        }
        $min = $dates['min_date'];
        $max = $dates['max_date'];
        $default = $dates['default_value'];
        if ($min !== null && $max !== null && $min > $max) {
            $this->fail('max_date', 'range');
        }
        if ($default !== null && (($min !== null && $default < $min) || ($max !== null && $default > $max))) {
            $this->fail('default_value', 'range');
        }

        return [
            'values' => [
                'min_date' => $min?->format('Y-m-d H:i:s'),
                'max_date' => $max?->format('Y-m-d H:i:s'),
                'default_' . ($withTime ? 'datetime' : 'date') => $default?->format($withTime ? 'Y-m-d H:i:s' : 'Y-m-d'),
            ],
            'options' => [],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{values:array<string,int|string|null>,options:list<array{code:string,name:string}>}
     */
    public function selectDefinition(array $input): array
    {
        $options = $this->options($input['options'] ?? null);
        $default = $this->text($input, 'default_value');
        if ($default !== '' && !in_array($default, array_column($options, 'code'), true)) {
            $this->fail('default_value', 'option');
        }

        return ['values' => ['default_option' => $default === '' ? null : $default], 'options' => $options];
    }

    /**
     * @param array<string,mixed> $input
     */
    private function naturalRule(array $input, string $key, int $maximum): ?int
    {
        $value = $this->text($input, $key);
        if ($value === '') {
            return null;
        }
        $schema = ValidationSchema::create()
            ->field($key, $this->translator->get('content-types.fields.' . $key))
                ->integer()->greaterThanOrEqualTo(0)->lessThanOrEqualTo($maximum)
            ->end();
        $this->check([$key => $value], $schema);

        return (int) $value;
    }

    /**
     * @return list<array{code:string,name:string}>
     */
    public function options(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 200 || $input === []) {
            $this->fail('options', 'option');
        }
        $options = [];
        $seenCodes = [];
        foreach ($input as $item) {
            if (!is_array($item)) {
                $this->fail('options', 'option');
            }
            try {
                $option = $this->identity($item);
            } catch (DefinitionValidationException) {
                $this->fail('options', 'option');
            }
            if (isset($seenCodes[$option['code']])) {
                $this->fail('options', 'duplicate');
            }
            $seenCodes[$option['code']] = true;
            $options[] = $option;
        }

        return $options;
    }

    /**
     * @param array<string,mixed> $input
     */
    public function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) && !is_int($value)) {
            $this->fail($key, 'invalid');
        }

        return trim((string) $value);
    }

    /**
     * @param array<string,mixed> $input
     */
    public function boolean(array $input, string $key): int
    {
        $value = $this->text($input, $key);
        if (!in_array($value, ['', '0', '1'], true)) {
            $this->fail($key, 'invalid');
        }

        return $value === '1' ? 1 : 0;
    }

    /**
     * Validates the optional unique-value flag against one field type capability
     *
     * @param array<string,mixed> $input
     */
    public function uniqueValueFlag(array $input, bool $supported): int
    {
        $value = $this->text($input + ['unique_value' => 0], 'unique_value');
        $this->check(
            ['unique_value' => $value],
            ValidationSchema::create()
                ->field('unique_value', $this->translator->get('content-types.fields.unique_value'))
                ->inList(
                    $supported ? ['0', '1'] : ['0'],
                    $this->translator->get('content-types.validation.irrelevant'),
                )
                ->end(),
        );

        return (int) $value;
    }

    /**
     * Rejects a non-empty default for a unique field through the standard validation pipeline
     */
    public function uniqueValueDefault(int $enabled, int|string|null $default): void
    {
        if ($enabled !== 1) {
            return;
        }

        $this->check(
            ['default_value' => $default],
            ValidationSchema::create()
                ->field('default_value', $this->translator->get('content-types.fields.default_value'))
                ->inList([''], $this->translator->get('content-types.validation.unique_value_default'))
                ->end(),
        );
    }

    /**
     * Uses the package validation rule to inspect all stored values before enabling uniqueness
     */
    public function uniqueFieldValues(int $fieldId, string $label): void
    {
        $this->check(
            ['definition' => $fieldId],
            ValidationSchema::create()
                ->field('definition', $label)
                ->custom(
                    UniqueFieldValuesRule::NAME,
                    message: $this->translator->get('validation.is_unique'),
                )
                ->end(),
        );
    }

    /**
     * Validates one binary identity through the framework database uniqueness rule
     */
    public function uniqueValueHash(
        string $field,
        string $label,
        ?string $hash,
        int $recordId,
        bool $localized,
    ): void {
        $table = $localized
            ? 'cms_content_record_translation_value'
            : 'cms_content_record_value';
        $this->check(
            [$field => $hash, 'record_id' => $recordId],
            ValidationSchema::create()
                ->field($field, $label)
                ->isUniqueExcept($table . '.unique_value_hash.record_id')
                ->end(),
        );
    }

    /**
     * Maps the final database guard to the standard framework uniqueness message
     */
    public function failUniqueValue(string $field, string $label): never
    {
        $message = $this->translator->get('validation.is_unique');
        throw new DefinitionValidationException([
            $field => str_replace(['{field}', '{param}'], [$label, ''], $message),
        ]);
    }

    /**
     * Maps a definition backfill collision to the same framework uniqueness message
     */
    public function failUniqueDefinition(): never
    {
        $this->failUniqueValue(
            'definition',
            $this->translator->get('content-types.fields.unique_value'),
        );
    }

    private function number(string $value, int $scale, string $field): string
    {
        if (preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\.([0-9]+))?$/D', $value, $matches) !== 1 || strlen($matches[1] ?? '') > $scale) {
            $this->fail($field, 'number');
        }

        return $value;
    }

    /**
     * Avoid float conversion: values may use the full DECIMAL(24,8) precision.
     */
    public static function compareNumbers(string $left, string $right): int
    {
        $normalize = static function (string $value): string {
            $parts = explode('.', ltrim($value, '-'));

            return str_pad($parts[0], 16, '0', STR_PAD_LEFT) . str_pad($parts[1] ?? '', 8, '0');
        };
        $leftDigits = $normalize($left);
        $rightDigits = $normalize($right);
        $leftNegative = str_starts_with($left, '-') && trim($leftDigits, '0') !== '';
        $rightNegative = str_starts_with($right, '-') && trim($rightDigits, '0') !== '';
        if ($leftNegative !== $rightNegative) {
            return $leftNegative ? -1 : 1;
        }

        return strcmp($leftDigits, $rightDigits) * ($leftNegative ? -1 : 1);
    }

    private function date(string $value, bool $withTime, string $field): DateTimeImmutable
    {
        $format = $withTime ? 'Y-m-d\TH:i' : 'Y-m-d';
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($parsed === false || $parsed->format($format) !== $value || $parsed->format('Y') < '1000') {
            $this->fail($field, 'date');
        }

        return $parsed;
    }

    /**
     * @param array<string,mixed> $input
     */
    public function check(array $input, ValidationSchema $schema): void
    {
        $result = $this->validation->validate($input, $schema);
        if (!$result->isValid()) {
            throw new DefinitionValidationException($result->errors());
        }
    }

    public function fail(string $field, string $reason): never
    {
        throw new DefinitionValidationException([$field => $this->translator->get('content-types.validation.' . $reason)]);
    }
}
