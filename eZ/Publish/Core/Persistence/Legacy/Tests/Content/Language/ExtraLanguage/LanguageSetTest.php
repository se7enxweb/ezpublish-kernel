<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\Language\ExtraLanguage;

use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet
 */
final class LanguageSetTest extends TestCase
{
    private const FIRST = LanguageSet::FIRST_EXTRA_ID;

    /**
     * @dataProvider provideDataForIsExtraId
     */
    public function testIsExtraId(
        int $id,
        bool $isExtra
    ): void {
        self::assertSame($isExtra, LanguageSet::isExtraId($id));
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForIsExtraId(): iterable
    {
        yield [self::FIRST, true];
        yield [self::FIRST + 2, true];
        yield 'below the first id' => [self::FIRST - 2, false];
        yield 'even' => [self::FIRST + 1, false];
        yield 'a bit' => [1 << 30, false];
        yield 'a bit with "always available"' => [(1 << 30) + 1, false];
        yield [(1 << 30) + 3, true];
        yield 'the last bit' => [1 << 62, false];
        yield 'the last bit with "always available"' => [(1 << 62) + 1, false];
        yield [0, false];
        yield [-1, false];
    }

    public function testAnExtraLanguageIsNeverInTheMask(): void
    {
        $set = LanguageSet::fromLanguageIds([self::FIRST + 2, 4, self::FIRST, 1 << 62, 4], true);

        self::assertSame((1 << 62) | 4 | 1, $set->getMask());
        self::assertSame([self::FIRST, self::FIRST + 2], $set->getExtraIds());
        self::assertSame([4, 1 << 62, self::FIRST, self::FIRST + 2], $set->getLanguageIds());
        self::assertTrue($set->isAlwaysAvailable());

        $onlyExtra = LanguageSet::fromLanguageIds([self::FIRST]);
        self::assertSame(0, $onlyExtra->getMask());
        self::assertFalse($onlyExtra->isEmpty());
        self::assertFalse($onlyExtra->isAlwaysAvailable());
    }

    public function testChangesGiveAnotherSet(): void
    {
        $set = LanguageSet::fromMask(3, [self::FIRST]);
        $more = $set->with(8)->with(self::FIRST + 2)->with(8);

        self::assertSame([2, self::FIRST], $set->getLanguageIds());
        self::assertSame([2, 8, self::FIRST, self::FIRST + 2], $more->getLanguageIds());
        self::assertTrue($more->has(self::FIRST + 2));
        self::assertTrue($more->has(8));
        self::assertFalse($set->has(self::FIRST + 2));
        self::assertFalse($set->has(8));

        $less = $more->without(self::FIRST)->without(8)->without(8);
        self::assertSame([2, self::FIRST + 2], $less->getLanguageIds());
        self::assertTrue($less->isAlwaysAvailable());
        self::assertTrue($set->union($less)->equals(LanguageSet::fromMask(3, [self::FIRST + 2, self::FIRST])));
        self::assertFalse($set->equals($less));
        self::assertTrue(LanguageSet::fromMask(1)->isEmpty());
    }

    /**
     * @dataProvider provideDataForRefusesOtherIdsAsExtraLanguages
     */
    public function testRefusesOtherIdsAsExtraLanguages(int $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        LanguageSet::fromMask(2, [$id]);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForRefusesOtherIdsAsExtraLanguages(): iterable
    {
        yield [2];
        yield [(1 << 30) + 1];
        yield [0];
    }

    /**
     * @dataProvider provideDataForRefusesANumberThatIsNoLanguage
     */
    public function testRefusesANumberThatIsNoLanguage(int $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        LanguageSet::fromMask(2)->with($id);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForRefusesANumberThatIsNoLanguage(): iterable
    {
        yield [0];
        yield [1];
        yield [3];
        yield [6];
        yield [-2];
        yield [self::FIRST + 1];
    }
}
