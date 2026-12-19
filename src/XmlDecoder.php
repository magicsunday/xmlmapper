<?php

/**
 * This file is part of the package magicsunday/xmlmapper.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday;

use DOMDocument;
use DOMDocumentType;
use DOMElement;
use DOMText;
use MagicSunday\XmlMapper\Annotation\XmlAttribute;
use MagicSunday\XmlMapper\Annotation\XmlCDataSection;
use MagicSunday\XmlMapper\Annotation\XmlIgnore;
use MagicSunday\XmlMapper\Annotation\XmlNodeValue;
use MagicSunday\XmlMapper\Converter\PropertyNameConverterInterface;
use MagicSunday\XmlMapper\Exception\XmlDecodingException;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Symfony\Component\PropertyInfo\PropertyInfoExtractorInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeIdentifier;

use function array_key_exists;
use function array_key_first;
use function array_keys;
use function count;
use function defined;
use function filter_var;
use function is_a;
use function is_finite;
use function is_int;
use function is_numeric;
use function trim;

use const FILTER_VALIDATE_INT;
use const LIBXML_NO_XXE;
use const LIBXML_NOERROR;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;

/**
 * Reads XML into a caller-selected concrete type using the encoder's property names.
 *
 * @phpstan-type DecodedLeaf string|int|float|bool|XmlSerializable
 * @phpstan-type DecodedValue DecodedLeaf|list<DecodedLeaf>
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/MIT
 * @link    https://github.com/magicsunday/xmlmapper/
 */
