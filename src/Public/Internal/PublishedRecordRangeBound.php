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

namespace Lemonade\Cms\ContentTypes\Public\Internal;

/**
 * Carries one ordered inclusive filter bound
 *
 * @internal
 */
final readonly class PublishedRecordRangeBound
{
    /**
     * Preserves one requested bound before field-specific validation
     */
    public function __construct(
        private string $name,
        private string $value,
    ) {}

    /**
     * Returns the requested bound name for validation
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the unnormalized bound value
     */
    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * Converts public range input while retaining bound order and validation timing
     *
     * @param array<string,array{from?:string,to?:string}> $ranges
     * @return array<string,list<self>>
     */
    public static function fromRanges(array $ranges): array
    {
        $result = [];
        foreach ($ranges as $code => $bounds) {
            $result[$code] = [];
            foreach ($bounds as $name => $value) {
                $result[$code][] = new self((string) $name, $value);
            }
        }

        return $result;
    }
}
