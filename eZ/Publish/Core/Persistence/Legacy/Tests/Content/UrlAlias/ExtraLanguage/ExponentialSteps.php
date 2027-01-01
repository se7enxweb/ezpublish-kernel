<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\UrlAlias\ExtraLanguage;

use eZ\Publish\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as LanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway as MainLanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Handler as LanguageHandler;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Mapper as LanguageMapper;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use eZ\Publish\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\ExtraLanguageAliases;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Handler;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Mapper;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\SlugConverter;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData;
use eZ\Publish\Core\Persistence\TransformationProcessor;
use eZ\Publish\SPI\Persistence\TransactionHandler;

/**
 * The steps that Exponential has made as well, see _fixtures/exponential_rows.php, and a handler that makes them.
 *
 * @phpstan-type TStoredRow array{int, int, int, string, string, int, int, int, int}
 * @phpstan-type TStep array{calls: list<list<mixed>>, rows: array<string, list<TStoredRow>>}
 */
trait ExponentialSteps
{
    /**
     * @return array<string, TStep> by name; the rows are those after the step
     */
    protected static function getSteps(): array
    {
        return require __DIR__ . '/_fixtures/exponential_rows.php';
    }

    /**
     * @return array<string, list<array<string, int|string>>> rows by table
     */
    protected static function getLanguageRows(): array
    {
        return [
            'ezcontent_language' => [
                ['id' => 2, 'locale' => 'eng-US', 'name' => 'English', 'disabled' => 0],
                ['id' => 4, 'locale' => 'ger-DE', 'name' => 'German', 'disabled' => 0],
            ],
            LanguageGateway::LANGUAGE_TABLE => [
                ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
                ['id' => 1000000003, 'locale' => 'ita-IT', 'name' => 'Italiano', 'disabled' => 0],
            ],
        ];
    }

    protected function createHandler(
        UrlAliasGateway $urlAliasGateway,
        Gateway $gateway,
        MainLanguageGateway $mainLanguageGateway,
        LanguageGateway $languageGateway,
        TransformationProcessor $processor,
        ?string $state = ExtraLanguagesGuard::STATE_ENABLED,
        bool $isSavingSupported = true,
        ?LocationGateway $locationGateway = null
    ): Handler {
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('getValue')->willReturn($state);
        $guard = new ExtraLanguagesGuard($siteData, null, null, $isSavingSupported);
        $languages = new ExtraLanguages($guard, $languageGateway);
        $languageHandler = new LanguageHandler($mainLanguageGateway, new LanguageMapper(), $languages);
        $maskGenerator = new MaskGenerator($languageHandler);

        return new Handler(
            $urlAliasGateway,
            new Mapper($maskGenerator),
            $locationGateway ?? $this->createMock(LocationGateway::class),
            $languageHandler,
            new SlugConverter($processor, ['transformation' => 'urlalias']),
            $this->createMock(ContentGateway::class),
            $maskGenerator,
            $this->createMock(TransactionHandler::class),
            new ExtraLanguageAliases($guard, $languages, $gateway, $urlAliasGateway)
        );
    }

    /**
     * @param list<list<mixed>> $calls
     */
    protected function runCalls(
        Handler $handler,
        array $calls
    ): void {
        foreach ($calls as $call) {
            switch ($call[0]) {
                case 'publish':
                    $handler->publishUrlAliasForLocation($call[1], $call[2], $call[3], $call[4]);
                    break;
                case 'move':
                    $handler->locationMoved($call[1], $call[2], $call[3]);
                    break;
                case 'alias':
                    $handler->createCustomUrlAlias($call[2], $call[1], $call[4], $call[3]);
                    break;
                case 'global':
                    $handler->createGlobalUrlAlias($call[2], $call[1], $call[4], $call[3]);
                    break;
                case 'remove':
                    $handler->removeURLAliases([$handler->loadUrlAlias('0-' . md5($call[1]))]);
                    break;
                case 'removeTranslation':
                    $handler->translationRemoved([$call[1]], $call[2]);
                    break;
                case 'delete':
                    $handler->locationDeleted($call[1]);
                    break;
                default:
                    self::fail('There is no such call');
            }
        }
    }

    /**
     * The numbers of the elements depend on how often a program asks for a new one. Which rows share one and which row
     * leads to which does not, so the numbers are replaced by the destinations and texts of the rows that have them.
     *
     * An address in a language with a bit has always been saved here with another value for whether it redirects, which
     * only counts for aliases, and a place without a destination as an original one.
     * After several moves, a former one can lead to the element of an earlier place.
     *
     * @param array<string, list<TStoredRow>> $rows by table
     *
     * @return list<string>
     */
    protected static function describeRows(array $rows): array
    {
        $names = [];
        foreach ($rows as $table => $rowsOfTable) {
            foreach ($rowsOfTable as [$id, , , $text, $action, $language]) {
                $names[$id][] = $action . ' ' . $text . ' ' . $language;
            }
        }
        $names = array_map(static function (array $namesOfId): string {
            sort($namesOfId);

            return implode(' + ', $namesOfId);
        }, $names);

        $lines = [];
        foreach ($rows as $table => $rowsOfTable) {
            foreach ($rowsOfTable as [$id, $link, $parent, $text, $action, $language, $isAlias, $isOriginal, $redirects]) {
                $isFormer = !$isOriginal && $action !== UrlAliasGateway::NOP_ACTION;
                $lines[] = sprintf(
                    '%s: %s "%s" -> %s, language %d%s%s%s, link [%s], parent [%s]',
                    $table === 'exp_urlalias' ? 'extra' : 'main',
                    $names[$id],
                    $text,
                    $action,
                    $language,
                    $isAlias ? ', alias' : '',
                    $isFormer ? ', former' : '',
                    $redirects && ($isAlias || $table === 'exp_urlalias') ? ', redirects' : '',
                    !$isFormer || $table === 'exp_urlalias'
                        ? ($link === $id ? 'itself' : ($names[$link] ?? 'nothing'))
                        : 'not compared',
                    $parent === 0 ? 'root' : ($names[$parent] ?? 'nothing')
                );
            }
        }
        sort($lines);

        return $lines;
    }
}
