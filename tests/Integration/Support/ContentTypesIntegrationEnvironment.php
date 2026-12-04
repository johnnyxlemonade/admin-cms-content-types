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

namespace Lemonade\Cms\ContentTypes\Tests\Integration\Support;

use Lemonade\Admin\Audit\AuditLogService;
use Lemonade\Admin\Audit\AuditLogWriterInterface;
use Lemonade\Admin\Auth\AdminPrincipalInterface;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Admin\Auth\LocalAdminPrincipal;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\Cms\Content\CmsAdminRuntime;
use Lemonade\Admin\Event\DomainEventDispatcher;
use Lemonade\Admin\Event\TransactionalEventProcessor;
use Lemonade\Admin\File\FileReadModel;
use Lemonade\Admin\Identity\LocalUserDirectory;
use Lemonade\Admin\Localization\LanguageRegistry;
use Lemonade\Admin\Platform\Migrations\CreateCoreFiles;
use Lemonade\Cms\Content\CmsContentLifecycle;
use Lemonade\Cms\Content\CmsDomainMapping;
use Lemonade\Cms\Content\Models\CmsContentModel;
use Lemonade\Cms\ContentTypes\CmsContentTypesServiceProvider;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRecordRelations;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRepeaterFieldLayout;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRepeaters;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSortOrder;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSystemMedia;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeTagsAndRoutePrefixes;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeThumbnail;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentFieldDefinitions;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentRecords;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentTypes;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordReadModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Record\RecordValues;
use Lemonade\Cms\Routing\Cms\CmsReservedPathGuard;
use Lemonade\Cms\Routing\Cms\CmsRouteCandidateResolver;
use Lemonade\Cms\Routing\Cms\CmsRouteRepository;
use Lemonade\Cms\Routing\Cms\CmsRouteReservationService;
use Lemonade\Cms\Routing\Cms\PublicCmsUrlBuilder;
use Lemonade\Cms\Routing\Locale\PublicLocaleRegistryInterface;
use Lemonade\Cms\Routing\Locale\PublicLocaleSnapshot;
use Lemonade\Cms\Routing\Module\PublicModuleStateResolverInterface;
use Lemonade\Framework\Cache\CacheManager;
use Lemonade\Framework\Cache\Store\ArrayCacheItemPool;
use Lemonade\Framework\Container\Container;
use Lemonade\Framework\Database\Connection\DatabaseConfig;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\Driver\Mysql\MysqlConnection;
use Lemonade\Framework\Database\Driver\Mysql\MysqlDatabaseDriver;
use Lemonade\Framework\Database\Driver\Mysql\MysqlIdentifierEscaper;
use Lemonade\Framework\Database\Driver\Mysql\MysqlSchemaGrammar;
use Lemonade\Framework\Database\Driver\Mysql\MysqlSqlEscaper;
use Lemonade\Framework\Database\Instrumentation\Internal\DatabaseInstrumentation;
use Lemonade\Framework\Database\Schema\Schema;
use Lemonade\Framework\Database\Schema\SchemaCompiler;
use Lemonade\Framework\Database\Sql\IdentifierProtector;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\Router;
use Lemonade\Framework\Support\Slug\Slugger;
use Lemonade\Framework\Validation\FormValidation;
use Lemonade\Framework\Validation\Rule\RuleRegistry;
use Lemonade\Framework\Validation\ValidationRuleResolver;
use Nyholm\Psr7\ServerRequest;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Isolates database state and constructs technical dependencies without domain fixtures
 */
