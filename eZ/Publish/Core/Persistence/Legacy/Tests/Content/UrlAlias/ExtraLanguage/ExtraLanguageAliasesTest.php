<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\UrlAlias\ExtraLanguage;

use eZ\Publish\API\Repository\Exceptions\ForbiddenException;
use eZ\Publish\API\Repository\Exceptions\InvalidArgumentException;
use eZ\Publish\API\Repository\Exceptions\NotFoundException;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase as LanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase as MainLanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Handler as LanguageHandler;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Mapper as LanguageMapper;
use eZ\Publish\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway\DoctrineDatabase;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway\DoctrineDatabase as MainGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Handler;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\Tests\Content\LanguageAwareTestCase;
use eZ\Publish\SPI\Persistence\Content\UrlAlias;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\ExtraLanguageAliases
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway\DoctrineDatabase
 */
final class ExtraLanguageAliasesTest extends LanguageAwareTestCase
{
    use ExponentialSteps;

    public function setUp(): void
    {
        parent::setUp();
        foreach (self::getLanguageRows() as $table => $rows) {
            foreach ($rows as $row) {
                $this->getDatabaseConnection()->insert($table, $row);
            }
        }
    }

    public function testSavesTheSameRowsAsExponential(): void
    {
        $handler = $this->getHandler();
        foreach (self::getSteps() as $name => $step) {
            $this->runCalls($handler, $step['calls']);
            self::assertSame(
                self::describeRows($step['rows']),
                self::describeRows($this->loadRows()),
                'After the step "' . $name . '"'
            );
            $this->assertRules();
        }
    }

    public function testReading(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'aliases');

        $alias = $handler->lookup('Aktuells/Jobs');
        self::assertSame([62, ['eng-US', 'gsw-CH', 'ita-IT']], [(int)$alias->destination, $alias->languageCodes]);
        self::assertSame([UrlAlias::LOCATION, false, false], [$alias->type, $alias->isHistory, $alias->isCustom]);
        self::assertEquals(
            [
                ['always-available' => false, 'translations' => ['eng-US' => 'Latest', 'gsw-CH' => 'Aktuells']],
                [
                    'always-available' => false,
                    'translations' => ['eng-US' => 'Jobs', 'gsw-CH' => 'Jobs', 'ita-IT' => 'Jobs'],
                ],
            ],
            $alias->pathData
        );
        foreach (['Latest/Jobs', 'latest/jobs'] as $path) {
            self::assertEquals($alias, $handler->lookup($path), $path);
        }
        self::assertEquals($alias, $handler->loadUrlAlias($alias->id));

        // Below a location that has another address in each language
        $alias = $handler->lookup('Ueber-uus/MANNSCHAFT2/Vorstand');
        self::assertSame([63, ['gsw-CH'], false], [(int)$alias->destination, $alias->languageCodes, $alias->isHistory]);
        self::assertSame(['gsw-CH' => 'Vorstand', 'eng-US' => 'Board'], array_reverse($alias->pathData[2]['translations']));
        self::assertSame(63, (int)$handler->lookup('About/Team/Vorstand')->destination);
        self::assertSame(64, (int)$handler->lookup('Ueber-uus/MANNSCHAFT2/Vorstand/Chefin')->destination);

        // Former addresses, their own or of an element above
        foreach (['Neuigkeite', 'Aktuells/Luut', 'Neuigkeite/Luut', 'Latest/Team', 'Neuigkeite/Luut/Vorstand'] as $path) {
            self::assertTrue($handler->lookup($path)->isHistory, $path);
        }
        self::assertSame(61, (int)$handler->lookup('Neuigkeite/Luut')->destination);

        // Custom aliases and what is below them
        $alias = $handler->lookup('luut');
        self::assertSame([61, ['gsw-CH', 'ita-IT']], [(int)$alias->destination, $alias->languageCodes]);
        self::assertSame([true, true, false], [$alias->isCustom, $alias->forward, $alias->isHistory]);
        self::assertFalse($handler->lookup('team/chum')->forward);
        self::assertSame(62, (int)$handler->lookup('luut/da')->destination);
        $alias = $handler->lookup('aamelde');
        self::assertSame([UrlAlias::RESOURCE, 'user/login'], [$alias->type, $alias->destination]);
        self::assertSame(UrlAlias::VIRTUAL, $handler->lookup('team')->type);

