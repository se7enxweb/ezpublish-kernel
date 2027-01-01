<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\PlatformInstallerBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use EzSystems\DoctrineSchema\API\Builder\SchemaBuilder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For a database that was installed with an older version: a new installation has the tables and the entry already.
 */
final class PrepareLanguagesCommand extends Command
{
    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \EzSystems\DoctrineSchema\API\Builder\SchemaBuilder */
    private $schemaBuilder;

    /** @var \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport */
    private $extraLanguagesSupport;

    public function __construct(
        Connection $connection,
        SchemaBuilder $schemaBuilder,
        ExtraLanguagesSupport $extraLanguagesSupport
    ) {
        $this->connection = $connection;
        $this->schemaBuilder = $schemaBuilder;
        $this->extraLanguagesSupport = $extraLanguagesSupport;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('exponential:languages:prepare')
            ->setDescription('Prepares the database for more than 62 content languages, and changes no content')
            ->setHelp(
                <<<'HELP'
Adds the tables of the content languages beyond the 62nd, where they are missing, and notes in the database that this
version can save in these languages. Exponential, which switches them on, looks for that note.

Run it once after an upgrade from an older version. Running it again changes nothing.
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schema = $this->schemaBuilder->buildSchema();
        $tables = [];
        foreach (Gateway::TABLES as $name) {
            // Exponential has the same tables and may have made them
            if (!ExponentialDatabase::hasTables($this->connection, [$name])) {
                $tables[$name] = $schema->getTable($name);
            }
        }
        foreach ((new Schema($tables))->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
        $output->writeln(
            $tables === []
                ? 'The tables were there already.'
                : sprintf('Added the tables %s.', implode(', ', array_keys($tables)))
        );

        $obstacle = ExtraLanguagesSupport::getObstacle();
        if ($obstacle !== null) {
            $output->writeln('<error>' . $obstacle . ' Then run this command again.</error>');

            return 1;
        }

        // Last: with this note Exponential relies on all tables being there
        if ($this->extraLanguagesSupport->isRegistered()) {
            $output->writeln('The database says already that this version can save in more than 62 languages.');
        } else {
            $this->extraLanguagesSupport->register();
            $output->writeln('<info>The database now says that this version can save in more than 62 languages.</info>');
        }

        return 0;
    }
}
