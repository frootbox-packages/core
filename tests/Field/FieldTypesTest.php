<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Field;

use Frootbox\Core\Action\DefinitionException;
use Frootbox\Core\Action\Schema\InputValidator;
use Frootbox\Core\Component\Components;
use Frootbox\Core\Component\Instance;
use Frootbox\Core\Extension\Registry;
use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Blank;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\FieldType;
use Frootbox\Core\Field\FieldTypeName;
use Frootbox\Core\Field\FieldTypes;
use Frootbox\Core\Field\Types\HeadlineType;
use Frootbox\Core\Field\Types\LinkType;
use Frootbox\Core\Field\Types\ListType;
use Frootbox\Core\Field\Types\RichTextType;
use Frootbox\Core\Field\Types\TextType;
use Frootbox\Core\Tests\Support\FixtureSite;
use Frootbox\Core\Tests\Support\TemporaryProject;
use Frootbox\Core\Theme\TextSize;
use Frootbox\Core\Theme\Theme;
use Frootbox\Core\Theme\ThemeChain;
use Frootbox\Core\View\JumpMarks;
use Frootbox\Core\View\TextAnchors;
use Frootbox\RichText\RichText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FieldTypes::class)]
#[CoversClass(Blank::class)]
#[CoversClass(FieldTypeName::class)]
#[CoversClass(AsFieldType::class)]
#[CoversClass(Field::class)]
#[CoversClass(Registry::class)]
#[CoversClass(HeadlineType::class)]
#[CoversClass(TextType::class)]
#[CoversClass(RichTextType::class)]
#[CoversClass(LinkType::class)]
#[CoversClass(ListType::class)]
final class FieldTypesTest extends TestCase
{
    private TemporaryProject $project;

    private FieldTypes $types;

    /** @var array<string, Field> */
    private array $fields;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::create();
        $container = FixtureSite::container($this->project);
        $types = $container->get(FieldTypes::class);
        $components = $container->get(Components::class);
        self::assertInstanceOf(FieldTypes::class, $types);
        self::assertInstanceOf(Components::class, $components);
        $this->types = $types;
        $this->fields = [
            ...$components->block('acme/base/Teaser')->fields ?? [],
            ...$components->block('acme/site/Hero')->fields ?? [],
        ];
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testBuildsTheSchemaOfContent(): void
    {
        $schema = $this->types->schemaFor($this->fields);

        self::assertSame(['title', 'slides'], $schema['required']);
        self::assertSame(['type' => 'string', 'maxLength' => 80], self::at($schema, 'properties', 'title'));
        self::assertSame(['type' => 'string', 'maxLength' => 5000], self::at($schema, 'properties', 'intro'));
        self::assertSame(5, self::at($schema, 'properties', 'slides', 'maxItems'));
        self::assertSame(['title'], self::at($schema, 'properties', 'slides', 'items', 'required'));
    }

    public function testChecksValues(): void
    {
        $values = [
            'title' => str_repeat('x', 81),
            'text' => ['type' => 'doc', 'content' => [['type' => 'image']]],
            'button' => ['url' => 'javascript:alert(1)'],
            'slides' => [['title' => 'ok'], ['title' => 'ok', 'link' => ['url' => 'data:x']], ['link' => ['url' => '/x']]],
        ];

        self::assertSame([
            '/text/content/0/type' => 'unknown node "image"',
            '/button/url' => 'must use one of the protocols http, https, mailto, tel',
            '/slides/1/link/url' => 'must use one of the protocols http, https, mailto, tel',
        ], $this->types->validate($this->fields, $values));

        $schemaErrors = new InputValidator()->errors($this->types->schemaFor($this->fields), $values);
        self::assertArrayHasKey('/title', $schemaErrors);
        self::assertArrayHasKey('/slides/2/title', $schemaErrors, 'A missing field is reported at the field.');
    }

