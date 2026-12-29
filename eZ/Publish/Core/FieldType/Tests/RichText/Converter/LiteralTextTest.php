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
use eZ\Publish\Core\FieldType\RichText\Converter\Render\Embed;
use eZ\Publish\Core\FieldType\RichText\Converter\Render\Template;
use eZ\Publish\Core\FieldType\RichText\Converter\Xslt;
use eZ\Publish\Core\FieldType\RichText\RendererInterface;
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
    private const SCHEMA = __DIR__ . '/../../../RichText/Resources/schemas/docbook/ezpublish.rng';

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

            $stored = $this->save($editor);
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

    public function getContentWithElements(): iterable
    {
        yield 'in the middle' => ['one <emphasis>two</emphasis> three', 'one two three'];
        yield 'at the beginning' => ['<emphasis role="strong">one</emphasis> two', 'one two'];
        yield 'nothing else' => ['<emphasis>one</emphasis>', 'one'];
        yield 'link' => ['see <link xlink:href="https://example.com">this page</link> now', 'see this page now'];
        yield 'nested' => ['a <emphasis>b <emphasis role="strong">c</emphasis></emphasis> d', 'a b c d'];
        yield 'with "]]>"' => ['a <emphasis>b ]]&gt;</emphasis> c', 'a b ]]> c'];
        yield 'custom tag with settings' => [
            'a <eztemplateinline name="tag"><ezcontent>b</ezcontent><ezconfig><ezvalue key="key">setting</ezvalue>'
            . '</ezconfig></eztemplateinline> c',
            'a b c',
        ];
        yield 'embed with settings' => [
            'a <ezembedinline xlink:href="ezcontent://1" view="embed-inline"><ezconfig><ezvalue key="key">setting'
            . '</ezvalue></ezconfig></ezembedinline> b',
            'a  b',
        ];
        yield 'information about the block' => ['<info><note xmlns="urn:example">setting</note></info>a b', 'a b'];
    }

    /**
     * @dataProvider getContentWithElements
     */
    public function testTextInsideOfElementsStays(string $content, string $text): void
    {
        $stored = $this->createDocument($content);
        self::assertTrue($stored->relaxNGValidate(self::SCHEMA), 'The schema allows this content');

        $page = $this->reload($this->convert($stored, 'output'));
        self::assertSame($text, $this->getText($page, 'pre'), 'Page');

        $editor = $this->reload($this->convert($stored, 'edit'));
        self::assertSame($text, $this->getText($editor, 'pre'), 'Editor');
        self::assertSame($text, $this->getText($this->save($editor), 'programlisting'), 'Saved');
    }

    public function getRenderedElements(): iterable
    {
        yield 'custom tag' => ['a <eztemplateinline name="x"><ezcontent>b</ezcontent></eztemplateinline> c', 'a b c'];
        yield 'custom style' => [
            'a <eztemplateinline name="x" type="style"><ezcontent>b</ezcontent></eztemplateinline> c',
            'a b c',
        ];
        yield 'embedded content' => ['a <ezembedinline xlink:href="ezcontent://1" view="embed-inline"/> c', 'a  c'];
        yield 'embedded location' => ['a <ezembedinline xlink:href="ezlocation://1" view="embed-inline"/> c', 'a  c'];
    }

    /**
     * The page is converted after custom tags, custom styles and embeds were rendered. Their result is then a part of
     * the document.
     *
     * @dataProvider getRenderedElements
     */
    public function testRenderedContentIsNotShownAsText(string $content, string $text): void
    {
        $renderer = $this->createStub(RendererInterface::class);
        foreach (['renderTemplate', 'renderContentEmbed', 'renderLocationEmbed'] as $method) {
            $renderer->method($method)->willReturn('<b>rendered</b>');
        }
        $converter = new Aggregate([new Template($renderer, new Aggregate()), new Embed($renderer)]);

        $document = $converter->convert($this->createDocument($content));
        self::assertStringContainsString('<b>rendered</b>', $document->textContent, 'The element was rendered');
        self::assertSame($text, $this->getText($this->convert($document, 'output'), 'pre'));
    }

    private function createStoredField(string $text): DOMDocument
    {
        $literal = $text === '' ? '' : '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';

        return $this->createDocument($literal);
    }

    private function createDocument(string $content): DOMDocument
    {
        return $this->load(
            '<section xmlns="http://docbook.org/ns/docbook" xmlns:xlink="http://www.w3.org/1999/xlink"'
            . ' version="5.0-variant ezpublish-1.0"><programlisting>' . $content . '</programlisting></section>'
        );
    }

    private function save(DOMDocument $editor): DOMDocument
    {
        $converter = new Aggregate([
            new ProgramListing(),
            new Xslt(self::STYLESHEETS . '/xhtml5/edit/docbook.xsl'),
        ]);

        return $this->reload($converter->convert($editor));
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
