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

use InvalidArgumentException;

/**
 * Maps an allowed file usage to its published record collection
 *
 * @internal
 */
final readonly class PublishedRecordMediaUsage
{
    /**
     * Associates accepted file kinds with exactly one system or field destination
     *
     * @param non-empty-list<string> $kinds
     */
    public function __construct(
        private array $kinds,
        private ?string $systemUsage,
        private ?string $fieldCode,
    ) {
        if (($systemUsage === null) === ($fieldCode === null)) {
            throw new InvalidArgumentException('Media must have exactly one system or field destination.');
        }
    }

    /**
     * Reports whether this usage accepts the stored file kind
     */
    public function acceptsKind(string $kind): bool
    {
        return in_array($kind, $this->kinds, true);
    }

    /**
     * Returns the system media destination, absent for a custom field
     */
    public function getSystemUsage(): ?string
    {
        return $this->systemUsage;
    }

    /**
     * Returns the custom field code, absent for system media
     */
    public function getFieldCode(): ?string
    {
        return $this->fieldCode;
    }
}
