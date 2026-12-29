<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\FieldType\Tests\RichText\Converter;

use DOMDocument;
use eZ\Publish\Core\FieldType\RichText\Converter\Aggregate;
use eZ\Publish\Core\FieldType\RichText\Converter\ProgramListing;
use eZ\Publish\Core\FieldType\RichText\Converter\Xslt;
use PHPUnit\Framework\TestCase;

/**
 * The text of a literal block stays complete from the stored field to the editor, back again, and in the output.
 *
 * "]]>" ends a CDATA section, so a text that contains it is stored in several sections. Some versions of libxml keep
 * them apart when they read the text, others join them.
 */
final class LiteralTextTest extends TestCase
{
    private const STYLESHEETS = __DIR__ . '/../../../RichText/Resources/stylesheets';

    public function getTexts(): iterable
    {
        yield 'none' => ['plain & <b>text</b>'];
        yield 'once' => ['before ]]> after'];
        yield 'several times' => ['a ]]> b ]]> c ]]> d'];
        yield 'twice in a row' => ['a ]]>]]> b'];
        yield 'at the beginning' => [']]> after'];
        yield 'at the end' => ['before ]]>'];
        yield 'at the beginning and at the end' => [']]> between ]]>'];
        yield 'nothing else' => [']]>'];
        yield 'over several lines' => ["first ]]>\n    second & <third>\n]]> last"];
    }

    /**
     * @dataProvider getTexts
     */
    public function testTextStaysTheSameWhenItIsEditedAndSaved(string $text): void
    {
        $stored = $this->createStoredField($text);

        for ($round = 1; $round <= 3; ++$round) {
            $editor = $this->reload($this->convert($stored, 'edit'));
            self::assertSame($text, $this->getText($editor, 'pre'), "Editor, round {$round}");

            $toDocbook = new Aggregate([
                new ProgramListing(),
                new Xslt(self::STYLESHEETS . '/xhtml5/edit/docbook.xsl'),
            ]);
            $stored = $this->reload($toDocbook->convert($editor));
            self::assertSame($text, $this->getText($stored, 'programlisting'), "Saved, round {$round}");
        }
    }

    /**
     * @dataProvider getTexts
     */
    public function testSeparateSectionsAreAllShown(string $text): void
    {
        foreach (['edit', 'output'] as $view) {
            // Built here and not read, so that the sections are separate with every version of libxml
            $stored = $this->createStoredField('');
            $element = $stored->getElementsByTagName('programlisting')->item(0);
            foreach (explode('|', str_replace(']]>', ']]|>', $text)) as $part) {
                $element->appendChild($stored->createCDATASection($part));
            }

            $shown = $this->reload($this->convert($stored, $view));
            self::assertSame($text, $this->getText($shown, 'pre'), $view);
        }
    }

    public function testTextInsideOfElementsIsShown(): void
    {
        foreach (['edit', 'output'] as $view) {
            $stored = $this->createStoredField('');
            $element = $stored->getElementsByTagName('programlisting')->item(0);
            $element->appendChild($stored->createTextNode('one '));
            $element->appendChild($stored->createElementNS('http://docbook.org/ns/docbook', 'emphasis', 'two'));
            $element->appendChild($stored->createTextNode(' three'));

            $shown = $this->convert($stored, $view);
            self::assertSame('one two three', $this->getText($shown, 'pre'), $view);
        }
    }

    private function createStoredField(string $text): DOMDocument
    {
        $literal = $text === '' ? '' : '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';

        return $this->load(
            '<section xmlns="http://docbook.org/ns/docbook" version="5.0-variant ezpublish-1.0">'
            . '<programlisting>' . $literal . '</programlisting></section>'
        );
    }

    private function convert(DOMDocument $document, string $view): DOMDocument
    {
        $directory = self::STYLESHEETS . "/docbook/xhtml5/{$view}";
        $converter = new Xslt($directory . '/xhtml5.xsl', [['path' => $directory . '/core.xsl', 'priority' => 99]]);

        return $converter->convert($document);
    }

    /**
     * Writes and reads the document, as it happens on the way to the database and to the browser.
     */
    private function reload(DOMDocument $document): DOMDocument
    {
        return $this->load($document->saveXML());
    }

    private function load(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NOENT | LIBXML_NONET));

        return $document;
    }

    private function getText(DOMDocument $document, string $element): string
    {
        $elements = $document->getElementsByTagName($element);
        self::assertSame(1, $elements->length);

        return $elements->item(0)->textContent;
    }
}
