<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Bundle\EzPublishCoreBundle\Command;

use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\Values\Content\ContentInfo;
use eZ\Publish\API\Repository\Values\Content\VersionInfo;
use eZ\Publish\Core\Base\Exceptions\InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Exception;
use RuntimeException;

/**
 * Console Command which deletes a given Translation from all the Versions of a given Content Item.
 */
class DeleteContentTranslationCommand extends Command
{
    /** @var \eZ\Publish\API\Repository\Repository */
    private $repository;

    /** @var \eZ\Publish\API\Repository\ContentService */
    private $contentService;

    /** @var \Symfony\Component\Console\Input\InputInterface */
    private $input;

    /** @var \Symfony\Component\Console\Output\OutputInterface */
    private $output;

    /** @var \Symfony\Component\Console\Helper\QuestionHelper */
    private $questionHelper;

    public function __construct(Repository $repository)
    {
        parent::__construct(null);
        $this->repository = $repository;
    }

    /**
     * {@inheritdoc}
     */
    protected function configure()
    {
        $this
            ->setName('ezplatform:delete-content-translation')
            ->addArgument('content-id', InputArgument::REQUIRED, 'Content Object Id')
            ->addArgument(
                'language-code',
                InputArgument::REQUIRED,
                'Language code of the Translation to be deleted'
            )
            ->addOption(
                'user',
                'u',
                InputOption::VALUE_OPTIONAL,
                'eZ Platform username (with Role containing at least Content policies: read, versionread, edit, remove, versionremove)',
                'admin'
            )
            ->setDescription('Delete Translation from all the Versions of a Content Item');
    }

    protected function initialize(InputInterface $input, OutputInterface $output)
    {
        parent::initialize($input, $output);
        $this->input = $input;
        $this->output = $output;
        $this->questionHelper = $this->getHelper('question');
        $this->contentService = $this->repository->getContentService();

        $this->repository->getPermissionResolver()->setCurrentUserReference(
            $this->repository->getUserService()->loadUserByLogin($input->getOption('user'))
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $contentId = (int) ($input->getArgument('content-id'));
        $languageCode = $input->getArgument('language-code');

        if ($contentId === 0) {
            throw new InvalidArgumentException(
                'content-id',
                'Content Object Id has to be an integer'
            );
        }

        $this->output->writeln(
            '<comment>**NOTE**: Make sure to run this command using the same SYMFONY_ENV setting as your eZ Platform installation does</comment>'
        );

        $versionInfo = $this->contentService->loadVersionInfoById($contentId);
        $contentInfo = $versionInfo->contentInfo;

        // All questions come before the transaction: an open one could keep everybody else from saving
        $newMainLanguageCode = null;
        if ($contentInfo->mainLanguageCode === $languageCode) {
            $newMainLanguageCode = $this->askForNewMainLanguage(
                $contentInfo,
                $languageCode,
                // allow to change Main Translation to only those existing in the last Version
                $versionInfo->languageCodes
            );
        }

        // Confirm operation
        $contentName = "#{$contentInfo->id} ($contentInfo->name)";
        $question = new ConfirmationQuestion(
            "Are you sure you want to delete {$languageCode} Translation from the Content {$contentName}? This operation is permanent. [y/N] ",
            false
        );
        if (!$this->questionHelper->ask($this->input, $this->output, $question)) {
            $this->output->writeln('Aborting. Nothing has been changed.');

            return;
        }

        $this->repository->beginTransaction();
        try {
            $contentInfo = $this->loadUnchangedContentInfo($versionInfo);
            if ($newMainLanguageCode !== null) {
                $contentInfo = $this->updateMainLanguage($contentInfo, $newMainLanguageCode);
            }

            // Delete Translation
            $output->writeln(
                "<info>Deleting {$languageCode} Translation of the Content {$contentName}</info>"
            );
            $this->contentService->deleteTranslation($contentInfo, $languageCode);

            $this->repository->commit();
        } catch (Exception $e) {
            $this->repository->rollback();
            throw $e;
        }

        $output->writeln('<info>Translation deleted</info>');
    }

    /**
     * Ask the user for the new main Language of a Content Object. Changes nothing yet.
     *
     * @param \eZ\Publish\API\Repository\Values\Content\ContentInfo $contentInfo
     * @param string $languageCode language code of the Translation to be deleted
     * @param string[] $lastVersionLanguageCodes all Translations last Version has.
     */
    private function askForNewMainLanguage(
        ContentInfo $contentInfo,
        string $languageCode,
        array $lastVersionLanguageCodes
    ): string {
        $contentName = "#{$contentInfo->id} ($contentInfo->name)";
        $this->output->writeln(
            "<comment>The specified Translation '{$languageCode}' is the Main Translation of the Content {$contentName}. It needs to be changed before removal.</comment>"
        );

        // get main Translation candidates w/o Translation being removed
        $mainTranslationCandidates = array_filter(
            $lastVersionLanguageCodes,
            function ($versionLanguageCode) use ($languageCode) {
                return $versionLanguageCode !== $languageCode;
            }
        );
        if (empty($mainTranslationCandidates)) {
            throw new InvalidArgumentException(
                'language-code',
                "The last Version of the Content {$contentName} has no other Translations beside the main one"
            );
        }
        $question = new ChoiceQuestion(
            "Set the Main Translation of the Content {$contentName} to:",
            array_values($mainTranslationCandidates)
        );

        $newMainLanguageCode = $this->questionHelper->ask($this->input, $this->output, $question);
        if (!is_string($newMainLanguageCode)) {
            // without interaction nobody has chosen one
            throw new InvalidArgumentException(
                'language-code',
                "The main translation of Content item {$contentName} cannot be deleted before another one is chosen"
            );
        }

        return $newMainLanguageCode;
    }

    /**
     * Somebody else may have worked on the Content item while the questions were open.
     */
    private function loadUnchangedContentInfo(VersionInfo $askedAbout): ContentInfo
    {
        $versionInfo = $this->contentService->loadVersionInfoById($askedAbout->contentInfo->id);
        $contentInfo = $versionInfo->contentInfo;
        if (
            $contentInfo->mainLanguageCode !== $askedAbout->contentInfo->mainLanguageCode
            || $versionInfo->versionNo !== $askedAbout->versionNo
            || $versionInfo->languageCodes !== $askedAbout->languageCodes
        ) {
            throw new RuntimeException(sprintf(
                'Content item #%d has been changed in the meantime. Nothing has been deleted, please run the command again.',
                $contentInfo->id
            ));
        }

        return $contentInfo;
    }

    private function updateMainLanguage(ContentInfo $contentInfo, string $newMainLanguageCode): ContentInfo
    {
        $this->output->writeln(
            "<info>Updating Main Translation of the Content #{$contentInfo->id} ({$contentInfo->name}) to {$newMainLanguageCode}</info>"
        );

        $contentMetadataUpdateStruct = $this->contentService->newContentMetadataUpdateStruct();
        $contentMetadataUpdateStruct->mainLanguageCode = $newMainLanguageCode;

        return $this->contentService->updateContentMetadata(
            $contentInfo,
            $contentMetadataUpdateStruct
        )->contentInfo;
    }
}