final readonly class ContentTypesIntegrationEnvironment
{
    private MysqlConnection $connection;
    private MysqlDatabaseDriver $driver;
    private Database $database;
    private Schema $schema;
    private FieldTypeRegistry $fieldTypes;
    private FieldValidation $validation;
    private DatabaseInstrumentation $instrumentation;

    /**
     * Opens and resets only the explicitly selected integration database
     */
    public function __construct(TranslatorInterface $translator)
    {
        $databaseName = getenv('CONTENT_TYPES_INTEGRATION_DATABASE');

        if (!is_string($databaseName) || preg_match('/^content_types_test_[a-zA-Z0-9_]+$/D', $databaseName) !== 1) {
            throw new RuntimeException('Set CONTENT_TYPES_INTEGRATION_DATABASE to a dedicated content_types_test_ database.');
        }

        $config = DatabaseConfig::fromArray([
            'driver' => 'mysql',
            'host' => getenv('CONTENT_TYPES_INTEGRATION_HOST') !== false ? getenv('CONTENT_TYPES_INTEGRATION_HOST') : 'db',
            'database' => $databaseName,
            'username' => 'db',
            'password' => 'db',
        ]);
        $instrumentation = new DatabaseInstrumentation();
        $connection = new MysqlConnection($config, $instrumentation);
        $escaper = new MysqlIdentifierEscaper('');
        $driver = new MysqlDatabaseDriver($connection, $config, $escaper, new IdentifierProtector($escaper));
        $database = new Database($connection, $driver);

        $this->connection = $connection;
        $this->driver = $driver;
        $this->database = $database;
        $this->instrumentation = $instrumentation;
        $this->schema = new Schema(new SchemaCompiler(new MysqlSchemaGrammar(new MysqlSqlEscaper($escaper), $config)), $driver);
        $this->resetSchema();

        $container = new Container();
        (new CmsContentTypesServiceProvider())->register($container);
        $container->freeze();
        $this->fieldTypes = $container->get(FieldTypeRegistry::class);
        $this->validation = new FieldValidation(
            new FormValidation($translator, new ValidationRuleResolver(new RuleRegistry(), $container)),
            new Slugger(),
            $translator,
        );
    }

    /**
     * Applies the existing schema prerequisites and package migrations without creating content
     */
    public function migrate(bool $includeSortOrder = true): void
    {
        $this->database->statement('CREATE TABLE system_user (id BIGINT UNSIGNED PRIMARY KEY, first_name VARCHAR(100), last_name VARCHAR(100), email VARCHAR(255), deleted_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4');
        $this->database->statement('CREATE TABLE system_language (code VARCHAR(10) PRIMARY KEY, name VARCHAR(100) NOT NULL, enabled TINYINT NOT NULL, is_default TINYINT NOT NULL, sort_order INT NOT NULL) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4');
        $this->database->statement('CREATE TABLE system_audit_log (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, event_code VARCHAR(255), module_code VARCHAR(255), entity_type VARCHAR(255), entity_key VARCHAR(255), actor_type VARCHAR(30), actor_key VARCHAR(255), actor_user_id BIGINT UNSIGNED, payload TEXT, created_at DATETIME) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4');
        $this->database->statement('CREATE TABLE cms_route (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, module_code VARCHAR(100), entity_id BIGINT UNSIGNED, locale VARCHAR(10), path VARCHAR(700), created_at DATETIME, updated_at DATETIME, deleted_at DATETIME NULL, UNIQUE KEY uq_cms_route_target (module_code,entity_id,locale), UNIQUE KEY uq_cms_route_locale_path (locale,path)) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4');
        $this->database->statement('INSERT INTO system_user (id) VALUES (7), (9)');
        $this->database->statement("INSERT INTO system_language (code,name,enabled,is_default,sort_order) VALUES ('cs','Czech',1,1,1), ('en','English',1,0,2), ('de','German',1,0,3)");

        $this->database->statement('CREATE TABLE system_role (id BIGINT UNSIGNED PRIMARY KEY, deleted_at DATETIME NULL, is_super_admin TINYINT NOT NULL)');
        $this->database->statement('CREATE TABLE system_user_role (user_id BIGINT UNSIGNED NOT NULL, role_id BIGINT UNSIGNED NOT NULL)');

        foreach ([
            new CreateCoreFiles(),
            new CreateContentTypes(),
            new CreateContentFieldDefinitions(),
            new CreateContentRecords(),
            new AddContentTypeSystemMedia(),
            new AddContentTypeThumbnail(),
            new AddContentTypeTagsAndRoutePrefixes(),
            new AddContentRecordRelations(),
            new AddContentRepeaters(),
            new AddContentRepeaterFieldLayout(),
        ] as $migration) {
            $migration->up($this->schema);
        }

        if ($includeSortOrder) {
            (new AddContentTypeSortOrder($this->database))->up($this->schema);
        }
    }

    /**
     * Returns the scenario's database instance
     */
    public function getDatabase(): Database
    {
        return $this->database;
    }

    /**
     * Returns the scenario's schema instance
     */
    public function getSchema(): Schema
    {
        return $this->schema;
    }

    /**
     * Returns the scenario's driver instance
     */
    public function getDriver(): MysqlDatabaseDriver
    {
        return $this->driver;
    }

    /**
     * Returns the scenario's fieldTypes instance
     */
    public function getFieldTypes(): FieldTypeRegistry
    {
        return $this->fieldTypes;
    }

    /**
     * Returns the scenario's validation instance
     */
    public function getValidation(): FieldValidation
    {
        return $this->validation;
    }

    /**
     * Returns the scenario's instrumentation instance
     */
    public function getInstrumentation(): DatabaseInstrumentation
    {
        return $this->instrumentation;
    }

    /**
     * Builds the production lifecycle without creating types, fields or records
     *
     * @return CmsContentLifecycle<RecordData>
     */
    public function createLifecycle(
        RecordModule $module,
        ?AuditLogWriterInterface $writer = null,
        ?AuthorizationService $authorization = null,
    ): CmsContentLifecycle {
        $fieldTypes = $this->fieldTypes;
        $validation = $this->validation;
        $database = $this->database;
        $writer ??= new AuditLogService($database);
        $definition = $module->contentDefinition();
        $events = new TransactionalEventProcessor($database, $writer, new DomainEventDispatcher(new NullLogger()));
        $languages = new LanguageRegistry($database, new CacheManager(new ArrayCacheItemPool()));
        $runtime = new CmsAdminRuntime($events, $languages, new LocalUserDirectory($database));
        $locales = new class implements PublicLocaleRegistryInterface {
            public function snapshot(): PublicLocaleSnapshot
            {
                return new PublicLocaleSnapshot('cs', ['cs', 'en', 'de'], ['cs', 'en', 'de']);
            }
        };
        $guard = new CmsReservedPathGuard(new Router(), new ServerRequest('GET', '/'), $locales);
        $routes = new CmsRouteReservationService(new CmsRouteRepository($database), new CmsRouteCandidateResolver(), $guard);

        return new CmsContentLifecycle(
            $definition,
            new CmsContentModel($database, $definition),
            new CmsDomainMapping(RecordData::class),
            $routes,
            new Slugger(),
            $runtime,
            new RecordValues(
                $module,
                new DefinitionModel($database),
                new RecordModel($database, $fieldTypes),
                $fieldTypes,
                $validation,
                $authorization ?? $this->createAuthorization(null),
            ),
        );
    }

    /**
     * Constructs a fresh public reader scope with the requested module availability
     */
    public function createPublicReader(bool $enabled = true): PublishedRecordReadModel
    {
        $modules = new readonly class ($enabled) implements PublicModuleStateResolverInterface {
            /**
             * Keeps module availability explicit for each reader
             */
            public function __construct(private bool $enabled) {}

            public function isDiscoveredInstalledAndEnabled(string $moduleCode): bool
            {
                return $this->enabled;
            }
        };

        return new PublishedRecordReadModel(
            $this->database,
            new RecordModel($this->database, $this->fieldTypes),
            new DefinitionModel($this->database),
            $this->fieldTypes,
            new FileReadModel($this->driver),
            new PublicCmsUrlBuilder(),
            $modules,
        );
    }

    /**
     * Constructs authorization for an explicit principal without granting permissions
     */
    public function createAuthorization(?AuthenticatedUser $user): AuthorizationService
    {
        $principals = new readonly class ($user) implements CurrentPrincipalProviderInterface {
            /**
             * Retains the principal selected by the test
             */
            public function __construct(private ?AuthenticatedUser $user) {}

            public function currentPrincipal(): ?AdminPrincipalInterface
            {
                return $this->user === null ? null : new LocalAdminPrincipal($this->user);
            }

            public function currentUser(): ?AuthenticatedUser
            {
                return $this->user;
            }
        };

        return new AuthorizationService($principals, $this->database);
    }

    /**
     * Cleans up DDL and committed data even when a scenario failed midway
     */
    public function close(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }

        $this->resetSchema();
        $this->connection->close();
    }

    /**
     * Removes tables only through the connection to the guarded test database
     */
    private function resetSchema(): void
    {
        $this->database->statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($this->database->select('SHOW TABLES') as $row) {
                $table = (string) array_values($row)[0];
                $this->database->statement('DROP TABLE `' . str_replace('`', '``', $table) . '`');
            }
        } finally {
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
