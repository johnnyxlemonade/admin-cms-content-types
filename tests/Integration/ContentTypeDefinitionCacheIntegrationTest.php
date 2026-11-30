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

use Lemonade\Admin\AdminServiceProvider;
use Lemonade\Admin\Audit\AuditLogService;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Admin\Auth\LocalAdminPrincipal;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\Event\DomainEventDispatcher;
use Lemonade\Admin\Event\TransactionalEventProcessor;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Admin\Module\AdminModuleRegistry;
use Lemonade\Cms\ContentTypes\CmsContentTypesServiceProvider;
use Lemonade\Cms\ContentTypes\DefinitionService;
use Lemonade\Cms\ContentTypes\DefinitionValidation;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSortOrder;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\ContentTypeBootstrapSnapshot;
use Lemonade\Cms\ContentTypes\Record\ContentTypeDefinitionCache;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Cache\CacheManager;
use Lemonade\Framework\Cache\Config\CacheConfig;
use Lemonade\Framework\Cache\Config\CacheConfigResolver;
use Lemonade\Framework\Cache\Store\FileCacheItemPool;
use Lemonade\Framework\Container\Container;
use Lemonade\Framework\Container\ScopeKind;
use Lemonade\Framework\Core\Context\ApplicationContext;
use Lemonade\Framework\Core\Context\ApplicationContextFactory;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;
use Lemonade\Framework\Database\Instrumentation\Internal\DatabaseMeasurements;
use Lemonade\Framework\Filesystem\Contract\LockManagerInterface;
use Lemonade\Framework\Filesystem\Manager\DirectoryManager;
use Lemonade\Framework\Filesystem\Manager\LockManager;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Exercises the installed service wiring across independent scopes and committed Builder edits
 */
final class ContentTypeDefinitionCacheIntegrationTest extends TestCase
{
    private ?ContentTypesIntegrationEnvironment $environment = null;
    private ?Container $container = null;
    private string $directory = '';

