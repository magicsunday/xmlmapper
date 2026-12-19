<?php

/**
 * This file is part of the package magicsunday/xmlmapper.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Test;

use MagicSunday\Test\Fixture\Author;
use MagicSunday\Test\Fixture\Book;
use MagicSunday\Test\Fixture\Chapter;
use MagicSunday\Test\Fixture\Comment;
use MagicSunday\Test\Fixture\IgnoreHost;
use MagicSunday\Test\Fixture\NativeMarkers;
use MagicSunday\Test\Fixture\Person;
use MagicSunday\Test\Fixture\RequiredReading;
use MagicSunday\XmlDecoder;
use MagicSunday\XmlEncoder;
use MagicSunday\XmlMapper\Converter\CamelCasePropertyNameConverter;
use MagicSunday\XmlMapper\Exception\XmlDecodingException;
use MagicSunday\XmlSerializable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;

/**
 * Check the decoder against the public XML representation of typed objects.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/MIT
 * @link    https://github.com/magicsunday/xmlmapper/
 */
#[CoversClass(XmlDecoder::class)]
#[UsesClass(XmlDecodingException::class)]
#[UsesClass(XmlEncoder::class)]
final class XmlDecoderTest extends TestCase
{
    /** A single collection element is still a list; repeated values keep order. */
    public function testRoundTripsNestedObjectsAndLists(): void
    {
        $book                 = new Book();
        $book->author         = new Author();
        $book->coAuthor       = new Author();
        $book->author->name   = 'Müller & Sohn';
        $book->coAuthor->name = 'Lee';
        $book->title          = 'PHP & XML';
        $book->chapters       = [new Chapter('Start', 7)];
        $book->tags           = ['z', 'a', 'z'];

        $decoded = $this->roundTrip($book);

        self::assertEquals($book, $decoded);
        self::assertCount(1, $decoded->chapters);
        self::assertSame(7, $decoded->chapters[0]->number);
    }

    /** Marker and converter behavior survives scalar, text and CDATA round trips. */
    public function testRoundTripsScalarMarkersAndConvertedNames(): void
    {
        $person            = new Person();
        $person->active    = false;
        $person->home_town = 'Bonn';
        $person->nickname  = null;

        $comment       = new Comment();
        $comment->body = '<tag>A & B</tag>';

        self::assertEquals($person, $this->roundTrip($person));
        self::assertSame($comment->body, $this->roundTrip($comment)->body);
        $marker = $this->decoder()->decode('<nativeMarkers currency="USD">19.50</nativeMarkers>', NativeMarkers::class);
        self::assertSame('USD', $marker->currency);
        self::assertSame('19.50', $marker->amount);

        $marker->amount = '';
        self::assertSame('', $this->roundTrip($marker)->amount);
    }

    /** Hydration supplies the constructor instead of bypassing a readonly DTO. */
    public function testInitializesRequiredConstructorProperties(): void
    {
        $reading = new RequiredReading('sensor-a', -0.75);

        self::assertEquals($reading, $this->roundTrip($reading));
    }

    /** Ignored fields are not written and absent mapped fields keep defaults. */
    public function testPreservesDefaultsAndLeavesIgnoredPropertiesAlone(): void
    {
        $decoded = $this->decoder()->decode(
            '<ignoreHost skippedAttribute="replacement"><skipped>replacement</skipped></ignoreHost>',
            IgnoreHost::class
        );

        self::assertSame('kept', $decoded->kept);
        self::assertSame('skipped', $decoded->skipped);
        self::assertSame('skipped-attribute', $decoded->skippedAttribute);
        self::assertSame('token', $decoded->getSecret());
    }

    /**
     * Malformed, ambiguous or unknown values fail without guessing a type.
     *
     * @param string $xml The deliberately invalid or unsupported input
     */
    #[DataProvider('invalidDocuments')]
    public function testRejectsInvalidOrAmbiguousDocuments(string $xml): void
    {
        $this->expectException(XmlDecodingException::class);

        $this->decoder()->decode($xml, Person::class);
    }

    /**
     * A consumer can distinguish a bad repeated child or attribute from unparseable XML.
     *
     * @param string      $xml          The malformed or unmappable document
     * @param string|null $expectedPath The failing XML location, if known
     */
    #[DataProvider('invalidBookLocations')]
    public function testReportsTheFailingXmlLocation(string $xml, ?string $expectedPath): void
    {
        try {
            $this->decoder()->decode($xml, Book::class);
            self::fail('Expected the invalid document to be rejected.');
        } catch (XmlDecodingException $error) {
            self::assertSame($expectedPath, $error->getXmlPath());
        }
    }

    /**
     * Documents with invalid data at different levels of the XML tree.
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function invalidBookLocations(): iterable
    {
        yield 'second collection entry' => [
            '<book><chapters><number>1</number></chapters><chapters><number>bad</number></chapters></book>',
            '/book/chapters[2]/number',
        ];
        yield 'unmapped attribute of a nested object' => [
            '<book><coAuthor extra="unknown"/></book>',
            '/book/coAuthor/@extra',
        ];
        yield 'malformed root' => ['<book><author></book>', null];
    }

    /**
     * Representative invalid XML and input contract failures.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidDocuments(): iterable
    {
        yield 'empty document' => [''];
        yield 'malformed document' => ['<person><age>1</person>'];
        yield 'document type declarations are disallowed' => ['<!DOCTYPE person><person/>'];
        yield 'unexpected root' => ['<different/>'];
        yield 'unknown attribute' => ['<person extra="new"/>'];
        yield 'unknown child' => ['<person><other/></person>'];
        yield 'duplicate scalar' => ['<person><age>1</age><age>2</age></person>'];
        yield 'not an integer' => ['<person><age>forty</age></person>'];
        yield 'not a boolean' => ['<person><active>perhaps</active></person>'];
        yield 'nested markup in scalar' => ['<person><age><value>1</value></age></person>'];
    }

    /** Required constructor arguments must not be invented. */
    public function testRejectsMissingRequiredConstructorValue(): void
    {
        $this->expectException(XmlDecodingException::class);

        $this->decoder()->decode('<requiredReading><value>1.5</value></requiredReading>', RequiredReading::class);
    }

    /**
     * Run the actual encoder followed by the decoder.
     *
     * @template T of XmlSerializable
     *
     * @param T $object The fixture to round trip
     *
     * @return T
     */
    private function roundTrip(XmlSerializable $object): XmlSerializable
    {
        $encoded = $this->getXmlEncoder()->map($object);
        self::assertIsString($encoded);

        return $this->decoder()->decode($encoded, $object::class);
    }

    /** Wire the same property extractors and name converter as the encoder. */
    private function decoder(): XmlDecoder
    {
        return new XmlDecoder(
            new PropertyInfoExtractor(
                [new ReflectionExtractor()],
                [new PhpDocExtractor(), new ReflectionExtractor()]
            ),
            new CamelCasePropertyNameConverter()
        );
    }
}
