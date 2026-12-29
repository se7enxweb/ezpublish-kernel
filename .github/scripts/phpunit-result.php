<?php

/**
 * Reads the JUnit report of PHPUnit and ends with 1 when it holds an error, a failure or a warning, except for the
 * notices of PHPUnit 8 about its own methods and annotations that PHPUnit 9 does not have any more.
 *
 * PHPUnit writes all warnings of a test into one entry. The entry only counts as a notice when nothing is left of it
 * after every complete notice has been taken out.
 *
 * Without a complete report, for example after a fatal error, it ends with 1 as well.
 */
const NOTICES = [
    '(The optional \$\w+ parameter of )?\w+\(\) is deprecated( in PHPUnit 8)? and will be removed in PHPUnit 9\.'
        . '( (Refactor your test to use|Use) \w+\(\) instead\.)?',
    'The @expectedException, @expectedExceptionCode, @expectedExceptionMessage, and @expectedExceptionMessageRegExp'
        . ' annotations are deprecated\. They will be removed in PHPUnit 9\. Refactor your test to use'
        . ' expectException\(\), expectExceptionCode\(\), expectExceptionMessage\(\), or'
        . ' expectExceptionMessageMatches\(\) instead\.',
    'Using \w+\(\) with string haystacks is deprecated and will not be supported in PHPUnit 9\.'
        . ' Refactor your test to use \w+\(\) or \w+\(\) instead\.',
    'Passing an array of interface names to \w+\(\) for creating a test double that implements multiple interfaces'
        . ' is deprecated and will no longer be supported in PHPUnit 9\.',
];

/**
 * Returns what a warning entry holds besides notices.
 */
function withoutNotices(DOMElement $entry): string
{
    $text = trim(str_replace("\r\n", "\n", $entry->textContent));

    // The first line names the test
    $test = $entry->parentNode;
    $method = preg_split('/ with data set /', $test->getAttribute('name'))[0];
    $lines = explode("\n", $text, 2);
    if (strpos($lines[0], $test->getAttribute('class') . '::' . $method) === 0) {
        $text = $lines[1] ?? '';
    }

    // The stack trace follows after an empty line: only paths with a line number
    $text = preg_replace('/\n\n(\S+:\d+(\n|$))+$/D', '', $text) ?? $text;

    // A notice begins at the start of a line and ends at the end of one; it may be broken into several lines
    $notice = str_replace(' ', '\s+', implode('|', NOTICES));
    do {
        $text = trim($text);
        // null after an error, such as a limit: what is there stays and makes the job red
        $rest = preg_replace("/^($notice)[ \\t]*(\\n|$)/D", '', $text, 1, $count);
        $text = $rest ?? $text;
    } while ($rest !== null && $count > 0);

    return trim($text);
}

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
    $rest = '';
    if ($entry->nodeName === 'warning') {
        $rest = withoutNotices($entry);
        if ($rest === '') {
            ++$notices;
            continue;
        }
    }
    ++$problems;
    $test = $entry->parentNode;
    printf("%s in %s::%s\n", $entry->nodeName, $test->getAttribute('class'), $test->getAttribute('name'));
    echo $rest === '' ? '' : $rest . "\n";
}

echo "$tests tests, $problems problems, $notices tests with notices about outdated PHPUnit methods and annotations only\n";
exit($tests > 0 && $problems === 0 ? 0 : 1);
