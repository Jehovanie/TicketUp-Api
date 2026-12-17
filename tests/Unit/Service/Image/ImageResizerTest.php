<?php

namespace App\Tests\Unit\Service\Image;

use App\Enum\ImageVariant;
use App\Service\Image\ImageResizer;
use PHPUnit\Framework\TestCase;

final class ImageResizerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    private function image(int $width, int $height, string $format = 'jpeg', bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($transparent) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 127));
        }
        $path = tempnam(sys_get_temp_dir(), 'resizer');
        $this->files[] = $path;
        'png' === $format ? imagepng($image, $path) : imagejpeg($image, $path);

        return $path;
    }

    /** @return array{0: int, 1: int} */
    private static function webpSize(string $webp): array
    {
        $info = getimagesizefromstring($webp);
        self::assertSame(IMAGETYPE_WEBP, $info[2]);

        return [$info[0], $info[1]];
    }

    public function testLandscapeImage(): void
    {
        $variants = (new ImageResizer())->variants($this->image(4000, 2000));

        self::assertSame([150, 150], self::webpSize($variants['thumbnail']['contents']), 'recadrée en carré');
        self::assertSame([800, 400], self::webpSize($variants['medium']['contents']));
        self::assertSame([1600, 800], self::webpSize($variants['large']['contents']));
        self::assertSame(1600, $variants['large']['width']);
        self::assertSame(800, $variants['large']['height']);
    }

    public function testPortraitImageUsesTheTallerLargeFrame(): void
    {
        $variants = (new ImageResizer())->variants($this->image(2000, 4000));

        self::assertSame([900, 1800], self::webpSize($variants['large']['contents']), 'cadre 1600 × 1800');
        self::assertSame([400, 800], self::webpSize($variants['medium']['contents']));
        self::assertSame([150, 150], self::webpSize($variants['thumbnail']['contents']));
    }

    public function testSmallImageIsNeverEnlarged(): void
    {
        $variants = (new ImageResizer())->variants($this->image(120, 90));

        self::assertSame([120, 90], self::webpSize($variants['large']['contents']));
        self::assertSame([120, 90], self::webpSize($variants['medium']['contents']));
        self::assertSame([90, 90], self::webpSize($variants['thumbnail']['contents']), 'recadrée, pas agrandie');
    }

    public function testTransparencyIsKept(): void
    {
        $variants = (new ImageResizer())->variants($this->image(400, 400, 'png', true));

        $thumbnail = imagecreatefromstring($variants['thumbnail']['contents']);
        self::assertGreaterThan(100, imagecolorsforindex($thumbnail, imagecolorat($thumbnail, 75, 75))['alpha']);
    }

    public function testUnreadableFileThrows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'resizer');
        $this->files[] = $path;
        file_put_contents($path, 'pas une image');

        $this->expectException(\RuntimeException::class);
        (new ImageResizer())->variants($path);
    }

    public function testVariantKeysSitNextToTheOriginal(): void
    {
        self::assertSame('events/42/abc-affiche/thumbnail.webp', ImageVariant::THUMBNAIL->keyFor('events/42/abc-affiche.jpg'));
        self::assertSame('events/42/abc/medium.webp', ImageVariant::MEDIUM->keyFor('events/42/abc'), 'sans extension');
        self::assertSame('events/4.2/abc/large.webp', ImageVariant::LARGE->keyFor('events/4.2/abc'), 'le point d’un dossier n’est pas une extension');
    }
}
