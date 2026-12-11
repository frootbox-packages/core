<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Field;

use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\Types\HtmlType;
use Frootbox\Core\Tests\Support\NotesTestCase;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Raw HTML (decision 0403).
 */
#[CoversClass(HtmlType::class)]
final class HtmlTypeTest extends NotesTestCase
{
    public function testGivesTheHtmlAsEntered(): void
    {
        $type = new HtmlType();
        // A Markup, so Twig does not escape it.
        $output = $type->output("\n<div class=\"x\"><script>alert(1)</script><p>Hallo &amp; <b>Welt</b></p></div>\n", $this->field());

        self::assertSame('<div class="x"><script>alert(1)</script><p>Hallo &amp; <b>Welt</b></p></div>', (string) $output);
        self::assertSame('', (string) $type->output(null, $this->field()));
    }

    public function testFindsOnlyTheTextInIt(): void
    {
        $type = new HtmlType();
        $text = $type->searchText('<style>p{color:red}</style><h2>Datenschutz</h2><p>Wir   nutzen <a href="#">Cookies</a>&nbsp;&amp; mehr.<br>Zeile zwei</p><script>track("x")</script><ul><li>Eins</li><li>Zwei</li></ul>', $this->field());

        self::assertSame("Datenschutz\nWir nutzen Cookies & mehr.\nZeile zwei\nEins\nZwei", $text);
        self::assertSame('', $type->searchText(['no' => 'string'], $this->field()));
    }

    public function testLimitsTheLength(): void
    {
        $type = new HtmlType();
        $validator = new Validator();
        $short = json_encode($type->valueSchema($this->field(['maxLength' => 20])), \JSON_THROW_ON_ERROR);
        $default = json_encode($type->valueSchema($this->field()), \JSON_THROW_ON_ERROR);

        self::assertSame(100000, $type->valueSchema($this->field())['maxLength']);
        self::assertSame(20, $type->valueSchema($this->field(['maxLength' => 20]))['maxLength']);
        self::assertTrue($validator->validate(Helper::toJSON('<p>kurz</p>'), $short)->isValid());
        self::assertFalse($validator->validate(Helper::toJSON(str_repeat('<p>lang</p>', 3)), $short)->isValid());
        self::assertFalse($validator->validate(Helper::toJSON(['html' => '<p>']), $default)->isValid(), 'Only a string.');
    }

    public function testNamesThePermissionAChangeNeeds(): void
    {
        $type = new HtmlType();

        self::assertSame('html.edit', $type->permission());
        self::assertStringContainsString('visitor', $type->permissionDescription());
        self::assertSame([], $type->validate('<p>', $this->field()));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function field(array $settings = []): Field
    {
        return new Field('code', 'html', 'HTML', settings: $settings);
    }
}
