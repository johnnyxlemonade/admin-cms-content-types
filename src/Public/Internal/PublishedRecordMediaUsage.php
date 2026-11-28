<?php

declare(strict_types=1);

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
     * Associates an accepted file kind with exactly one system or field destination
     */
    public function __construct(
        private string $kind,
        private ?string $systemUsage,
        private ?string $fieldCode,
    ) {
        if (($systemUsage === null) === ($fieldCode === null)) {
            throw new InvalidArgumentException('Media must have exactly one system or field destination.');
        }
    }

    /**
     * Returns the accepted file kind
     */
    public function getKind(): string
    {
        return $this->kind;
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