final readonly class XmlDecoder
{
    /**
     * @param PropertyInfoExtractorInterface      $extractor     The extractor also used for encoding
     * @param PropertyNameConverterInterface|null $nameConverter The optional forward name converter
     */
    public function __construct(
        private PropertyInfoExtractorInterface $extractor,
        private ?PropertyNameConverterInterface $nameConverter = null,
    ) {
    }

    /**
     * Read a document as the given concrete class. Input cannot name PHP classes.
     *
     * @template T of XmlSerializable
     *
     * @param string          $xml   The XML document
     * @param class-string<T> $class The class approved by the caller
     *
     * @return T
     *
     * @throws XmlDecodingException When parsing or typed hydration fails
     */
    public function decode(string $xml, string $class): XmlSerializable
    {
        $root = $this->parse($xml);

        try {
            $reflection = new ReflectionClass($class);

            if ($root->tagName !== $this->xmlName($reflection->getShortName())) {
                throw new XmlDecodingException('The XML root does not match the requested class.', xmlPath: $root->getNodePath());
            }

            return $this->hydrate($root, $reflection);
        } catch (ReflectionException $error) {
            throw new XmlDecodingException('The requested XML object cannot be constructed.', 0, $error, $root->getNodePath());
        }
    }

    /**
     * Parse without external resource resolution, DTD loading or entity substitution.
     *
     * @param string $xml The document to parse
     *
     * @throws XmlDecodingException When the document cannot be accepted
     */
    private function parse(string $xml): DOMElement
    {
        if ($xml === '') {
            throw new XmlDecodingException('The XML document is empty.');
        }

        $document                     = new DOMDocument();
        $document->resolveExternals   = false;
        $document->substituteEntities = false;
        $document->validateOnParse    = false;

        $options = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;

        if (defined('LIBXML_NO_XXE')) {
            $options |= LIBXML_NO_XXE;
        }

        if (!$document->loadXML($xml, $options)) {
            throw new XmlDecodingException('The XML document is malformed.');
        }

        if ($document->doctype instanceof DOMDocumentType) {
            throw new XmlDecodingException('XML document type declarations are not supported.');
        }

        $root = $document->documentElement;

        if (!$root instanceof DOMElement) {
            throw new XmlDecodingException('The XML document does not have a root element.');
        }

        return $root;
    }

    /**
     * Populate a class using only its extractor-reported backing properties.
     *
     * @template T of XmlSerializable
     *
     * @param DOMElement         $element    The element with the object's fields
     * @param ReflectionClass<T> $reflection The concrete target class
     *
     * @return T
     *
     * @throws ReflectionException  When PHP cannot reflect or instantiate the type
     * @throws XmlDecodingException When XML cannot populate this class
     */
    private function hydrate(DOMElement $element, ReflectionClass $reflection): XmlSerializable
    {
        if (!$reflection->isInstantiable() || !$reflection->implementsInterface(XmlSerializable::class)) {
            throw new XmlDecodingException('The requested XML type must be a concrete XmlSerializable class.', xmlPath: $element->getNodePath());
        }

        [$attributes, $children, $text, $hasText] = $this->fields($element);
        $path                                     = $element->getNodePath() ?? '/';
        $hasChildElements                         = $children !== [];
        $properties                               = [];
        $values                                   = [];
        $bindings                                 = [];
        $ignored                                  = [];
        $takesText                                = false;
        $class                                    = $reflection->getName();

        foreach ($this->extractor->getProperties($class) ?? [] as $propertyName) {
            if (!$reflection->hasProperty($propertyName)) {
                continue;
            }

            $property = $reflection->getProperty($propertyName);

            if ($property->isStatic() || $property->isVirtual()) {
                continue;
            }

            $name = $this->xmlName($propertyName);
            $kind = $this->kind($property);

            if ($property->getAttributes(XmlIgnore::class) !== []) {
                $ignored[$name] = true;
                $takesText      = $takesText || ($kind === 'text');

                continue;
            }

            $key = $kind === 'text' ? $kind : $kind . ':' . $name;

            if (isset($bindings[$key])) {
                throw new XmlDecodingException('More than one property maps to the same XML field.', xmlPath: $path);
            }
            $bindings[$key]            = true;
            $properties[$propertyName] = $property;

            if ($kind === 'attribute') {
                if (isset($attributes[$name])) {
                    $fieldPath             = $path . '/@' . $name;
                    $values[$propertyName] = $this->scalar(
                        $attributes[$name],
                        $this->type($class, $propertyName, $fieldPath),
                        $fieldPath
                    );
                    unset($attributes[$name]);
                }

                continue;
            }

            if ($kind === 'text') {
                $takesText = true;
                $fieldPath = $path . '/text()';
                $type      = $this->type($class, $propertyName, $fieldPath);

                if ($hasText && (!$hasChildElements || (trim($text) !== ''))) {
                    $values[$propertyName] = $this->scalar($text, $type, $fieldPath);
                } elseif (
                    !$hasChildElements
                    && !$type->isNullable()
                    && $type->isIdentifiedBy(TypeIdentifier::STRING)
                ) {
                    // A non-nullable string node has no separate empty marker.
                    $values[$propertyName] = '';
                }

                continue;
            }

            if (isset($children[$name])) {
                $values[$propertyName] = $this->decodeElements(
                    $children[$name],
                    $this->type($class, $propertyName, $children[$name][0]->getNodePath() ?? $path)
                );
                unset($children[$name]);
            }
        }

        foreach (array_keys($ignored) as $name) {
            unset($attributes[$name], $children[$name]);
        }

        if (($attributes !== []) || ($children !== []) || (!$takesText && (trim($text) !== ''))) {
            $unknownAttribute = array_key_first($attributes);
            $unknownChild     = array_key_first($children);
            $unmappedPath     = $path . '/text()';

            if ($unknownAttribute !== null) {
                $unmappedPath = $path . '/@' . $unknownAttribute;
            } elseif ($unknownChild !== null) {
                $unmappedPath = $children[$unknownChild][0]->getNodePath() ?? $path;
            }

            throw new XmlDecodingException('The XML object contains unmapped fields or text.', xmlPath: $unmappedPath);
        }

        return $this->instantiate($reflection, $properties, $values, $path);
    }

    /**
     * Index direct fields without confusing descendant text with node values.
     *
     * @param DOMElement $element The XML object element
     *
     * @return array{array<string, string>, array<string, non-empty-list<DOMElement>>, string, bool}
     *
     * @throws XmlDecodingException When qualified XML is encountered
     */
    private function fields(DOMElement $element): array
    {
        if ($element->namespaceURI !== null) {
            throw new XmlDecodingException('Namespaced XML fields are not supported.', xmlPath: $element->getNodePath());
        }

        $attributes = [];

        foreach ($element->attributes as $attribute) {
            if ($attribute->namespaceURI !== null) {
                throw new XmlDecodingException('Namespaced XML fields are not supported.', xmlPath: $attribute->getNodePath());
            }
            $attributes[$attribute->name] = $attribute->value;
        }

        $children = [];
        $text     = '';
        $hasText  = false;

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[$child->tagName][] = $child;
            } elseif ($child instanceof DOMText) {
                $text .= $child->data;
                $hasText = true;
            }
        }

        return [$attributes, $children, $text, $hasText];
    }

    /**
     * Choose the same marker precedence as the encoder.
     *
     * @param ReflectionProperty $property The property to inspect
     *
     * @return 'attribute'|'text'|'element'
     */
    private function kind(ReflectionProperty $property): string
    {
        if ($property->getAttributes(XmlAttribute::class) !== []) {
            return 'attribute';
        }

        if (
            ($property->getAttributes(XmlCDataSection::class) !== [])
            || ($property->getAttributes(XmlNodeValue::class) !== [])
        ) {
            return 'text';
        }

        return 'element';
    }

    /**
     * Keep the forward conversion as the source of truth when matching names.
     *
     * @param string $name The stored class or property name
     */
    private function xmlName(string $name): string
    {
        return $this->nameConverter?->convert($name) ?? $name;
    }

    /**
     * Resolve a declared type with its nullability information.
     *
     * @param class-string $class    The owning class
     * @param string       $property The property being decoded
     * @param string       $path     The XML location
     *
     * @return Type<mixed>
     *
     * @throws XmlDecodingException When no type can be determined
     */
    private function type(string $class, string $property, string $path): Type
    {
        $type = $this->extractor->getType($class, $property);

        if (!$type instanceof Type) {
            throw new XmlDecodingException('XML fields require a known property type.', xmlPath: $path);
        }

        return $type;
    }

    /**
     * Read repeated elements as a list only when the property declares a collection.
     *
     * @param non-empty-list<DOMElement> $elements The nodes for one property
     * @param Type<mixed>                $type     The declared type of the property
     *
     * @return DecodedValue
     *
     * @throws ReflectionException  When PHP cannot reflect a nested object
     * @throws XmlDecodingException When the XML and property cardinality disagree
     */
    private function decodeElements(array $elements, Type $type): string|int|float|bool|XmlSerializable|array
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof CollectionType) {
            if (
                !$type->isIdentifiedBy(TypeIdentifier::ARRAY)
                && !$type->isIdentifiedBy(TypeIdentifier::ITERABLE)
            ) {
                throw new XmlDecodingException('XML collections must be array or iterable values.', xmlPath: $elements[0]->getNodePath());
            }

            $entryType = $type->getCollectionValueType();
            $values    = [];

            foreach ($elements as $element) {
                $values[] = $this->decodeElement($element, $entryType);
            }

            return $values;
        }

        if (count($elements) !== 1) {
            throw new XmlDecodingException('A non-collection property appears more than once.', xmlPath: $elements[1]->getNodePath());
        }

        return $this->decodeElement($elements[0], $type);
    }

    /**
     * Decode one typed child, rejecting object or attribute data in scalar elements.
     *
     * @param DOMElement  $element The child to decode
     * @param Type<mixed> $type    The type of the child
     *
     * @return DecodedLeaf
     *
     * @throws ReflectionException  When PHP cannot reflect a nested type
     * @throws XmlDecodingException When the element does not match the type
     */
    private function decodeElement(DOMElement $element, Type $type): string|int|float|bool|XmlSerializable
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof ObjectType) {
            $class = $type->getClassName();

            if (!is_a($class, XmlSerializable::class, true)) {
                throw new XmlDecodingException('A nested XML object must implement XmlSerializable.', xmlPath: $element->getNodePath());
            }

            return $this->hydrate($element, new ReflectionClass($class));
        }

        [$attributes, $children, $text] = $this->fields($element);

        if (($attributes !== []) || ($children !== [])) {
            throw new XmlDecodingException('A scalar XML field contains attributes or nested elements.', xmlPath: $element->getNodePath());
        }

        return $this->scalar($text, $type, $element->getNodePath() ?? '/');
    }

    /**
     * Convert supported scalar text without weak or lossy guessing.
     *
     * @param string      $text The scalar text
     * @param Type<mixed> $type The expected scalar type
     * @param string      $path The XML location
     *
     * @throws XmlDecodingException When the target is unsupported or the text is invalid
     */
    private function scalar(string $text, Type $type, string $path): string|int|float|bool
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if (!$type instanceof BuiltinType) {
            throw new XmlDecodingException('XML values need a supported, unambiguous scalar type.', xmlPath: $path);
        }

        return match ($type->getTypeIdentifier()) {
            TypeIdentifier::STRING => $text,
            TypeIdentifier::INT    => $this->integer($text, $path),
            TypeIdentifier::FLOAT  => $this->floatingPoint($text, $path),
            TypeIdentifier::BOOL   => match ($text) {
                '0', 'false' => false,
                '1', 'true'  => true,
                default      => throw new XmlDecodingException('Invalid XML boolean value.', xmlPath: $path),
            },
            default => throw new XmlDecodingException('Unsupported XML scalar type.', xmlPath: $path),
        };
    }

    /**
     * Read a decimal integer within PHP's integer range.
     *
     * @param string $text The candidate integer text
     * @param string $path The XML location
     *
     * @throws XmlDecodingException When the text is not an in-range integer
     */
    private function integer(string $text, string $path): int
    {
        $value = filter_var($text, FILTER_VALIDATE_INT);

        if (!is_int($value)) {
            throw new XmlDecodingException('Invalid XML integer value.', xmlPath: $path);
        }

        return $value;
    }

    /**
     * Read a finite decimal floating-point value.
     *
     * @param string $text The candidate number
     * @param string $path The XML location
     *
     * @throws XmlDecodingException When the value is invalid
     */
    private function floatingPoint(string $text, string $path): float
    {
        if (!is_numeric($text) || !is_finite((float) $text)) {
            throw new XmlDecodingException('Invalid XML floating-point value.', xmlPath: $path);
        }

        return (float) $text;
    }

    /**
     * Invoke the constructor normally before writing remaining mapped properties.
     *
     * @template T of XmlSerializable
     *
     * @param ReflectionClass<T>                $reflection The requested class
     * @param array<string, ReflectionProperty> $properties The mapped properties
     * @param array<string, DecodedValue>       $values     Fields decoded from the document
     * @param string                            $path       The containing XML element
     *
     * @return T
     *
     * @throws ReflectionException  When PHP cannot instantiate the class
     * @throws XmlDecodingException When required state is missing or not writable
     */
    private function instantiate(
        ReflectionClass $reflection,
        array $properties,
        array $values,
        string $path,
    ): XmlSerializable {
        $arguments = [];

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }

            $name = $parameter->getName();

            if (array_key_exists($name, $values)) {
                $arguments[$name] = $values[$name];
                unset($values[$name]);
            } elseif (!$parameter->isOptional()) {
                throw new XmlDecodingException('A required constructor value is missing.', xmlPath: $path);
            }
        }

        $instance = $reflection->newInstanceArgs($arguments);

        foreach ($values as $name => $value) {
            $property = $properties[$name];

            if ($property->isReadOnly()) {
                throw new XmlDecodingException('A readonly XML property needs a matching constructor argument.', xmlPath: $path);
            }
            $property->setValue($instance, $value);
        }

        foreach ($properties as $property) {
            if (!$property->isInitialized($instance)) {
                throw new XmlDecodingException('A required XML property is missing.', xmlPath: $path);
            }
        }

        return $instance;
    }
}
