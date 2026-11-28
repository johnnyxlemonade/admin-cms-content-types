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

use Lemonade\Cms\ContentTypes\CmsContentTypesServiceProvider;
use Lemonade\Cms\ContentTypes\DefinitionValidation;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;
use Lemonade\Framework\Container\Container;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Support\Slug\Slugger;
use Lemonade\Framework\Validation\FormValidation;
use Lemonade\Framework\Validation\Rule\RuleRegistry;
use Lemonade\Framework\Validation\ValidationRuleResolver;
use PHPUnit\Framework\TestCase;

/**
 * Supplies the registered field types and real validation infrastructure
 */
abstract class DefinitionTestCase extends TestCase
{
    /**
     * Composes definition validation from the registered field types
     */
    protected function validation(): DefinitionValidation
    {
        return new DefinitionValidation($this->types(), $this->fieldValidation());
    }

    /**
     * Creates field validation with untranslated message keys
     */
    protected function fieldValidation(): FieldValidation
    {
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);
        $container = new Container();
        $container->freeze();

        return new FieldValidation(
            new FormValidation($translator, new ValidationRuleResolver(new RuleRegistry(), $container)),
            new Slugger(),
            $translator,
        );
    }

    /**
     * Resolves the actual field type registry through package composition
     */
    protected function types(): FieldTypeRegistry
    {
        $container = new Container();
        (new CmsContentTypesServiceProvider())->register($container);
        $container->freeze();

        return $container->get(FieldTypeRegistry::class);
    }
}
