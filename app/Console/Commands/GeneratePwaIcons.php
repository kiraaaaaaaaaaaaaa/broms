<?php

namespace App\Console\Commands;

use GdImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Makes the install-as-an-app icons from the office logo with PHP GD:
 *
 *   public/images/icons/icon-192.png            manifest "any"
 *   public/images/icons/icon-512.png            manifest "any"
 *   public/images/icons/maskable-512.png        manifest "maskable" (logo
 *                                               inside the 80% safe zone)
 *   public/images/icons/apple-touch-icon-180.png  iPhone / iPad home screen
 *                                               (no transparency)
 *   public/images/icons/favicon-32.png          browser tab
 *
 * The outputs are committed; run again only when the logo changes.
 */
class GeneratePwaIcons extends Command
{
    /** Background behind the logo where transparency is not allowed. */
    public const BACKGROUND = '#ffffff';

    /**
     * Output file => square size in px, logo size as a share of that side,
     * and whether the canvas is filled with BACKGROUND (opaque) or left
     * transparent.
     *
     * @var array<string, array{size: int, logo: float, background: bool}>
     */
    public const ICONS = [
        'icon-192.png' => ['size' => 192, 'logo' => 1.0, 'background' => false],
        'icon-512.png' => ['size' => 512, 'logo' => 1.0, 'background' => false],
        'maskable-512.png' => ['size' => 512, 'logo' => 0.72, 'background' => true],
        'apple-touch-icon-180.png' => ['size' => 180, 'logo' => 0.86, 'background' => true],
        'favicon-32.png' => ['size' => 32, 'logo' => 1.0, 'background' => false],
    ];

    protected $signature = 'app:pwa-icons
        {--source= : Source image (default: public/images/mfbm.png)}
        {--output= : Output folder (default: public/images/icons)}';

    protected $description = 'Generate the install-as-an-app (PWA) icons from the office logo';

    /**
     * Load the source logo and write every icon in ICONS to the output
     * folder as PNG, overwriting existing files.
     *
     * @return int FAILURE when GD is missing or the logo cannot be read
     */
    public function handle(): int
    {
        if (! function_exists('imagecreatefrompng')) {
            $this->error('The PHP GD extension is required (enable extension=gd in php.ini).');

            return self::FAILURE;
        }

        $source = $this->option('source') ?: public_path('images/mfbm.png');
        $output = $this->option('output') ?: public_path('images/icons');

        if (! is_file($source)) {
            $this->error("Logo not found: {$source}");

            return self::FAILURE;
        }

        $logo = @imagecreatefromstring((string) file_get_contents($source));

        if (! $logo instanceof GdImage) {
            $this->error("Could not read the image: {$source}");

            return self::FAILURE;
        }

        imagesavealpha($logo, true);
        File::ensureDirectoryExists($output);

        foreach (self::ICONS as $file => $spec) {
            $icon = $this->render($logo, $spec['size'], $spec['logo'], $spec['background']);
            $path = rtrim($output, '/\\').DIRECTORY_SEPARATOR.$file;

            imagepng($icon, $path, 9);

            $this->line("  {$file} ({$spec['size']}×{$spec['size']})");
        }

        $this->info('PWA icons written to '.$output);

        return self::SUCCESS;
    }

    /**
     * The logo centred on a square canvas, scaled to $scale of its side.
     * The aspect ratio is kept, so a non-square logo is fitted inside the box.
     */
    private function render(GdImage $logo, int $size, float $scale, bool $background): GdImage
    {
        $canvas = imagecreatetruecolor($size, $size);
        // Blending off while filling, so the transparent fill replaces the
        // pixels instead of being blended onto black; back on for the logo.
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);

        if ($background) {
            [$r, $g, $b] = sscanf(self::BACKGROUND, '#%02x%02x%02x');
            $fill = imagecolorallocate($canvas, $r, $g, $b);
        } else {
            $fill = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        }

        imagefilledrectangle($canvas, 0, 0, $size - 1, $size - 1, $fill);
        imagealphablending($canvas, true);

        $sourceWidth = imagesx($logo);
        $sourceHeight = imagesy($logo);
        $box = (int) round($size * $scale);
        $ratio = min($box / $sourceWidth, $box / $sourceHeight);
        $width = max(1, (int) round($sourceWidth * $ratio));
        $height = max(1, (int) round($sourceHeight * $ratio));

        imagecopyresampled(
            $canvas,
            $logo,
            intdiv($size - $width, 2),
            intdiv($size - $height, 2),
            0,
            0,
            $width,
            $height,
            $sourceWidth,
            $sourceHeight,
        );

        return $canvas;
    }
}