    public function testPublishingSkipsBlankEntries(): void
    {
        $values = ['title' => 'ok', 'slides' => [['title' => 'ok'], [], ['link' => ['url' => '/x']], ['title' => '  ']]];
        $errors = new InputValidator()->errors($this->types->schemaForPublishing($this->fields, $values), $values);

        self::assertArrayNotHasKey('/slides/1/title', $errors, 'An entry nobody filled is left out (decision 0144).');
        self::assertArrayNotHasKey('/slides/3/title', $errors, 'Spaces are no value.');
        self::assertArrayHasKey('/slides/2/title', $errors, 'A started entry needs its required fields.');
        self::assertSame(['/slides/2/title'], array_keys($errors));

        // A list with a minimum checks as many blank entries as it lacks, the first ones.
        $fields = ['items' => new Field('items', 'list', 'Items', settings: ['min' => 2], fields: ['title' => new Field('title', 'headline', 'Title')])];
        $values = ['items' => [[], ['title' => 'ok'], [], []]];
        $errors = new InputValidator()->errors($this->types->schemaForPublishing($fields, $values), $values);
        self::assertSame(['/items/0/title'], array_keys($errors), 'They are marked on the page.');

        $values = ['items' => [[]]];
        $errors = new InputValidator()->errors($this->types->schemaForPublishing($fields, $values), $values);
        self::assertArrayHasKey('/items', $errors, 'Too few entries stay an error of the list.');
        self::assertArrayHasKey('/items/0/title', $errors);
    }

    public function testALinkWithoutTextShowsItsAddressFromLeftToRight(): void
    {
        self::assertSame('<a href="mailto:info@example.org" dir="ltr">info@example.org</a>', $this->link(['url' => 'mailto:info@example.org']));
        self::assertSame('<a href="tel:+4940123" dir="ltr">+4940123</a>', $this->link(['url' => 'tel:+4940123']));
        self::assertSame('<a href="https://example.org" dir="ltr">https://example.org</a>', $this->link(['url' => 'https://example.org']));
        self::assertSame('<a href="tel:+4940123">اتصل بنا</a>', $this->link(['url' => 'tel:+4940123', 'text' => 'اتصل بنا']), 'Own text keeps the direction around it.');
    }

    public function testTurnsLineBreaksIntoBrAlone(): void
    {
        $type = $this->types->get('text');
        $multiline = new Field('address', 'text', 'Address', settings: ['multiline' => true]);

        // Without the line break next to it: an editable field would show both.
        $output = $type->output("Hafenstraße 12\r\n20457 Hamburg\n<Hof>", $multiline);
        self::assertInstanceOf(\Stringable::class, $output);
        self::assertSame('Hafenstraße 12<br>20457 Hamburg<br>&lt;Hof&gt;', (string) $output);
        self::assertSame("Eine Zeile\nzwei", $type->output("Eine Zeile\nzwei", new Field('title', 'text', 'Title')), 'A single line field stays as it is, Twig escapes it.');
    }

