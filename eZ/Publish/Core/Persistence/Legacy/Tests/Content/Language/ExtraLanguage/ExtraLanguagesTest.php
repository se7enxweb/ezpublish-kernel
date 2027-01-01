<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\Language\ExtraLanguage;

use eZ\Publish\API\Repository\Exceptions\NotFoundException;
use eZ\Publish\Core\Base\Exceptions\InvalidArgumentException;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway as LanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\NoFreePlaceException;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Handler;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Mapper;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData;
use eZ\Publish\SPI\Persistence\Content\Language;
use eZ\Publish\SPI\Persistence\Content\Language\CreateStruct;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Handler
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\MaskGenerator
 */
final class ExtraLanguagesTest extends TestCase
{
    private const GSW = 1000000001;
    private const NDS = 1000000003;
    private const ENGLISH = ['id' => 2, 'locale' => 'eng-GB', 'name' => 'English', 'disabled' => 0];

    /**
     * @dataProvider provideDataForNothingIsAskedWithoutTheState
     */
    public function testNothingIsAskedWithoutTheState(?string $state): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->never())->method(self::anything());
        $extraLanguages = new ExtraLanguages($this->createGuard($state), $gateway);

        self::assertSame([], $extraLanguages->loadLanguages());
        self::assertSame([], $extraLanguages->loadContentTranslations([7]));
        self::assertSame([], $extraLanguages->loadContentTypeNames([7]));
        self::assertSame([], $extraLanguages->loadObjectStateTranslations(Gateway::OBJECT_STATE, [7]));
        $extraLanguages->requireMainLanguage('mainLanguageCode', 'content type', 'gsw-CH');
        self::assertFalse($extraLanguages->isExtraLanguage('gsw-CH'));
        $extraLanguages->saveContentTranslations(7, 1, ['eng-GB'], 'eng-GB');
        $extraLanguages->deleteContentTranslations(7);
        self::assertFalse($extraLanguages->deleteContentTranslation(7, 'gsw-CH'));
        $extraLanguages->saveContentTypeNames(7, 0, ['eng-GB' => 'Folder']);
        $extraLanguages->deleteContentTypeNames(7, 0);
        $extraLanguages->publishContentTypeNames(7, 1, 0);
        $extraLanguages->deleteNamesWithoutContentType();
        $extraLanguages->saveObjectStateTranslations(Gateway::OBJECT_STATE, 7, ['eng-GB' => 'Open'], []);
        $extraLanguages->deleteObjectStateTranslations(Gateway::OBJECT_STATE, 7);

        $handler = new Handler($this->createLanguageGateway(), new Mapper(), $extraLanguages);
        self::assertSame(['eng-GB'], $this->getCodes($handler->loadAll()));
        $this->expectException(NotFoundException::class);
        $handler->loadByLanguageCode('gsw-CH');
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForNothingIsAskedWithoutTheState(): iterable
    {
        yield [null];
        yield ['disabled'];
    }

    public function testTranslationsAreGrouped(): void
    {
        $gateway = $this->createMock(Gateway::class);
        $row = ['contentobject_id' => 7, 'version' => 2, 'is_edited' => 0];
        $gateway->method('loadContentTranslations')->willReturn([
            ['language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Zwöi'] + $row,
            ['language_id' => self::NDS, 'locale' => 'nds-DE', 'name' => null, 'is_edited' => 1] + $row,
        ]);
        $gateway->method('loadContentTypeTranslations')->willReturn([
            ['contentclass_id' => 3, 'contentclass_version' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Ordner'],
        ]);
        $gateway->method('loadObjectStateTranslations')->willReturn([
            ['owner_id' => 4, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Offe', 'description' => ''],
        ]);
        $extraLanguages = new ExtraLanguages($this->createGuard('enabled'), $gateway);

        self::assertSame(
            [7 => [2 => [
                'languageCodes' => ['gsw-CH', 'nds-DE'],
                'initialLanguageCode' => 'nds-DE',
                'names' => ['gsw-CH' => 'Zwöi'],
            ]]],
            $extraLanguages->loadContentTranslations([7])
        );
        self::assertSame([3 => [1 => ['gsw-CH' => 'Ordner']]], $extraLanguages->loadContentTypeNames([3]));
        self::assertSame(
            [4 => ['gsw-CH' => ['name' => 'Offe', 'description' => '']]],
            $extraLanguages->loadObjectStateTranslations(Gateway::OBJECT_STATE, [4])
        );
    }

    public function testLanguageHandler(): void
    {
        $handler = $this->createHandler();

        self::assertSame(['eng-GB', 'gsw-CH', 'nds-DE'], $this->getCodes($handler->loadAll()));
        self::assertSame('gsw-CH', $handler->load(self::GSW)->languageCode);
        self::assertSame(self::NDS, $handler->loadByLanguageCode('nds-DE')->id);
        self::assertSame(['eng-GB', 'nds-DE'], $this->getCodes($handler->loadList([2, self::NDS])));
        self::assertSame(['eng-GB', 'gsw-CH'], $this->getCodes($handler->loadListByLanguageCodes(['gsw-CH', 'eng-GB'])));

        $this->expectException(NotFoundException::class);
        $handler->load(1000000005);
    }

    public function testNoExtraLanguageGetsIntoAMask(): void
    {
        $generator = new MaskGenerator($this->createHandler());

        self::assertSame(3, $generator->generateLanguageMaskFromLanguageIds([2, self::GSW], true));
        self::assertSame(2, $generator->generateLanguageMaskFromLanguageCodes(['eng-GB', 'gsw-CH']));
        self::assertSame(0, $generator->generateLanguageIndicator('gsw-CH', false));
        self::assertSame(1, $generator->generateLanguageIndicator('gsw-CH', true));
        self::assertSame(3, $generator->generateLanguageIndicator('eng-GB', true));
    }

    public function testOnlyExtraLanguagesAreSavedHere(): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->method('loadLanguages')->willReturn([
            ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
            ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 0],
        ]);
        $gateway->expects($this->once())->method('replaceContentTranslations')
            ->with(9, 2, [self::GSW => false, self::NDS => true]);
        $gateway->expects($this->once())->method('deleteContentTranslations')->with(9, null, self::GSW);
        $gateway->expects($this->once())->method('replaceContentTypeTranslations')
            ->with(7, 1, [self::GSW => 'Ordner']);
        $gateway->expects($this->once())->method('replaceObjectStateTranslations')
            ->with(Gateway::OBJECT_STATE, 8, [
                self::GSW => ['name' => 'Offe', 'description' => 'Text'],
                self::NDS => ['name' => 'Apen', 'description' => ''],
            ]);
        $extraLanguages = new ExtraLanguages($this->createGuard('enabled', true), $gateway);

        $extraLanguages->saveContentTranslations(9, 2, ['eng-GB', 'gsw-CH'], 'nds-DE');
        self::assertFalse($extraLanguages->deleteContentTranslation(9, 'eng-GB'));
        self::assertTrue($extraLanguages->deleteContentTranslation(9, 'gsw-CH'));
        $extraLanguages->saveContentTypeNames(
            7,
            1,
            ['always-available' => 'eng-GB', 'eng-GB' => 'Folder', 'gsw-CH' => 'Ordner']
        );
        $extraLanguages->saveObjectStateTranslations(
            Gateway::OBJECT_STATE,
            8,
            ['eng-GB' => 'Open', 'gsw-CH' => 'Offe', 'nds-DE' => 'Apen'],
            ['eng-GB' => 'Text', 'gsw-CH' => 'Text']
        );
    }

    public function testSavingIsRefusedAsLongAsItIsNotComplete(): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->never())->method(self::anything());
        $extraLanguages = new ExtraLanguages($this->createGuard('enabled'), $gateway);
        $language = new Language(['id' => self::GSW, 'languageCode' => 'gsw-CH', 'name' => '', 'isEnabled' => true]);

        foreach ([
            static function () use ($extraLanguages, $language) {
                return $extraLanguages->createLanguage($language);
            },
            static function () use ($extraLanguages, $language) {
                return $extraLanguages->updateLanguage($language);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteLanguage(self::GSW);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->saveContentTranslations(7, 1, [], 'eng-GB');
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteContentTranslations(7);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteContentTranslation(7, 'gsw-CH');
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->saveContentTypeNames(7, 0, []);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteContentTypeNames(7, 0);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->publishContentTypeNames(7, 1, 0);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteNamesWithoutContentType();
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->saveObjectStateTranslations(Gateway::OBJECT_STATE, 7, [], []);
            },
            static function () use ($extraLanguages) {
                return $extraLanguages->deleteObjectStateTranslations(Gateway::OBJECT_STATE, 7);
            },
        ] as $number => $save) {
            try {
                $save();
                self::fail('Not refused: ' . $number);
            } catch (RuntimeException $e) {
                self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());
            }
        }
    }

    /**
     * @param int|string $language
     *
     * @dataProvider provideDataForAnExtraLanguageIsNotTheMainOne
     */
    public function testAnExtraLanguageIsNotTheMainOne($language): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->method('loadLanguages')->willReturn([
            ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
        ]);
        $extraLanguages = new ExtraLanguages($this->createGuard('enabled'), $gateway);
        $extraLanguages->requireMainLanguage('mainLanguageCode', 'content type', 'eng-GB');
        $extraLanguages->requireMainLanguage('mainLanguageCode', 'content type', 2);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('gsw-CH cannot be the main language of the content type');
        $extraLanguages->requireMainLanguage('mainLanguageCode', 'content type', $language);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForAnExtraLanguageIsNotTheMainOne(): iterable
    {
        yield ['gsw-CH'];
        yield [self::GSW];
    }

    public function testANewLanguageIsAnExtraOneWhenNoPlaceIsFree(): void
    {
        $languageGateway = $this->createMock(LanguageGateway::class);
        $languageGateway->method('insertLanguage')->willThrowException(new NoFreePlaceException('Full'));
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->once())->method('insertLanguage')->willReturn(self::GSW);
        $struct = new CreateStruct(['languageCode' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'isEnabled' => true]);

        $extraLanguages = new ExtraLanguages($this->createGuard('enabled', true), $gateway);
        self::assertSame(self::GSW, (new Handler($languageGateway, new Mapper(), $extraLanguages))->create($struct)->id);

        // Without the state it stays as it was
        $extraLanguages = new ExtraLanguages($this->createGuard(null, true), $gateway);
        $this->expectExceptionObject(new NoFreePlaceException('Full'));
        (new Handler($languageGateway, new Mapper(), $extraLanguages))->create($struct);
    }

    public function testAnExtraLanguageIsChangedInItsOwnTable(): void
    {
        $languageGateway = $this->createMock(LanguageGateway::class);
        $languageGateway->expects($this->never())->method(self::anything());
        $language = new Language(['id' => self::GSW, 'languageCode' => 'gsw-CH', 'name' => '', 'isEnabled' => true]);
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->once())->method('updateLanguage')->with($language);
        $gateway->expects($this->exactly(2))->method('isLanguageUsed')->with(self::GSW)->willReturn(false, true);
        $gateway->expects($this->once())->method('deleteLanguage')->with(self::GSW);
        $handler = new Handler(
            $languageGateway,
            new Mapper(),
            new ExtraLanguages($this->createGuard('enabled', true), $gateway)
        );

        $handler->update($language);
        $handler->delete(self::GSW);
        $this->expectException(LogicException::class);
        $handler->delete(self::GSW);
    }

    private function createGuard(
        ?string $state,
        bool $isSavingSupported = false
    ): ExtraLanguagesGuard {
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('getValue')->willReturn($state);

        return new ExtraLanguagesGuard($siteData, null, null, $isSavingSupported);
    }

    private function createHandler(): Handler
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->method('loadLanguages')->willReturn([
            ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
            ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 0],
        ]);

        return new Handler(
            $this->createLanguageGateway(),
            new Mapper(),
            new ExtraLanguages($this->createGuard('enabled'), $gateway)
        );
    }

    private function createLanguageGateway(): LanguageGateway
    {
        $gateway = $this->createMock(LanguageGateway::class);
        $gateway->method('loadAllLanguagesData')->willReturn([self::ENGLISH]);
        $gateway->method('loadLanguageListData')->willReturnCallback(
            static function (array $ids): array {
                return in_array(2, $ids, true) ? [self::ENGLISH] : [];
            }
        );
        $gateway->method('loadLanguageListDataByLanguageCode')->willReturnCallback(
            static function (array $codes): array {
                return in_array('eng-GB', $codes, true) ? [self::ENGLISH] : [];
            }
        );

        return $gateway;
    }

    /**
     * @param iterable<Language> $languages
     *
     * @return list<string>
     */
    private function getCodes(iterable $languages): array
    {
        $codes = [];
        foreach ($languages as $language) {
            $codes[] = $language->languageCode;
        }

        return $codes;
    }
}
