<?php

/**
 * Runs edit_content.php in the installed project of the current directory as a console command, as an import or a cron job
 * would: the legacy bridge changes to its handler for the command line when a command starts.
 *
 *   cd <project>; php <path>/edit.php [arguments of edit_content.php]
 *   cd <project>; php <path>/edit.php path      prints the path of the SQLite database
 */

declare(strict_types=1);

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;

$root = getcwd();
require $root . '/vendor/autoload.php';
require_once $root . '/app/AppKernel.php';
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$kernel = new AppKernel((string)getenv('SYMFONY_ENV'), false);
if (($_SERVER['argv'][1] ?? '') === 'path') {
    $kernel->boot();
    echo $kernel->getContainer()->get('doctrine.dbal.default_connection')->fetchAll('PRAGMA database_list')[0]['file'], "\n";
    exit(0);
}
$application = new Application($kernel);
// not a static function: the console of Synergy 3.4 binds it to the command
$application->add((new Command('test:editing'))->setCode(function () use ($kernel): int {
    require __DIR__ . '/edit_content.php';

    return 0;
}));
$application->run(new ArrayInput(['command' => 'test:editing']));
