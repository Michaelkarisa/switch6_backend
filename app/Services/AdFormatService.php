<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * One place that knows what a valid ad creative looks like.
 *
 *   video   full screen (16:9, anywhere from 720p to 1080p)
 *   image   1/3 of the screen width (427 wide at 720 tall, i.e. 0.593 : 1)
 *   banner  4:3 card for pay-bill / till / donation details
 *
 * Image dimensions are read from the uploaded file itself. Video dimensions can't be
 * read without ffprobe, so the client reports them (it reads them from the file's metadata).
 */
class AdFormatService
{
    public const FORMATS = ['video', 'image', 'banner'];

    /** Formats usable in live-match bid slots (images only). */
    public const BID_FORMATS = ['image', 'banner'];

    /** The `file_type` column only knows image|video; banners are images. */
    public static function fileTypeFor(string $format): string
    {
        return $format === 'video' ? 'video' : 'image';
    }

    /**
     * @return array{ad_format:string,file_type:string,width:?int,height:?int}
     */
    public function resolve(string $format, ?UploadedFile $file, ?int $clientWidth = null, ?int $clientHeight = null): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw ValidationException::withMessages(['ad_format' => ['Choose a video, image or banner ad.']]);
        }

        $width  = $clientWidth;
        $height = $clientHeight;

        if ($file && $format !== 'video') {
            $info = @getimagesize($file->getRealPath());
            if ($info === false) {
                throw ValidationException::withMessages(['file' => ['This file is not a readable image.']]);
            }
            [$width, $height] = [(int) $info[0], (int) $info[1]];
        }

        if ($file) {
            $this->assertMime($format, $file);
        }

        // Without a file (re-using a stored path) we can't check dimensions.
        if ($width && $height) {
            $this->assertDimensions($format, $width, $height);
        } elseif ($file) {
            throw ValidationException::withMessages(['width' => ['Could not read the width and height of this file.']]);
        }

        return [
            'ad_format' => $format,
            'file_type' => self::fileTypeFor($format),
            'width'     => $width,
            'height'    => $height,
        ];
    }

    public function assertDimensions(string $format, int $width, int $height): void
    {
        $rule = config("ads.formats.{$format}");
        $label = $rule['label'];

        if (isset($rule['max_height']) && $height > $rule['max_height']) {
            throw ValidationException::withMessages([
                'file' => ["{$label} ads can be at most {$rule['max_height']}px tall (this one is {$height}px). Accepted: {$rule['ideal']}."],
            ]);
        }

        if ($height < $rule['min_height']) {
            throw ValidationException::withMessages([
                'file' => ["{$label} ads must be at least {$rule['min_height']}px tall (this one is {$height}px). Ideal: {$rule['ideal']}."],
            ]);
        }

        // Video: any size inside the 720p to 1080p (1088p) range is accepted, whatever its exact ratio.
        if ($format === 'video') {
            if ($width < $rule['min_width'] || $width > $rule['max_width']) {
                throw ValidationException::withMessages(['file' => ["Video ads must be {$rule['min_width']} to {$rule['max_width']}px wide (this one is {$width}px)."]]);
            }

            return;
        }

        $ratio = $width / max(1, $height);
        $drift = abs($ratio - $rule['ratio']) / $rule['ratio'];

        if ($drift > $rule['tolerance']) {
            throw ValidationException::withMessages([
                'file' => [sprintf(
                    '%s ads need a %s aspect ratio. This file is %dx%d. Ideal: %s.',
                    $label, $this->ratioLabel($format), $width, $height, $rule['ideal']
                )],
            ]);
        }

        if ($format === 'banner' && $width <= $height) {
            throw ValidationException::withMessages(['file' => ['A banner must be wider than it is tall (4:3).']]);
        }
    }

    private function assertMime(string $format, UploadedFile $file): void
    {
        $mime = (string) $file->getMimeType();
        $ok = $format === 'video'
            ? str_starts_with($mime, 'video/')
            : in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);

        if (! $ok) {
            throw ValidationException::withMessages([
                'file' => [$format === 'video' ? 'Upload an MP4, WebM or MOV video.' : 'Upload a JPG, PNG or WebP image.'],
            ]);
        }
    }

    private function ratioLabel(string $format): string
    {
        return match ($format) {
            'video'  => '16:9',
            'image'  => 'one-third-screen (427:720)',
            'banner' => '4:3',
        };
    }

    /** Spec the UI shows next to the upload box. */
    public function publicSpecs(): array
    {
        $out = [];
        foreach (config('ads.formats') as $key => $rule) {
            $out[$key] = [
                'label'      => $rule['label'],
                'min_height' => $rule['min_height'],
                'max_height' => $rule['max_height'] ?? null,
                'ratio'      => round($rule['ratio'], 4),
                'tolerance'  => $rule['tolerance'],
                'ideal'      => $rule['ideal'],
            ];
        }

        return $out;
    }
}
