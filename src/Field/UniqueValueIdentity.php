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

use InvalidArgumentException;

/**
 * Creates one stable binary identity for a normalized dynamic field value
 */
final readonly class UniqueValueIdentity
{
    /**
     * Creates an identity from the value accepted by a field type
     *
     * @param array<string,mixed> $field
     */
    public function fromNormalized(array $field, int|string|null $value, string $locale): ?string
    {
        if ($value === null) {
            return null;
        }

        $kind = (string) $field['kind'];
        $canonical = $kind === 'select'
            ? $this->optionId($field, (string) $value)
            : $this->canonicalValue($kind, $value);

        return $this->hash($field, $canonical, $locale);
    }

    /**
     * Creates an identity from the value representation stored in a typed value row
     *
     * @param array<string,mixed> $field
     */
    public function fromStored(array $field, int|string|null $value, string $locale): ?string
    {
        if ($value === null) {
            return null;
        }

        $kind = (string) $field['kind'];
        $canonical = $kind === 'select'
            ? (string) (int) $value
            : $this->canonicalValue($kind, $value);

        return $this->hash($field, $canonical, $locale);
    }

    /**
     * @param array<string,mixed> $field
     */
    private function optionId(array $field, string $code): string
    {
        foreach ($field['options'] ?? [] as $option) {
            if (($option['code'] ?? null) === $code) {
                return (string) (int) $option['id'];
            }
        }

        throw new InvalidArgumentException('Unknown option value for unique field identity.');
    }

    private function canonicalValue(string $kind, int|string $value): string
    {
        if ($kind === 'decimal') {
            return $this->decimal((string) $value);
        }
        if ($kind === 'integer') {
            return (string) (int) $value;
        }
        if ($kind === 'text') {
            return trim((string) $value);
        }

        return (string) $value;
    }

    /**
     * Normalizes DECIMAL(24,8) without losing precision through a float conversion
     */
    private function decimal(string $value): string
    {
        if (preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\.([0-9]{1,8}))?$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid decimal value for unique field identity.');
        }

        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        [$integer, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = str_pad($fraction, 8, '0');
        if ($integer === '0' && trim($fraction, '0') === '') {
            $negative = false;
        }

        return ($negative ? '-' : '') . $integer . '.' . $fraction;
    }

    /**
     * @param array<string,mixed> $field
     */
    private function hash(array $field, string $canonical, string $locale): ?string
    {
        if ($canonical === '') {
            return null;
        }

        $scope = (int) $field['localized'] === 1 ? ['locale', $locale] : ['global'];
        $identity = json_encode([
            (int) $field['id'],
            $scope,
            (string) $field['kind'],
            $canonical,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $identity, true);
    }
}