        foreach (['nobody', 'Aktuells/nobody', 'MANNSCHAFT2', 'Vorstand'] as $path) {
            self::assertNotFound(static function () use ($handler, $path): UrlAlias {
                return $handler->lookup($path);
            }, $path);
        }
        self::assertNotFound(static function () use ($handler): UrlAlias {
            return $handler->loadUrlAlias('0-' . md5('nobody'));
        }, 'id');
    }

    public function testLists(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'aliases');

        self::assertSame(['About/Team', 'Ueber-uus/MANNSCHAFT2'], self::getPaths($handler->listURLAliasesForLocation(61)));
        self::assertSame(['Latest/Jobs'], self::getPaths($handler->listURLAliasesForLocation(62)));
        $custom = self::getPaths($handler->listURLAliasesForLocation(61, true));
        sort($custom);
        self::assertSame(['luut', 'team/chum', 'team/people'], $custom);
        self::assertSame([], $handler->listURLAliasesForLocation(4711));

        $handler->createGlobalUrlAlias('module:user/login', 'sign-in', false, 'eng-US');
        $handler->createGlobalUrlAlias('module:user/register', 'sign-up', false, 'eng-US');
        $all = self::getPaths($handler->listGlobalURLAliases());
        self::assertCount(4, $all);
        self::assertEqualsCanonicalizing(['aamelde', 'accedi', 'sign-in', 'sign-up'], $all);
        for ($offset = 0; $offset < 6; ++$offset) {
            foreach ([0, 1, 3, 9] as $limit) {
                self::assertSame(
                    array_slice($all, $offset, $limit),
                    self::getPaths($handler->listGlobalURLAliases(null, $offset, $limit)),
                    "from $offset, $limit"
                );
            }
        }
        self::assertSame(['aamelde'], self::getPaths($handler->listGlobalURLAliases('gsw-CH')));
        self::assertEqualsCanonicalizing(
            ['sign-in', 'sign-up'],
            self::getPaths($handler->listGlobalURLAliases('eng-US'))
        );
        self::assertSame([], $handler->listGlobalURLAliases('ger-DE'));
    }

    public function testAliasesThatCannotBeCreated(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'aliases');
        $before = $this->loadRows();

        foreach ([
            'an address in a language with a bit' => ['About', 61, 'gsw-CH'],
            'an address in an extra language' => ['Aktuells', 61, 'eng-US'],
            'the same in another extra language' => ['Aktuells', 61, 'ita-IT'],
            'an alias of another location' => ['luut', 62, 'gsw-CH'],
            'the same with a bit' => ['luut', 62, 'eng-US'],
            'the same alias' => ['luut', 61, 'gsw-CH'],
        ] as $name => [$path, $locationId, $languageCode]) {
            try {
                $handler->createCustomUrlAlias($locationId, $path, true, $languageCode);
                self::fail($name);
            } catch (ForbiddenException $e) {
                self::assertSame($before, $this->loadRows(), $name);
            }
        }

        $handler->createGlobalUrlAlias('module:' . str_repeat('x', 248), 'long', false, 'gsw-CH');
        $before = $this->loadRows();
        try {
            $handler->createGlobalUrlAlias('module:' . str_repeat('ü', 125), 'a/b/c', false, 'gsw-CH');
            self::fail('A destination of 257 bytes');
        } catch (InvalidArgumentException $e) {
            self::assertSame($before, $this->loadRows(), 'no places for an alias that is not saved');
        }
    }

    public function testRemovingWhatIsAbove(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'aliases');
        $handler->createCustomUrlAlias(62, 'team/people/da', true, 'gsw-CH');

        $handler->removeURLAliases([$handler->loadUrlAlias($handler->lookup('team/people')->id)]);
        self::assertSame(UrlAlias::VIRTUAL, $handler->lookup('team/people')->type);
        self::assertSame(62, (int)$handler->lookup('team/people/da')->destination);
        $this->assertRules();

        // An alias of 62 is below one of 61
        $handler->locationDeleted(61);
        self::assertSame(62, (int)$handler->lookup('luut/da')->destination);
        self::assertSame(UrlAlias::VIRTUAL, $handler->lookup('luut')->type);
        self::assertNotFound(static function () use ($handler): UrlAlias {
            return $handler->lookup('About/Team');
        }, 'its address');
        self::assertNotFound(static function () use ($handler): UrlAlias {
            return $handler->lookup('Ueber-uus/MANNSCHAFT2/Vorstand');
        }, 'below it');
        $this->assertRules();
    }

    public function testTranslationThatIsGoneBecomesHistory(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'children');

        $handler->archiveUrlAliasesForDeletedTranslations(61, 60, ['eng-US', 'gsw-CH']);
        self::assertFalse($handler->lookup('Aktuells/Mannschaft')->isHistory);
        $handler->archiveUrlAliasesForDeletedTranslations(61, 60, ['eng-US']);
        self::assertTrue($handler->lookup('Aktuells/Mannschaft')->isHistory);
        self::assertFalse($handler->lookup('Aktuells/Team')->isHistory);
        $this->assertRules();
    }

    public function testCopy(): void
    {
        $locationGateway = $this->createMock(LocationGateway::class);
        $locationGateway->method('getSubtreeContent')->willReturnMap([
            [61, false, [['node_id' => 61], ['node_id' => 63], ['node_id' => 64]]],
            [161, false, [['node_id' => 161], ['node_id' => 163], ['node_id' => 164]]],
        ]);
        $handler = $this->getHandler(null, ExtraLanguagesGuard::STATE_ENABLED, null, $locationGateway);
        $this->runSteps($handler, 'aliases');
        $before = $this->loadRows();

        $this->runCalls($handler, [
            ['publish', 161, 60, 'Team', 'eng-US'],
            ['publish', 161, 60, 'Mannschaft', 'gsw-CH'],
        ]);
        $handler->locationCopied(61, 161, 60);

        foreach ([
            'Aktuells/Mannschaft' => 161,
            'Latest/Team' => 161,
            'Aktuells/Mannschaft/Vorstand' => 163,
            'Latest/Team/Board' => 163,
            'Aktuells/Mannschaft/Vorstand/Chefin' => 164,
            'Ueber-uus/MANNSCHAFT2/Vorstand' => 63,
        ] as $path => $locationId) {
            $alias = $handler->lookup($path);
            self::assertSame([$locationId, false], [(int)$alias->destination, $alias->isHistory], $path);
        }
        $this->assertRules();
        // Two addresses are new; the one of 161 took the place of a former one, if there was one with its text
        self::assertCount(1, $handler->listURLAliasesForLocation(164));
        self::assertCount(2, $handler->listURLAliasesForLocation(163));
        self::assertCount(count($before[Gateway::TABLE]) + 1, $this->loadRows()[Gateway::TABLE]);
    }

    public function testCleaning(): void
    {
        $handler = $this->getHandler();
        $this->runSteps($handler, 'aliases');
        foreach (['60' => 1, '61' => 70, '62' => 60, '63' => 61, '64' => 63, '70' => 1, '71' => 1, '72' => 70, '73' => 70] as $id => $parentId) {
            $this->insertLocation((int)$id, $parentId);
        }
        $before = $this->loadRows();
        self::assertSame(0, $handler->deleteCorruptedUrlAliases());
        self::assertSame($before, $this->loadRows());

        $connection = $this->getDatabaseConnection();
        $row = [
            'text' => 'x', 'text_md5' => md5('x'), 'action' => 'eznode:61', 'action_type' => 'eznode', 'is_alias' => 0,
            'is_original' => 0, 'alias_redirects' => 1, 'language_id' => 1000000001,
        ];
        $connection->insert(Gateway::TABLE, ['id' => 901, 'link' => 902, 'parent' => 0] + $row);
        $connection->insert(Gateway::TABLE, ['id' => 903, 'link' => 903, 'parent' => 904] + $row);
        $connection->insert(
            Gateway::TABLE,
            ['id' => 905, 'link' => 905, 'parent' => 0, 'action' => 'eznode:999', 'language_id' => 1000000003] + $row
        );
        self::assertSame(3, $handler->deleteCorruptedUrlAliases());
        self::assertSame($before, $this->loadRows());

        // A former address that leads to one which is not there leads to the present one again
        $connection->update(
            Gateway::TABLE,
            ['link' => 999],
            ['text_md5' => md5('luut'), 'is_original' => 0, 'action' => 'eznode:61']
        );
        $handler->repairBrokenUrlAliasesForLocation(61);
        self::assertSame($before[Gateway::TABLE], $this->loadRows()[Gateway::TABLE]);
    }

    public function testNothingIsAskedWithoutExtraLanguages(): void
    {
        $gateway = $this->createMock(Gateway::class);
        foreach ((new ReflectionClass(Gateway::class))->getMethods(ReflectionMethod::IS_ABSTRACT) as $method) {
            $gateway->expects($this->never())->method($method->getName());
        }

        $calls = $rows = [];
        foreach ([true, false] as $isKnown) {
            // An empty database, in which the numbers start at the same one
            $this->handler = $this->connection = null;
            $this->setUp();
            $log = [];
            $handler = $this->getHandler($gateway, null, $this->createRecorder($log));
            if (!$isKnown) {
                // As made by a program that does not know the service
                $handler = (new ReflectionClass(Handler::class))->newInstance(
                    ...array_map(
                        static function (string $name) use ($handler) {
                            $property = new ReflectionProperty(Handler::class, $name);
                            if (\PHP_VERSION_ID < 80100) {
                                $property->setAccessible(true);
                            }

                            return $property->getValue($handler);
                        },
                        [
                            'gateway', 'mapper', 'locationGateway', 'languageHandler', 'slugConverter',
                            'contentGateway', 'maskGenerator', 'transactionHandler',
                        ]
                    )
                );
            }
            foreach (self::getSteps() as $step) {
                $this->runCalls($handler, array_values(array_filter(array_map(
                    static function (array $call): ?array {
                        if ($call[0] === 'remove') {
                            return $call[1] === 'accedi' ? null : $call;
                        }

                        return str_replace(['gsw-CH', 'ita-IT'], ['ger-DE', 'eng-US'], $call);
                    },
                    array_filter($step['calls'], static function (array $call): bool {
                        return !in_array('ita-IT', $call, true);
                    })
                ))));
                $handler->listURLAliasesForLocation(61);
                $handler->listURLAliasesForLocation(61, true);
                $handler->listGlobalURLAliases();
                $handler->loadUrlAlias($handler->lookup('News')->id);
            }
            $handler->archiveUrlAliasesForDeletedTranslations(60, 1, ['eng-US']);
            $handler->repairBrokenUrlAliasesForLocation(60);
            $handler->deleteCorruptedUrlAliases();
            $calls[] = $log;
            $rows[] = self::describeRows($this->loadRows());
        }
        self::assertGreaterThan(100, count($calls[0]));
        self::assertSame($calls[1], $calls[0]);
        self::assertSame($rows[1], $rows[0]);
    }

    public function testRefusesToSaveAsLongAsNotEverythingCanBeSaved(): void
    {
        $this->runSteps($this->getHandler(), 'aliases');
        $handler = $this->createHandlerThatCannotSave();
        self::assertSame(63, (int)$handler->lookup('Ueber-uus/MANNSCHAFT2/Vorstand')->destination);
        $before = $this->loadRows();
        foreach ([
            ['publish', 61, 70, 'New', 'gsw-CH'],
            ['alias', 'new', 61, 'gsw-CH', true],
            ['remove', 'luut'],
            ['removeTranslation', 61, 'gsw-CH'],
            ['delete', 61],
        ] as $call) {
            try {
                $this->runCalls($handler, [$call]);
                self::fail($call[0]);
            } catch (RuntimeException $e) {
                self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage(), $call[0]);
            }
        }
        self::assertSame($before, $this->loadRows());
    }

    private function runSteps(
        Handler $handler,
        string $last
    ): void {
        foreach (self::getSteps() as $name => $step) {
            $this->runCalls($handler, $step['calls']);
            if ($name === $last) {
                return;
            }
        }
        self::fail("There is no step \"$last\"");
    }

    private function getHandler(
        ?Gateway $gateway = null,
        ?string $state = ExtraLanguagesGuard::STATE_ENABLED,
        ?UrlAliasGateway $mainGateway = null,
        ?LocationGateway $locationGateway = null
    ): Handler {
        $connection = $this->getDatabaseConnection();

        return $this->createHandler(
            $mainGateway ?? $this->createMainGateway(),
            $gateway ?? new DoctrineDatabase($connection),
            new MainLanguageGateway($this->getDatabaseHandler()),
            new LanguageGateway($connection),
            $this->getDefinitionBasedTransformationProcessor(),
            $state,
            true,
            $locationGateway
        );
    }

    private function createHandlerThatCannotSave(): Handler
    {
        $connection = $this->getDatabaseConnection();

        // In an installation every writing method of this gateway asks the guard as well
        return $this->createHandler(
            $this->createMainGateway(),
            new DoctrineDatabase($connection),
            new MainLanguageGateway($this->getDatabaseHandler()),
            new LanguageGateway($connection),
            $this->getDefinitionBasedTransformationProcessor(),
            ExtraLanguagesGuard::STATE_ENABLED,
            false
        );
    }

    private function createMainGateway(): UrlAliasGateway
    {
        // Only for the codes of the languages in the masks
        $this->languageHandler = new LanguageHandler(
            new MainLanguageGateway($this->getDatabaseHandler()),
            new LanguageMapper()
        );

        return new MainGateway($this->getDatabaseHandler(), $this->getLanguageMaskGenerator());
    }

    /**
     * @param list<array{string, array<mixed>}> $log gets the name and the arguments of every call
     */
    private function createRecorder(array &$log): UrlAliasGateway
    {
        $gateway = $this->createMainGateway();
        $recorder = $this->createMock(UrlAliasGateway::class);
        foreach ((new ReflectionClass(UrlAliasGateway::class))->getMethods(ReflectionMethod::IS_ABSTRACT) as $method) {
            $name = $method->getName();
            $recorder->method($name)->willReturnCallback(
                static function (...$arguments) use (&$log, $gateway, $name) {
                    $log[] = [$name, $arguments];

                    return $gateway->$name(...$arguments);
                }
            );
        }

        return $recorder;
    }

    private function insertLocation(
        int $id,
        int $parentId
    ): void {
        $this->getDatabaseConnection()->insert(
            'ezcontentobject_tree',
            [
                'node_id' => $id,
                'main_node_id' => $id,
                'parent_node_id' => $parentId,
                'contentobject_id' => $id,
                'remote_id' => (string)$id,
                'path_string' => "/1/$id/",
                'depth' => 1,
            ]
        );
    }

    /**
     * @return array<string, list<array{int, int, int, string, string, int, int, int, int}>>
     */
    private function loadRows(): array
    {
        $rows = [];
        foreach ([UrlAliasGateway::TABLE => 'lang_mask', Gateway::TABLE => 'language_id'] as $table => $language) {
            foreach ($this->getDatabaseConnection()->fetchAllAssociative(
                "SELECT * FROM $table ORDER BY parent, text_md5, $language"
            ) as $row) {
                self::assertSame(md5(mb_strtolower((string)$row['text'])), $row['text_md5']);
                self::assertSame(explode(':', (string)$row['action'])[0], $row['action_type']);
                $rows[$table][] = [
                    (int)$row['id'], (int)$row['link'], (int)$row['parent'], (string)$row['text'],
                    (string)$row['action'], (int)$row[$language], (int)$row['is_alias'], (int)$row['is_original'],
                    (int)$row['alias_redirects'],
                ];
            }
        }

        return $rows;
    }

    /**
     * One destination for a text, and nothing that leads nowhere.
     */
    private function assertRules(): void
    {
        $rows = $this->loadRows();
        $ids = $destinations = [];
        foreach ($rows as $table => $rowsOfTable) {
            foreach ($rowsOfTable as [$id, , $parent, $text, $action, , , $isOriginal]) {
                $ids[$id][$table] = true;
                if ($isOriginal === 1 && $action !== UrlAliasGateway::NOP_ACTION) {
                    $destinations[$parent . '/' . mb_strtolower($text)][$action] = true;
                }
            }
        }
        foreach ($destinations as $place => $actions) {
            self::assertCount(1, $actions, $place . ' has several destinations');
        }
        foreach ($rows as $table => $rowsOfTable) {
            foreach ($rowsOfTable as [$id, $link, $parent, $text, , $language, $isAlias, $isOriginal]) {
                self::assertTrue($parent === 0 || isset($ids[$parent]), "$table: the parent of $text is missing");
                if ($table === UrlAliasGateway::TABLE) {
                    self::assertLessThan(8, $language, "$text: the id of an extra language in a mask");

                    continue;
                }
                self::assertArrayHasKey($link, $ids, "$table: $text leads nowhere");
                if ($isOriginal === 1 && $isAlias === 0) {
                    self::assertArrayHasKey(UrlAliasGateway::TABLE, $ids[$id], "$text: not the element of the main language");
                }
            }
        }
    }

    /**
     * @param UrlAlias[] $aliases
     *
     * @return list<string> in the first language of each element
     */
    private static function getPaths(array $aliases): array
    {
        return array_map(
            static function (UrlAlias $alias): string {
                return implode('/', array_map(
                    static function (array $element) use ($alias): string {
                        foreach ($alias->languageCodes as $code) {
                            if (isset($element['translations'][$code])) {
                                return $element['translations'][$code];
                            }
                        }

                        return (string)reset($element['translations']);
                    },
                    $alias->pathData
                ));
            },
            array_values($aliases)
        );
    }

    /**
     * @param callable(): UrlAlias $call
     */
    private static function assertNotFound(
        callable $call,
        string $message
    ): void {
        try {
            $call();
        } catch (NotFoundException $e) {
            return;
        }
        self::fail($message);
    }
}
