<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Theme;

use Frootbox\Core\Extension\ExtensionPackage;
use Frootbox\Core\Extension\Extensions;
use Frootbox\Core\Tests\Support\FixtureSite;
use Frootbox\Core\Theme\Font;
use Frootbox\Core\Theme\Frame;
use Frootbox\Core\Theme\Theme;
use Frootbox\Core\Theme\ThemeChain;
use Frootbox\Core\Theme\ThemeException;
use Frootbox\Core\Theme\TokenDefinition;
use Frootbox\Core\Theme\TokenType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Theme::class)]
#[CoversClass(ThemeChain::class)]
#[CoversClass(Frame::class)]
#[CoversClass(TokenDefinition::class)]
#[CoversClass(Font::class)]
final class ThemeChainTest extends TestCase
{
    public function testFollowsTheParents(): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), 'acme/site');

        self::assertSame(['acme/site', 'acme/base'], array_map(static fn(Theme $theme): string => $theme->name, $chain->themes));
        self::assertSame('acme/site', $chain->active()?->name);
        self::assertTrue($chain->contains('acme/base'));
        self::assertFalse($chain->contains('acme/other'));
        self::assertFalse($chain->contains('acme/news'));
    }

    public function testSizesThePreviewFromTheMostSpecificTheme(): void
    {
        self::assertSame(['tablet' => 820, 'phone' => 390], ThemeChain::resolve(new Extensions([self::theme('acme/a', [])]), 'acme/a')->preview());

        $chain = ThemeChain::resolve(new Extensions([
            self::theme('acme/a', ['preview' => ['tablet' => 1024, 'phone' => 360]]),
            self::theme('acme/b', ['parent' => 'acme/a', 'preview' => ['phone' => 412]]),
        ]), 'acme/b');

        self::assertSame(['tablet' => 1024, 'phone' => 412], $chain->preview());
    }

    public function testChildrenOverrideTokens(): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), 'acme/site');

        self::assertSame(['color-primary' => '#c00', 'color-text' => '#222', 'font-heading' => 'sans', 'radius' => '4px', 'space' => 'normal'], $chain->tokens());
        self::assertSame(':root{--color-primary:#cc0000;--color-text:#222;--font-heading:' . Font::system()['sans']->family . ';--radius:4px;--space:2rem;}', $chain->css());
        self::assertSame(['color-primary' => '#cc0000', 'color-text' => '#222', 'font-heading' => Font::system()['sans']->family, 'radius' => '4px', 'space' => '2rem'], $chain->resolved());
    }

    public function testDescribesTheTokensEditorsMayChange(): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), 'acme/site');
        $definitions = $chain->definitions();

        self::assertSame(['color-primary', 'font-heading', 'radius', 'space'], array_keys($definitions));
        // The child changes the value with the short form, the description stays.
        self::assertSame(TokenType::Color, $definitions['color-primary']->type);
        self::assertSame('Main colour', $definitions['color-primary']->label);
        self::assertSame('color-text', $definitions['color-primary']->contrast, 'The contrast names the token next to it.');
        self::assertSame('px', $definitions['radius']->unit);
        self::assertSame([0.0, 20.0], [$definitions['radius']->min, $definitions['radius']->max]);
        self::assertSame(['sans', 'serif', 'rounded', 'mono', 'lora'], array_keys($chain->fonts()));
    }

    public function testUsesTheValuesEditorsChoseIfTheyFit(): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), 'acme/site');

        self::assertSame(
            ':root{--color-primary:#123456;--color-text:#222;--font-heading:"Lora", serif;--radius:12px;--space:4rem;}',
            $chain->css(['color-primary' => '#123456', 'font-heading' => 'lora', 'radius' => '12px', 'space' => 'wide', 'color-text' => '#000']),
            'A token without a type stays as the theme says.',
        );
        self::assertSame(
            ':root{--color-primary:#cc0000;--color-text:#222;--font-heading:' . Font::system()['sans']->family . ';--radius:4px;--space:2rem;}',
            $chain->css(['color-primary' => 'red', 'font-heading' => 'comic', 'radius' => '30px', 'space' => 'huge']),
            'Values that do not fit are left out.',
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valueProblems(): iterable
    {
        yield 'colour' => ['color-primary', 'blue'];
        yield 'length without unit' => ['radius', '4'];
        yield 'length in another unit' => ['radius', '1rem'];
        yield 'length too large' => ['radius', '21px'];
        yield 'font' => ['font-heading', 'Arial'];
        yield 'choice' => ['space', '3rem'];
    }

    #[DataProvider('valueProblems')]
    public function testExplainsValuesThatDoNotFit(string $name, string $value): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), 'acme/site');

        self::assertNotNull($chain->definitions()[$name]->problem($value, $chain->fonts()));
        self::assertNull($chain->definitions()[$name]->problem($chain->tokens()[$name], $chain->fonts()));
    }

    public function testGivesScriptsTheirOwnTokens(): void
    {
        $chain = ThemeChain::resolve(new Extensions([
            self::theme('acme/base', ['tokens' => ['font' => ['body' => ['value' => 'sans', 'type' => 'font', 'label' => 'Text']], 'leading' => 1.6], 'scripts' => ['arab' => ['font' => ['body' => '"Noto Naskh Arabic", sans-serif'], 'leading' => 1.9], 'hebr' => ['leading' => 1.7]]]),
            self::theme('acme/site', ['parent' => 'acme/base', 'scripts' => ['arab' => ['leading' => 2], 'hebr' => ['font-body' => 'serif']]]),
        ]), 'acme/site');

        self::assertSame(['arab' => ['font-body' => '"Noto Naskh Arabic", sans-serif', 'leading' => '2'], 'hebr' => ['leading' => '1.7', 'font-body' => 'serif']], $chain->scripts(), 'A child overrides single tokens of a script.');
        self::assertSame(
            ':root{--font-body:' . Font::system()['sans']->family . ';--leading:1.6;}'
            . ':lang(de),:lang(he){--font-body:' . Font::system()['sans']->family . ';--leading:1.6;}'
            . ':lang(ar),:lang(fa){--font-body:"Noto Naskh Arabic", sans-serif;--leading:2;}'
            . ':lang(de),:lang(ar),:lang(fa){--leading:1.6;--font-body:' . Font::system()['sans']->family . ';}'
            . ':lang(he){--leading:1.7;--font-body:' . Font::system()['serif']->family . ';}',
            $chain->css([], ['latn' => ['de'], 'arab' => ['ar', 'fa'], 'hebr' => ['he']]),
            'A font key becomes its family, a list of fonts stays as written; other languages get the values of :root back.',
        );
        self::assertStringNotContainsString(':lang', $chain->css([], ['latn' => ['de']]), 'Scripts without a language of the website are left out.');
    }

    public function testTakesEachListOfFramesFromTheFirstThemeThatNamesIt(): void
    {
        // Decision 0208: the child replaces a list, short block names belong to the theme.
        $chain = ThemeChain::resolve(new Extensions([
            self::theme('acme/a', ['design' => [
                'places' => ['column' => ['label' => 'In a column', 'block' => 'Section', 'variant' => 'Two', 'area' => 'first']],
                'surfaces' => ['dark' => ['label' => 'On dark', 'block' => 'Section', 'options' => ['background' => 'dark'], 'area' => 'first']],
            ]]),
            self::theme('acme/b', ['parent' => 'acme/a', 'design' => ['places' => ['side' => ['label' => 'At the side', 'block' => 'acme/x/Grid', 'area' => 'side']]]]),
        ]), 'acme/b');

        self::assertSame(['side'], array_keys($chain->frames(Frame::PLACES)));
        self::assertSame('acme/x/Grid', $chain->frames(Frame::PLACES)['side']->block);
        $dark = $chain->frames(Frame::SURFACES)['dark'];
        self::assertSame(['acme/a/Section', 'first', ['background' => 'dark'], 'On dark'], [$dark->block, $dark->area, $dark->options, $dark->label]);
        self::assertSame([], ThemeChain::resolve(new Extensions([self::theme('acme/c', [])]), 'acme/c')->frames(Frame::PLACES));
    }

    public function testChildrenReplaceAndDropFieldsOfTheirParents(): void
    {
        // Decisions 0128 and 0386: a child replaces a field of the same name, false drops it.
        $chain = ThemeChain::resolve(new Extensions([
            self::theme('acme/a', ['fields' => [
                'brand' => ['type' => 'headline'],
                'profiles' => ['type' => 'list', 'fields' => ['link' => ['type' => 'link']]],
                'note' => ['type' => 'text'],
            ]]),
            self::theme('acme/b', ['parent' => 'acme/a', 'fields' => ['profiles' => false, 'note' => ['type' => 'headline'], 'instagram' => ['type' => 'link']]]),
        ]), 'acme/b');

        self::assertSame(['brand' => ['type' => 'headline'], 'note' => ['type' => 'headline'], 'instagram' => ['type' => 'link']], $chain->fields());
    }

    public function testCollectsTheTextSizesOfTheThemes(): void
    {
        // Decision 0397: a child replaces a size of the same name or drops it, the order stays the parent's.
        $chain = ThemeChain::resolve(new Extensions([
            self::theme('acme/a', ['tokens' => ['size-s' => '0.9rem', 'size-l' => '1.4rem', 'leading' => '1.3'], 'text-sizes' => [
                'small' => ['label' => 'Small', 'size' => 'size-s'],
                'large' => ['label' => 'Large', 'size' => 'size-l'],
                'huge' => ['label' => 'Huge', 'size' => '3rem'],
            ]]),
            self::theme('acme/b', ['parent' => 'acme/a', 'text-sizes' => [
                'large' => ['label' => 'Bigger', 'size' => 'clamp(1rem, 2vw, 2rem)', 'leading' => 'leading'],
                'huge' => false,
                'lead' => ['label' => 'Introduction', 'size' => 'size-l', 'leading' => 1.4],
            ]]),
        ]), 'acme/b');

        self::assertSame(['small', 'large', 'lead'], array_keys($chain->textSizes()));
        self::assertSame('Bigger', $chain->textSizes()['large']->label);
        self::assertSame(
            '.text-size-small{font-size:var(--size-s);}.text-size-large{font-size:clamp(1rem, 2vw, 2rem);line-height:var(--leading);}.text-size-lead{font-size:var(--size-l);line-height:1.4;}',
            $chain->textSizeCss(),
            'Names of tokens become their variables, other values stay as written.',
        );
        self::assertSame('', ThemeChain::resolve(FixtureSite::extensions(), 'acme/site')->textSizeCss(), 'Without sizes no rules.');
    }

    public function testWorksWithoutTheme(): void
    {
        $chain = ThemeChain::resolve(FixtureSite::extensions(), null);

        self::assertNull($chain->active());
        self::assertSame('', $chain->css());
    }

    /**
     * @return iterable<string, array{Extensions, string, string}>
     */
    public static function brokenChains(): iterable
    {
        yield 'not installed' => [FixtureSite::extensions(), 'acme/nope', 'The theme acme/nope from config/app.yaml is not installed.'];
        yield 'not a theme' => [FixtureSite::extensions(), 'acme/news', 'acme/news is not a theme'];
        yield 'parent missing' => [FixtureSite::extensions('site'), 'acme/site', 'The theme acme/site needs its parent acme/base, which is not installed.'];
        yield 'circle' => [
            new Extensions([self::theme('acme/a', ['parent' => 'acme/b']), self::theme('acme/b', ['parent' => 'acme/a'])]),
            'acme/a',
            'acme/a → acme/b → acme/a inherit from each other in a circle',
        ];
        yield 'unknown key' => [new Extensions([self::theme('acme/a', ['colors' => []])]), 'acme/a', 'contains unknown keys: colors'];
        yield 'bad token name' => [new Extensions([self::theme('acme/a', ['tokens' => ['Primary' => 'red']])]), 'acme/a', 'the token "Primary" must be lower case'];
        yield 'unsafe value' => [new Extensions([self::theme('acme/a', ['tokens' => ['color' => ['x' => 'red;} body {display:none']]])]), 'acme/a', 'the token "color-x" must not be empty or contain'];
        yield 'list value' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => true]])]), 'acme/a', 'the token "x" must be text or a number'];
        yield 'no type' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => ['type' => 'size', 'value' => '1']]])]), 'acme/a', 'the token "x" needs a type: color, font, length, choice'];
        yield 'unknown description' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => ['type' => 'color', 'value' => '#fff', 'help' => 'x']]])]), 'acme/a', 'the token "x" contains unknown keys: help'];
        yield 'choice without options' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => ['type' => 'choice', 'value' => 'a']]])]), 'acme/a', 'is a choice and needs "options"'];
        yield 'value of the wrong type' => [new Extensions([self::theme('acme/a', ['tokens' => ['font' => ['body' => ['type' => 'font', 'value' => 'Arial']]]])]), 'acme/a', 'The token "font-body" of the theme acme/a is "Arial" but must be one of the fonts sans, serif'];
        yield 'contrast without colour' => [new Extensions([self::theme('acme/a', ['tokens' => ['color' => ['a' => ['type' => 'color', 'value' => '#fff', 'contrast' => 'b']]]])]), 'acme/a', 'is read against "b", which is no colour token'];
        yield 'bad font' => [new Extensions([self::theme('acme/a', ['fonts' => ['lora' => ['label' => 'Lora']]])]), 'acme/a', 'the font "lora" needs a lower case key, a "label" and a "family"'];
        yield 'bad script' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => '1'], 'scripts' => ['Arabic' => ['x' => '2']]])]), 'acme/a', 'the script "Arabic" needs a code of ISO 15924'];
        yield 'script with a type' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => '1'], 'scripts' => ['arab' => ['x' => ['type' => 'color', 'value' => '#fff']]]])]), 'acme/a', 'the tokens of the script "arab" are values only'];
        yield 'script with unknown token' => [new Extensions([self::theme('acme/a', ['tokens' => ['x' => '1'], 'scripts' => ['arab' => ['y' => '2']]])]), 'acme/a', 'The script "arab" of the theme acme/a changes tokens the themes do not have: y.'];
        yield 'design with unknown list' => [new Extensions([self::theme('acme/a', ['design' => ['columns' => []]])]), 'acme/a', '"design" may contain "places" and "surfaces"'];
        yield 'frame as a list' => [new Extensions([self::theme('acme/a', ['design' => ['places' => [['block' => 'Section']]]])]), 'acme/a', '"design.places" must list frames by name'];
        yield 'frame without area' => [new Extensions([self::theme('acme/a', ['design' => ['places' => ['column' => ['label' => 'Column', 'block' => 'Section']]]])]), 'acme/a', '"design.places.column" needs "area" as text'];
        yield 'frame with unknown key' => [new Extensions([self::theme('acme/a', ['design' => ['surfaces' => ['dark' => ['label' => 'Dark', 'block' => 'Section', 'area' => 'first', 'class' => 'dark']]]])]), 'acme/a', '"design.surfaces.dark" contains unknown keys: class. Allowed are label, block, variant, area, options'];
        yield 'frame with a bad name' => [new Extensions([self::theme('acme/a', ['design' => ['places' => ['Column' => ['label' => 'Column', 'block' => 'Section', 'area' => 'first']]]])]), 'acme/a', 'the name must be small letters'];
        yield 'field as text' => [new Extensions([self::theme('acme/a', ['fields' => ['address' => 'text']])]), 'acme/a', 'or be false to drop it from a parent'];
        yield 'preview as a list' => [new Extensions([self::theme('acme/a', ['preview' => 820])]), 'acme/a', '"preview" must give the widths by screen'];
        yield 'preview with a desktop' => [new Extensions([self::theme('acme/a', ['preview' => ['desktop' => 1200]])]), 'acme/a', 'from 240 to 2000 for tablet and phone'];
        yield 'preview too narrow' => [new Extensions([self::theme('acme/a', ['preview' => ['phone' => 100]])]), 'acme/a', 'from 240 to 2000'];
        yield 'text sizes as a list' => [new Extensions([self::theme('acme/a', ['text-sizes' => 'small'])]), 'acme/a', '"text-sizes" must list the sizes by name'];
        yield 'text size named normal' => [new Extensions([self::theme('acme/a', ['text-sizes' => ['normal' => ['label' => 'Normal', 'size' => '1rem']]])]), 'acme/a', 'other than "normal"'];
        yield 'text size without size' => [new Extensions([self::theme('acme/a', ['text-sizes' => ['large' => ['label' => 'Large']]])]), 'acme/a', 'the text size "large" needs a "label" and a "size"'];
        yield 'unsafe text size' => [new Extensions([self::theme('acme/a', ['text-sizes' => ['large' => ['label' => 'Large', 'size' => '2rem}body{x:y']]])]), 'acme/a', 'the text size "large" needs a "label" and a "size"'];
        yield 'text size with unknown key' => [new Extensions([self::theme('acme/a', ['text-sizes' => ['large' => ['label' => 'Large', 'size' => '2rem', 'weight' => 700]]])]), 'acme/a', 'the text size "large" contains unknown keys: weight'];
        yield 'bad parent' => [new Extensions([self::theme('acme/a', ['parent' => 5])]), 'acme/a', '"parent" must be the package name of a theme'];
    }

    #[DataProvider('brokenChains')]
    public function testExplainsBrokenChains(Extensions $extensions, string $active, string $message): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage($message);

        ThemeChain::resolve($extensions, $active);
    }

    /**
     * @param array<mixed> $theme
     */
    private static function theme(string $name, array $theme): ExtensionPackage
    {
        return new ExtensionPackage($name, '/tmp/' . $name, $name, theme: $theme);
    }
}
