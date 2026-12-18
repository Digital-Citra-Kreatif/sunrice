<?php

declare(strict_types=1);

namespace Sunrice\Admin\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Sunrice\Admin\Actions\Media\MeasureMediaSizes;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaSizeWriteFailed;
use Sunrice\Admin\Media\MediaSourceUnavailable;

/**
 * sunrice:media-sizes — make the image sizes again (after changing
 * `sunrice-admin.media.image_sizes`), for all images or some.
 *
 * @internal
 */
final class MediaSizesCommand extends Command
{
    protected $signature = 'sunrice:media-sizes {--id=* : Only these media ids} {--measure : Record actual dimensions without rebuilding files}';

    protected $description = 'Make the media library\'s image sizes again';

    public function handle(MeasureMediaSizes $measure): int
    {
        $ids = array_values(array_filter((array) $this->option('id'), 'is_numeric'));
        $query = Media::query()->where('mime_type', 'like', 'image/%')->when($ids !== [], fn (Builder $query) => $query->whereKey($ids));

        $count = 0;
        $failed = 0;
        $measureOnly = $this->option('measure') === true;
        foreach ($query->lazyById(100) as $media) {
            if ($media->isResizable()) {
                try {
                    $processed = $measureOnly ? $measure->handle($media) : (new GenerateImageSizes($media->id))->handle();
                    $count += (int) $processed;
                } catch (MediaSourceUnavailable|MediaSizeWriteFailed $e) {
                    $failed++;
                    $this->components->warn("#{$media->id} {$media->filename}: {$e->getMessage()}");
                }
            }
        }
        $verb = $measureOnly ? 'measured' : 'made';
        $this->components->info("Image sizes {$verb} for {$count} ".($count === 1 ? 'image' : 'images').'.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
