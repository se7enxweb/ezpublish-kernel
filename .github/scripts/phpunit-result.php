<?php

/**
 * Reads the JUnit report of PHPUnit and ends with 1 when it holds an error, a failure or a warning, except for the
 * notices of PHPUnit 8 about its own methods and annotations that PHPUnit 9 does not have any more.
 *
 * Without a complete report, for example after a fatal error, it ends with 1 as well.
 */
$report = $argv[1] ?? '';
$document = new DOMDocument();
if (!is_file($report) || !@$document->load($report, LIBXML_PARSEHUGE)) {
    echo "There is no complete report $report: the test run ended early.\n";
    exit(1);
}

$xpath = new DOMXPath($document);
$tests = $xpath->query('//testcase')->length;
$notices = 0;
$problems = 0;
foreach ($xpath->query('//testcase/error | //testcase/failure | //testcase/warning') as $entry) {
    if (
        $entry->nodeName === 'warning'
        && preg_match('/(is|are) deprecated.*removed in PHPUnit 9/s', $entry->textContent) === 1
    ) {
        ++$notices;
        continue;
    }
    ++$problems;
    $test = $entry->parentNode;
    printf("%s in %s::%s\n", $entry->nodeName, $test->getAttribute('class'), $test->getAttribute('name'));
}

echo "$tests tests, $problems problems, $notices notices about outdated PHPUnit methods and annotations\n";
exit($tests > 0 && $problems === 0 ? 0 : 1);