    public function testGivesParagraphsTheTextSizesTheFieldOffers(): void
    {
        // Decision 0397: sizes of the theme, limited by "sizes" of the field.
        $themes = new ThemeChain([new Theme('acme/a', '/tmp/acme/a', textSizes: [
            'small' => new TextSize('small', 'Small', 'size-s'),
            'large' => new TextSize('large', 'Large', 'size-l'),
        ])]);
        $type = new RichTextType(RichText::standard(), $themes, new JumpMarks());
        $value = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['size' => 'large'], 'content' => [['type' => 'text', 'text' => 'Big']]],
            ['type' => 'paragraph', 'attrs' => ['size' => 'small'], 'content' => [['type' => 'text', 'text' => 'Small']]],
        ]];
        $html = static function (array $settings) use ($type, $value): string {
            /** @var array<string, mixed> $settings */
            $output = $type->output($value, new Field('text', 'richtext', 'Text', settings: $settings));

            return (string) $output;
        };

        self::assertSame('<p class="text-size-large">Big</p><p class="text-size-small">Small</p>', $html([]));
        self::assertSame('<p class="text-size-large">Big</p><p>Small</p>', $html(['sizes' => ['large']]));
        self::assertSame('<p>Big</p><p>Small</p>', $html(['sizes' => false]));
        self::assertSame(['large'], array_keys($type->textSizes(new Field('text', 'richtext', 'Text', settings: ['sizes' => ['large', 'gone']]))));
        self::assertSame([], $type->validate($value, new Field('text', 'richtext', 'Text', settings: ['sizes' => false])), 'A size the field does not offer is no error.');
    }

    public function testGivesHeadingsAnAnchorOnThePage(): void
    {
        // Decision 0400.
        $marks = new JumpMarks();
        $marks->collect(Instance::fromArray(['block' => 'acme/site/Section', 'options' => ['jumpMark' => 'Ablauf']]), 'de');
        $type = new RichTextType(RichText::standard(), new ThemeChain([]), $marks);
        $value = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Ablauf']]],
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Über uns']]],
        ]];

        $html = (string) $type->output($value, new Field('text', 'richtext', 'Text'));

        self::assertSame('<h2 id="ablauf-2" data-rank="1">Ablauf</h2><h3 id="ueber-uns" data-rank="2">Über uns</h3>', $html);
        self::assertSame([
            ['id' => 'ablauf-2', 'label' => 'Ablauf', 'level' => 2],
            ['id' => 'ueber-uns', 'label' => 'Über uns', 'level' => 3],
        ], TextAnchors::of($html));
    }

    public function testBreaksAHeadlineByHand(): void
    {
        $type = $this->types->get('headline');
        $field = new Field('title', 'headline', 'Title');

        $output = $type->output("Hey! Wir sind\r\n die <Kaffeerösterei>", $field);
        self::assertInstanceOf(\Stringable::class, $output);
        self::assertSame('Hey! Wir sind<br>die &lt;Kaffeerösterei&gt;', (string) $output);
        self::assertSame('<b>Eine Zeile</b>', $type->output('<b>Eine Zeile</b>', $field), 'Without a break it stays as it is, Twig escapes it.');
        $output = $type->output("\nOben\n\n\nunten\n", $field);
        self::assertInstanceOf(\Stringable::class, $output);
        self::assertSame('Oben<br>unten', (string) $output, 'No empty line at the start, the end or in between.');
        self::assertInstanceOf(HeadlineType::class, $type);
        self::assertSame('Hey! Wir sind die Rösterei', $type->searchText("Hey! Wir sind\ndie Rösterei", $field));
        $schema = ['type' => 'object', 'properties' => ['title' => $type->valueSchema($field)]];
        self::assertSame([], new InputValidator()->errors($schema, ['title' => "Zwei\r\nZeilen"]), 'The schema takes the break, also from a form.');
    }

    public function testAHeadlineOffersAnEyebrowAndASubline(): void
    {
        $type = $this->types->get('headline');
        self::assertInstanceOf(HeadlineType::class, $type);
        $plain = new Field('title', 'headline', 'Title');
        $field = new Field('title', 'headline', 'Title', settings: ['parts' => ['subline', 'eyebrow']]);
        $value = ['text' => "Fresh\nevery week", 'eyebrow' => 'Our beans', 'subline' => 'Roasted in town'];

        self::assertSame([], $type->parts($plain));
        self::assertSame(['eyebrow', 'subline'], $type->parts($field), 'In the order they stand on the page.');
        self::assertSame('Fresh<br>every week', (string) $type->output($value, $field), 'The heading itself as before.');
        self::assertSame('Our beans', $type->part($value, $field, 'eyebrow'));
        self::assertSame('Roasted in town', $type->part($value, $field, 'subline'));
        self::assertSame('', $type->part('Only text', $field, 'eyebrow'), 'A string has no parts.');
        self::assertSame('', $type->part($value, $plain, 'eyebrow'), 'A field without parts gives none.');
        self::assertSame('Fresh every week Our beans Roasted in town', $type->searchText($value, $field));
        self::assertSame('Fresh every week', HeadlineType::text($value) === null ? '' : HeadlineType::plain(HeadlineType::text($value)));

        $schema = ['type' => 'object', 'properties' => ['title' => $type->valueSchema($field)]];
        $validator = new InputValidator();
        self::assertSame([], $validator->errors($schema, ['title' => 'A string still']), 'Content from before the parts keeps its form.');
        self::assertSame([], $validator->errors($schema, ['title' => $value]));
        self::assertSame([], $validator->errors($schema, ['title' => ['text' => null, 'eyebrow' => 'Alone']]), 'A form sends empty inputs as null.');
        self::assertNotSame([], $validator->errors($schema, ['title' => ['text' => 'x', 'kicker' => 'no']]), 'Only the parts of the field.');
        self::assertNotSame([], $validator->errors(['type' => 'object', 'properties' => ['title' => $type->valueSchema($plain)]], ['title' => $value]), 'Without parts only a string.');

        self::assertSame('Fresh', $type->normalize(['text' => 'Fresh', 'eyebrow' => ' ', 'subline' => null], $field), 'Only the heading itself: a string.');
        self::assertSame(['text' => 'Fresh', 'eyebrow' => 'Our beans'], $type->normalize(['text' => 'Fresh', 'eyebrow' => " Our  beans\n", 'subline' => ''], $field), 'Parts in one line, empty ones gone.');
        self::assertSame(['eyebrow' => 'Our beans'], $type->normalize(['text' => '', 'eyebrow' => 'Our beans'], $field), 'A part without the heading yet.');
        self::assertNull($type->normalize(['text' => null], $field));
        self::assertSame('Fresh', $type->normalize(['text' => 'Fresh', 'eyebrow' => 'Lost'], $plain), 'A field without parts keeps the heading alone.');
        self::assertSame('As is', $type->normalize('As is', $field));
    }

    public function testKnowsItsTypes(): void
    {
        self::assertSame(['headline', 'text', 'richtext', 'link', 'list', 'image', 'video', 'icon', 'file', 'table', 'html', 'boolean', 'number', 'date', 'choice'], $this->types->names());
        self::assertTrue($this->types->has('list'));
        self::assertFalse($this->types->has('audio'));
        self::assertTrue(FieldTypeName::isValid('acme/shop/price'));
        self::assertFalse(FieldTypeName::isValid('Price'));

        $this->expectException(DefinitionException::class);
        $this->types->get('audio');
    }

    public function testExtensionsNameTheirTypesAfterThePackage(): void
    {
        $registry = new Registry();
        $registry->forPackage('acme/shop', static fn() => $registry->fieldType(PriceType::class));
        self::assertSame(['acme/shop/price' => PriceType::class], $registry->fieldTypes());

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('The field type ' . PriceType::class . ' of acme/other must be named "acme/other/price".');
        $registry->forPackage('acme/other', static fn() => $registry->fieldType(PriceType::class));
    }

    public function testTheCoreUsesPlainNames(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('must not have a package in its name "acme/shop/price"');

        new Registry()->fieldType(PriceType::class);
    }

    public function testNamesAreRegisteredOnce(): void
    {
        $registry = new Registry();
        $registry->fieldType(HeadlineType::class);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('The field type "headline" is registered twice');
        $registry->fieldType(HeadlineType::class);
    }

    public function testFieldTypesNeedTheAttribute(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('needs #[AsFieldType(\'name\')]');

        FieldTypes::nameOf(UnnamedType::class);
    }

    public function testFieldTypesImplementTheInterface(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('must implement ' . FieldType::class);

        FieldTypes::nameOf(self::class);
    }

    /**
     * @param array<mixed> $data
     */
    private static function at(array $data, string ...$keys): mixed
    {
        $current = $data;

        foreach ($keys as $key) {
            self::assertIsArray($current);
            self::assertArrayHasKey($key, $current);
            $current = $current[$key];
        }

        return $current;
    }

    /**
     * @param array<string, string> $value
     */
    private function link(array $value): string
    {
        $output = $this->types->get('link')->output($value, new Field('link', 'link', 'Link'));
        self::assertInstanceOf(\Stringable::class, $output);

        return (string) $output;
    }
}