    /**
     * Composes real models over the dedicated schema and an installation-private file pool
     */
    protected function setUp(): void
    {
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);
        $this->environment = new ContentTypesIntegrationEnvironment($translator);
        $this->directory = sys_get_temp_dir() . '/content-types-' . bin2hex(random_bytes(8));
        $files = new DirectoryManager();
        $files->create($this->directory);
        $context = (new ApplicationContextFactory())->create($this->directory);
        $pool = new FileCacheItemPool($context->resolveCachePath('definitions'), $files);
        $this->container = new Container();
        (new AdminServiceProvider())->register($this->container);
        $this->container->singleton(CacheConfig::class, (new CacheConfigResolver())->resolve());
        $this->container->singleton(CacheManager::class, new CacheManager($pool));
        $this->container->singleton(LockManagerInterface::class, new LockManager($files));
        $this->container->singleton(ApplicationContext::class, $context);
        $this->container->singleton(Database::class, $this->environment->getDatabase());
        $this->container->singleton(DatabaseDriverInterface::class, $this->environment->getDriver());
        $provider = new CmsContentTypesServiceProvider();
        $provider->register($this->container);
        $this->container->freeze();
        $provider->boot($this->container);
    }

    /**
     * Releases the database and private cache after each scenario
     */
    protected function tearDown(): void
    {
        if (isset($this->environment)) {
            $this->environment->close();
        }
        if ($this->directory !== '') {
            (new DirectoryManager())->delete($this->directory);
        }
    }

    /**
     * A committed edit replaces cached prefixes, field order, relations, options and children together
     */
    public function testBuilderChangesBecomeVisibleInNewReaderScopes(): void
    {
        $this->getEnvironment()->migrate();
        $builder = $this->createBuilder();
        $this->assertTypeState(null, false);
        $input = $this->typeInput();
        $typeId = $builder->save(null, $input);
        $this->assertTypeState($typeId, true);

        $fields = [
            ['key' => 'link', 'code' => 'link', 'name' => 'Link', 'kind' => 'relation', 'relation_target_type_id' => $typeId],
            ['key' => 'items', 'code' => 'items', 'name' => 'Items', 'kind' => 'repeater',
                'children' => [['code' => 'label', 'name' => 'Label', 'kind' => 'text']]],
            ['key' => 'choice', 'code' => 'choice', 'name' => 'Choice', 'kind' => 'select',
                'options' => [['code' => 'small', 'name' => 'Small']]],
        ];
        $input['revision'] = 1;
        $input['route_prefix_en'] = 'english/archive';
        $input['definition'] = json_encode(['fields' => $fields, 'rows' => [
            ['columns' => [['field' => 'link', 'span' => 4], ['field' => 'items', 'span' => 4], ['field' => 'choice', 'span' => 4]]],
        ]], JSON_THROW_ON_ERROR);
        $builder->save($typeId, $input);

        $storedFields = (new DefinitionModel($this->getEnvironment()->getDatabase()))->fields($typeId);
        foreach ([6, 1] as $expectedQueries) {
            $this->getEnvironment()->getInstrumentation()->collect(function (DatabaseMeasurements $measurements) use ($typeId, $expectedQueries, $storedFields): void {
                $scope = $this->getContainer()->beginScope(ScopeKind::Request);
                $records = $scope->get(RecordModel::class);
                $definitions = $scope->get(DefinitionModel::class);
                self::assertSame(0, $measurements->queryCount());
                self::assertSame('english/archive', $records->modules()[0]->routePrefix('en'));
                $fields = $definitions->fieldsForTypes([$typeId])[$typeId];
                self::assertSame($storedFields, $fields);
                self::assertSame($typeId, (int) $fields[0]['relation_target_type_id']);
                self::assertSame('label', $fields[1]['children'][0]['code']);
                self::assertSame('Small', $fields[2]['options'][0]['name']);
                self::assertSame($expectedQueries, $measurements->queryCount());
                $scope->close();
            });
        }
        $this->getEnvironment()->getInstrumentation()->collect(function (DatabaseMeasurements $measurements) use ($typeId): void {
            $scope = $this->getContainer()->beginScope(ScopeKind::Request);
            self::assertTrue($scope->get(AdminModuleRegistry::class)->has('cms.type_' . $typeId));
            self::assertSame(1, $measurements->queryCount());
            $scope->close();
        });
        $edited = $builder->detail($typeId);
        $definition = json_decode($edited['definition'], true, flags: JSON_THROW_ON_ERROR);
        $definition['fields'][0]['relation_multiple'] = 1;
        $definition['fields'][1]['children'][0]['name'] = 'New label';
        $definition['fields'][2]['options'][0]['name'] = 'New option';
        $definition['fields'] = array_reverse($definition['fields']);
        $edited['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);
        $edited['route_prefix_en'] = 'collections';
        $builder->save($typeId, $edited);
        $scope = $this->getContainer()->beginScope(ScopeKind::Request);
        $snapshot = $scope->get(ContentTypeBootstrapSnapshot::class);
        self::assertSame('collections', $snapshot->modules()[0]->routePrefix('en'));
        $changed = $snapshot->fields()[$typeId];
        self::assertSame(['choice', 'items', 'link'], array_column($changed, 'code'));
        self::assertSame('New option', $changed[0]['options'][0]['name']);
        self::assertSame('New label', $changed[1]['children'][0]['name']);
        self::assertSame(1, (int) $changed[2]['relation_multiple']);
        $scope->close();
    }

    /**
     * A rolled-back mutation preserves the last committed cache entry across scopes
     */
    public function testAvailabilityAndRollbackFollowTheOuterTransaction(): void
    {
        $this->getEnvironment()->migrate();
        $builder = $this->createBuilder();
        $typeId = $builder->save(null, $this->typeInput());
        $this->assertTypeState($typeId, true);
        $builder->setEnabled($typeId, false);
        $this->assertTypeState($typeId, false);
        $builder->setEnabled($typeId, true);
        $this->assertTypeState($typeId, true);
        $builder->setDeleted($typeId, true);
        $this->assertTypeState($typeId, false);
        $builder->setDeleted($typeId, false);
        $this->assertTypeState($typeId, false);
        $builder->setEnabled($typeId, true);
        $this->assertTypeState($typeId, true);

        try {
            $this->getEnvironment()->getDatabase()->transaction(function () use ($builder, $typeId): void {
                $builder->setEnabled($typeId, false);
                $this->assertTypeState($typeId, false);
                throw new RuntimeException('Roll back outer transaction');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Roll back outer transaction', $exception->getMessage());
        }
        $this->getEnvironment()->getInstrumentation()->collect(function (DatabaseMeasurements $measurements) use ($typeId): void {
            $this->assertTypeState($typeId, true);
            self::assertSame(1, $measurements->queryCount());
        });
    }

    /**
     * The schema upgrade drops a snapshot produced before the sort-order column existed
     */
    public function testMigrationDiscardsAPreviouslyLoadedCatalog(): void
    {
        $this->getEnvironment()->migrate(false);
        $database = $this->getEnvironment()->getDatabase();
        $database->table('cms_content_type')->insert(['code' => 'legacy', 'name' => 'Legacy', 'enabled' => 1]);
        $typeId = (int) $database->lastInsertId();
        $this->assertTypeState($typeId, true);
        $this->getContainer()->get(AddContentTypeSortOrder::class)->up($this->getEnvironment()->getSchema());
        $this->getEnvironment()->getInstrumentation()->collect(function (DatabaseMeasurements $measurements) use ($typeId): void {
            $this->assertTypeState($typeId, true);
            self::assertSame(4, $measurements->queryCount());
        });
    }

    /**
     * @return array<string,mixed>
     */
    private function typeInput(): array
    {
        return [
            'name' => 'Archive', 'code' => 'archive', 'description' => 'Collection',
            'sort_order' => 1, 'enabled' => 1, 'definition' => '{"fields":[],"rows":[]}',
        ];
    }

    private function assertTypeState(?int $typeId, bool $enabled): void
    {
        $scope = $this->getContainer()->beginScope(ScopeKind::Request);
        $types = $scope->get(ContentTypeBootstrapSnapshot::class)->modules();
        if ($typeId === null) {
            self::assertSame([], $types);
        } else {
            self::assertCount(1, $types);
            self::assertSame($typeId, $types[0]->id());
            self::assertSame($enabled, $types[0]->enabled());
        }
        $scope->close();
    }

    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new RuntimeException('Integration environment is not initialized.');
    }

    private function getContainer(): Container
    {
        return $this->container ?? throw new RuntimeException('Integration container is not initialized.');
    }

    private function createBuilder(): DefinitionService
    {
        $database = $this->getEnvironment()->getDatabase();
        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1,1)');
        $database->statement('INSERT INTO system_user_role (user_id,role_id) VALUES (7,1)');
        $actor = new AuthenticatedUser(7, 'editor@example.test');
        $principals = self::createStub(CurrentPrincipalProviderInterface::class);
        $principals->method('currentUser')->willReturn($actor);
        $principals->method('currentPrincipal')->willReturn(new LocalAdminPrincipal($actor));
        $types = $this->getEnvironment()->getFieldTypes();

        return new DefinitionService(
            new DefinitionModel($database),
            new DefinitionValidation($types, $this->getEnvironment()->getValidation()),
            $types,
            new TransactionalEventProcessor($database, new AuditLogService($database), new DomainEventDispatcher(new NullLogger())),
            new LocalActorGuard($principals),
            $this->getEnvironment()->createAuthorization($actor),
            definitionCache: $this->getContainer()->get(ContentTypeDefinitionCache::class),
        );
    }
}
