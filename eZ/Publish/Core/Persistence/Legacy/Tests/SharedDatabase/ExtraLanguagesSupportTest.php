<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\SharedDatabase;

use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExtraLanguagesSupportTest extends TestCase
{
    public function testOlderTagsBundleIsAnObstacle(): void
    {
        // Without the package, and with a version that knows these languages
        self::assertNull(ExtraLanguagesSupport::getObstacle('Missing\Bundle', 'Missing\ExtraLanguages'));
        self::assertNull(ExtraLanguagesSupport::getObstacle(self::class, self::class));

        self::assertStringContainsString(
            'TagsBundle',
            (string)ExtraLanguagesSupport::getObstacle(self::class, 'Missing\ExtraLanguages')
        );
    }

    /**
     * @dataProvider provideDataForSavingWithAnOlderTagsBundle
     */
    public function testSavingWithAnOlderTagsBundle(
        ?string $state,
        bool $isRefused
    ): void {
        $siteData = $this->createMock(SiteData::class);
        // No other question to the database than the one for the state
        $siteData->expects(self::once())->method('getValue')->with(ExtraLanguagesGuard::STATE_NAME)->willReturn($state);
        $guard = new class($siteData, null, null, true) extends ExtraLanguagesGuard {
            protected function getObstacle(): ?string
            {
                return 'Update TagsBundle.';
            }
        };

        if ($isRefused) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Update TagsBundle.');
        }
        $guard->refuseSaving();
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function provideDataForSavingWithAnOlderTagsBundle(): iterable
    {
        yield 'up to 62 languages' => [null, false];
        yield 'more than 62 languages' => [ExtraLanguagesGuard::STATE_ENABLED, true];
        yield 'being switched on' => [ExtraLanguagesGuard::STATE_PENDING, true];
    }

    public function testNotesTheVersionOnce(): void
    {
        $value = null;
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('getValue')->willReturnCallback(static function () use (&$value): ?string {
            return $value;
        });
        $siteData->expects(self::once())->method('setValue')->willReturnCallback(
            static function (string $name, string $newValue) use (&$value): void {
                $value = $newValue;
            }
        );

        $support = new ExtraLanguagesSupport($siteData);
        self::assertNull($support->register());
        self::assertSame(ExtraLanguagesSupport::getEntry(), $value);
        self::assertNull($support->register());
    }
}
