<?php

namespace App\Console\Commands;

use App\Services\UploadService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PrunePendingUploads extends Command
{
    /**
     * @var string
     */
    protected $signature = 'uploads:prune-pending
                            {--hours=24 : Remove items older than this many hours}
                            {--dry-run : List what would be removed without deleting anything}';

    /**
     * @var string
     */
    protected $description = 'Delete unused pending images and incomplete chunked uploads';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = time() - $hours * 3600;
        $dryRun = (bool) $this->option('dry-run');

        $images = $this->prunePendingImages($cutoff, $dryRun);
        $uploads = $this->pruneIncompleteUploads($cutoff, $dryRun);

        $this->info(sprintf(
            '%s %d pending image(s) and %d incomplete upload(s) older than %d hour(s).',
            $dryRun ? 'Would remove' : 'Removed',
            $images,
            $uploads,
            $hours
        ));

        return self::SUCCESS;
    }

    /**
     * Delete images in the pending folder last modified before the cutoff.
     */
    private function prunePendingImages(int $cutoff, bool $dryRun): int
    {
        $directory = rtrim(config('clf.uploads.directory'), '/\\').'/'.UploadService::PENDING_FOLDER;

        if (! is_dir($directory)) {
            return 0;
        }

        $count = 0;

        foreach (new \DirectoryIterator($directory) as $file) {
            if (! $file->isFile() || $file->getMTime() >= $cutoff) {
                continue;
            }

            $this->line(($dryRun ? 'Would remove image: ' : 'Removed image: ').$file->getFilename());

            if (! $dryRun) {
                @unlink($file->getPathname());
            }

            $count++;
        }

        return $count;
    }

    /**
     * Delete chunk directories that have not received a chunk since the cutoff.
     */
    private function pruneIncompleteUploads(int $cutoff, bool $dryRun): int
    {
        $disk = Storage::disk('local');
        $count = 0;

        foreach ($disk->directories('chunks') as $directory) {
            if (filemtime($disk->path($directory)) >= $cutoff) {
                continue;
            }

            $this->line(($dryRun ? 'Would remove upload: ' : 'Removed upload: ').basename($directory));

            if (! $dryRun) {
                $disk->deleteDirectory($directory);
            }

            $count++;
        }

        return $count;
    }
}
