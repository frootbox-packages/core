<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Media;

use Frootbox\Core\Media\Images;
use Frootbox\Core\ProjectPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Every format the driver claims really comes out: some builds of GD
 * claim AVIF without an encoder and wrote empty files (decision 0173).
 */
#[CoversClass(Images::class)]
final class ImagesTest extends TestCase
{
    private string $file = '';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fb-images-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/var', 0o777, true);
        new \ReflectionProperty(Images::class, 'writes')->setValue(null, []);
        $this->file = (string) tempnam(sys_get_temp_dir(), 'fb');
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 31, 47, (int) imagecolorallocate($image, 200, 120, 40));
        imagejpeg($image, $this->file, 90);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        array_map(unlink(...), $this->marks());
        @rmdir($this->root . '/var/cache/images');
        @rmdir($this->root . '/var/cache');
        @rmdir($this->root . '/var');
        @rmdir($this->root);
    }

    public function testMakesRoomForALargePhotoBelowTheLimitOfPixels(): void
    {
        $before = \ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage() + 64 * 1024 * 1024));

        try {
            Images::makeRoom(4284, 5712);
            $raised = (int) \ini_get('memory_limit');
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertGreaterThan(4284 * 5712 * 4 * 2, $raised, 'A photo of 24 million pixels is decoded and turned in memory.');
    }

    public function testWritesEveryFormatItSupports(): void
    {
        $images = $this->images();

        foreach (['avif', 'webp', 'jpg', 'png'] as $extension) {
            if ($images->supports($extension)) {
                self::assertNotSame('', $images->render($this->file, 32, 0, 500, 500, $extension), $extension);
            }
        }

        self::assertTrue($images->supports('jpg'));
        self::assertFalse($images->supports('gif'));
    }

    public function testShrinksAnOriginalToALongerSide(): void
    {
        // Decision 0328: at most the longer side asked for, never larger.
        $images = $this->images();
        $target = $this->file . '.out';

        try {
            self::assertSame([32, 24], $this->dimensions($images->prepare($this->file, $target, 32)));
            self::assertSame(32, Images::longerSide($this->file, 32));
            self::assertSame([64, 48], $this->dimensions($images->prepare($this->file, $target, 100)));
            self::assertSame(64, Images::longerSide($this->file, 100));
            self::assertSame([64, 48], $this->dimensions($images->prepare($this->file, $target)));
            self::assertSame(64, Images::longerSide($this->file));
            self::assertNull(Images::longerSide(__FILE__, 32));
        } finally {
            @unlink($target);
        }
    }

    public function testKeepsTheAnswerOfATestImage(): void
    {
        // Decision 0382: once per installation, not once per request.
        $supported = $this->images()->supports('jpg');
        $marks = $this->marks();

        self::assertTrue($supported);
        self::assertCount(1, $marks);
        self::assertSame('yes', file_get_contents($marks[0]));
    }

    public function testTakesAMarkLeftByACrashAsNo(): void
    {
        // Decision 0382: a test that took its process down left its mark.
        $this->images()->supports('jpg');
        $marks = $this->marks();
        file_put_contents($marks[0], 'probing ' . (time() - 60));
        new \ReflectionProperty(Images::class, 'writes')->setValue(null, []);

        self::assertFalse($this->images()->supports('jpg'));
        self::assertSame('no', file_get_contents($marks[0]));
    }

    public function testLeavesAFreshMarkToTheRequestTesting(): void
    {
        $this->images()->supports('jpg');
        $marks = $this->marks();
        file_put_contents($marks[0], 'probing ' . time());
        new \ReflectionProperty(Images::class, 'writes')->setValue(null, []);

        self::assertFalse($this->images()->supports('jpg'));
        self::assertStringStartsWith('probing ', (string) file_get_contents($marks[0]));
    }

    public function testNamesItsDriver(): void
    {
        // Decision 0334: the screen of the shop sync shows it.
        self::assertMatchesRegularExpression(\extension_loaded('imagick') ? '/^Imagick/' : '/^GD/', Images::describe());
    }

    /**
     * @return list<string>
     */
    private function marks(): array
    {
        $marks = glob($this->root . '/var/cache/images/*');

        return false === $marks ? [] : $marks;
    }

    private function images(): Images
    {
        return new Images(new ProjectPaths($this->root));
    }

    /**
     * @param array<string, mixed>|object $facts
     *
     * @return list<mixed>
     */
    private function dimensions(array|object $facts): array
    {
        self::assertIsArray($facts);

        return [$facts['width'], $facts['height']];
    }
}
