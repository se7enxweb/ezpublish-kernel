<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Bundle\EzPublishCoreBundle\Tests\Command;

use eZ\Bundle\EzPublishCoreBundle\Command\DeleteContentTranslationCommand;
use eZ\Publish\API\Repository\ContentService;
use eZ\Publish\API\Repository\PermissionResolver;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\UserService;
use eZ\Publish\API\Repository\Values\Content\Content;
use eZ\Publish\API\Repository\Values\Content\ContentInfo;
use eZ\Publish\API\Repository\Values\Content\ContentMetadataUpdateStruct;
use eZ\Publish\API\Repository\Values\User\User;
use eZ\Publish\Core\Base\Exceptions\InvalidArgumentException;
use eZ\Publish\Core\Repository\Values\Content\VersionInfo;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * No question may be open within a transaction: on SQLite nobody else could save until it is answered.
 *
 * @covers \eZ\Bundle\EzPublishCoreBundle\Command\DeleteContentTranslationCommand
 */
final class DeleteContentTranslationCommandTest extends TestCase
{
    private const MAIN = 'eng-GB';
    private const OTHER = 'ger-DE';

    /** @var string[] what the command did, in this order */
    private $steps = [];

    public function testNoAsAnswerChangesNothing(): void
    {
        $display = $this->runCommand(self::OTHER, [false], [1, 1]);

        self::assertSame(['question'], $this->steps);
        self::assertStringContains('Nothing has been changed', $display);
    }

    public function testNoAsLastAnswerDoesNotChangeTheMainTranslationEither(): void
    {
        $display = $this->runCommand(self::MAIN, [self::OTHER, false], [1, 1]);

        self::assertSame(['question', 'question'], $this->steps);
        self::assertStringContains('Nothing has been changed', $display);
    }

    public function testAnotherTranslationIsDeleted(): void
    {
        $display = $this->runCommand(self::OTHER, [true], [1, 1]);

        self::assertSame(['question', 'begin', 'delete ger-DE', 'commit'], $this->steps);
        self::assertStringContains('Translation deleted', $display);
    }

    public function testTheMainTranslationIsDeleted(): void
    {
        $display = $this->runCommand(self::MAIN, [self::OTHER, true], [1, 1]);

        self::assertSame(
            ['question', 'question', 'begin', 'main language ger-DE', 'delete eng-GB', 'commit'],
            $this->steps
        );
        self::assertStringContains('Translation deleted', $display);
    }

    public function testNothingIsDeletedWhenTheContentHasChangedInTheMeantime(): void
    {
        try {
            $this->runCommand(self::OTHER, [true], [1, 2]);
            self::fail('The command has deleted something it did not ask about.');
        } catch (RuntimeException $e) {
            self::assertStringContains('has been changed in the meantime', $e->getMessage());
        }

        self::assertSame(['question', 'begin', 'rollback'], $this->steps);
    }

    public function testTheMainTranslationStaysWhenNobodyChoosesAnother(): void
    {
        try {
            $this->runCommand(self::MAIN, [null], [1, 1]);
            self::fail('Nobody has chosen another main translation.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContains('before another one is chosen', $e->getMessage());
        }

        self::assertSame(['question'], $this->steps);
    }

    /**
     * @param array $answers
     * @param int[] $versionNumbers the published version, each time the command loads it
     */
    private function runCommand(string $languageCode, array $answers, array $versionNumbers): string
    {
        $step = function (string $step): void {
            $this->steps[] = $step;
        };

        $contentInfo = new ContentInfo(['id' => 52, 'name' => 'Test', 'mainLanguageCode' => self::MAIN]);
        $versions = array_map(static function (int $versionNo) use ($contentInfo): VersionInfo {
            return new VersionInfo([
                'versionNo' => $versionNo,
                'languageCodes' => [self::MAIN, self::OTHER],
                'contentInfo' => $contentInfo,
            ]);
        }, $versionNumbers);

        $content = $this->createMock(Content::class);
        $content->method('__get')->with('contentInfo')->willReturn($contentInfo);

        $contentService = $this->createMock(ContentService::class);
        $contentService->method('loadVersionInfoById')->willReturnOnConsecutiveCalls(...$versions);
        $contentService->method('newContentMetadataUpdateStruct')->willReturn(new ContentMetadataUpdateStruct());
        $contentService->method('updateContentMetadata')->willReturnCallback(
            static function (ContentInfo $info, ContentMetadataUpdateStruct $struct) use ($step, $content): Content {
                $step('main language ' . $struct->mainLanguageCode);

                return $content;
            }
        );
        $contentService->method('deleteTranslation')->willReturnCallback(
            static function (ContentInfo $info, string $languageCode) use ($step): void {
                $step('delete ' . $languageCode);
            }
        );

        $userService = $this->createMock(UserService::class);
        $userService->method('loadUserByLogin')->willReturn($this->createMock(User::class));

        $repository = $this->createMock(Repository::class);
        $repository->method('getContentService')->willReturn($contentService);
        $repository->method('getUserService')->willReturn($userService);
        $repository->method('getPermissionResolver')->willReturn($this->createMock(PermissionResolver::class));
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollback' => 'rollback'] as $method => $name) {
            $repository->method($method)->willReturnCallback(static function () use ($step, $name): void {
                $step($name);
            });
        }

        $helper = $this->createMock(QuestionHelper::class);
        $helper->method('getName')->willReturn('question');
        $helper->method('ask')->willReturnCallback(
            static function (InputInterface $input, OutputInterface $output, Question $question) use ($step, &$answers) {
                $step('question');

                return array_shift($answers);
            }
        );

        $command = new DeleteContentTranslationCommand($repository);
        $command->setHelperSet(new HelperSet(['question' => $helper]));
        $tester = new CommandTester($command);
        $tester->execute(['content-id' => 52, 'language-code' => $languageCode]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame([], $answers, 'Every question was asked.');

        return $tester->getDisplay();
    }

    private static function assertStringContains(string $part, string $text): void
    {
        self::assertNotFalse(strpos($text, $part), sprintf('"%s" is not in "%s".', $part, $text));
    }
}
