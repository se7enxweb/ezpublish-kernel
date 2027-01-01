<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use Composer\InstalledVersions;

/**
 * Says in the database that this version can save in more than 62 languages. Without it Exponential does not switch them
 * on next to a platform.
 *
 * Only for a database that has all tables of these languages.
 *
 * @internal
 */
final class ExtraLanguagesSupport
{
    /** The release in the database does not tell the lines apart */
    private const LINE = '7.5';
    private const VERSION_OF_A_BRANCH = '7.5.x';
    private const PACKAGE = 'se7enxweb/ezpublish-kernel';

    /** Other versions of this package lose the keywords that a tag has in such a language */
    private const TAGS_BUNDLE = 'Netgen\TagsBundle\NetgenTagsBundle';
    private const TAGS_WITH_EXTRA_LANGUAGES = 'Netgen\TagsBundle\Core\Persistence\Legacy\Tags\ExtraLanguages';

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData
     */
    private $siteData;

    public function __construct(SiteData $siteData)
    {
        $this->siteData = $siteData;
    }

    /**
     * @return string line and version, such as "7.5 7.5.46", the form Exponential accepts
     */
    public static function getEntry(): string
    {
        // Composer 1 does not have the class
        $version = class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)
            ? (string)InstalledVersions::getPrettyVersion(self::PACKAGE)
            : '';

        // A branch has a name instead of a version
        return self::LINE . ' ' . (preg_match('/^v?\d+\.\d\S*$/D', $version) === 1 ? $version : self::VERSION_OF_A_BRANCH);
    }

    public function isRegistered(): bool
    {
        return strpos((string)$this->siteData->getValue(ExtraLanguagesGuard::PLATFORM_NAME), self::LINE . ' ') === 0;
    }

    /**
     * @return string|null why nothing was noted
     */
    public function register(): ?string
    {
        $obstacle = self::getObstacle();
        if ($obstacle === null && !$this->isRegistered()) {
            $this->siteData->setValue(ExtraLanguagesGuard::PLATFORM_NAME, self::getEntry());
        }

        return $obstacle;
    }

    /**
     * Asks for classes and not for versions, as a branch has a name instead of a version.
     *
     * @return string|null why the installed packages cannot be used with more than 62 languages
     */
    public static function getObstacle(
        string $bundle = self::TAGS_BUNDLE,
        string $requiredClass = self::TAGS_WITH_EXTRA_LANGUAGES
    ): ?string {
        if (!class_exists($bundle) || class_exists($requiredClass)) {
            return null;
        }

        return 'The installed version of TagsBundle does not support more than 62 languages and would lose keywords. '
            . 'Update TagsBundle.';
    }
}
