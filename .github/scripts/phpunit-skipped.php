<?php

/**
 * Reads the output of "phpunit --verbose" and prints why tests were skipped or are incomplete, grouped by reason.
 *
 * A test that depends on a skipped test counts for the reason of that test. This only informs: it always ends with 0.
 */
$output = is_file($argv[1] ?? '') ? file_get_contents($argv[1]) : '';
$output = str_replace("\r\n", "\n", preg_replace('/\x1b\[[0-9;]*m/', '', $output) ?? $output);

foreach (['skipped', 'incomplete'] as $type) {
    $entries = [];
    $announced = 0;
    $inSection = false;
    $lines = explode("\n", $output);
    foreach ($lines as $number => $line) {
        if (preg_match("/^There (?:was|were) (\d+) (\w+)(?: test)?s?:$/", $line, $match) === 1) {
            $inSection = $match[2] === $type;
            $announced = $inSection ? (int)$match[1] : $announced;
        } elseif ($inSection && $line === '--') {
            $inSection = false;
        } elseif ($inSection && preg_match('/^\d+\) (.+)$/', $line, $match) === 1 && $lines[$number - 1] === '') {
            // The reason follows after the name; the name of a data set does not matter
            $test = preg_split('/ with data set /', $match[1])[0];
            $entries[] = [$test, trim($lines[$number + 1] ?? '')];
        }
    }

    $reasons = [];
    foreach ($entries as [$test, $reason]) {
        $reasons[$test] = $reasons[$test] ?? $reason;
    }

    $groups = [];
    foreach ($entries as [$test, $reason]) {
        $seen = [];
        while (
            preg_match('/^This test depends on "([^"]+)" to pass\.$/', $reason, $match) === 1
            && isset($reasons[$match[1]])
            && !isset($seen[$match[1]])
        ) {
            $seen[$match[1]] = true;
            $reason = $reasons[$match[1]];
        }
        // One group for all field types and operators
        $reason = preg_replace("/'[^']*'/", "'...'", $reason) ?? $reason;
        $reason = $reason === '' ? '(no reason given)' : $reason;
        $groups[$reason] = ($groups[$reason] ?? 0) + 1;
    }
    arsort($groups);

    echo "\n$announced tests $type, " . count($entries) . " of them read here:\n";
    foreach ($groups as $reason => $count) {
        printf("%6d  %s\n", $count, $reason);
    }
}
