<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Purane media rows (media.disk = 's3') ki files S3 se download karke local
 * 'uploads' disk par copy karta hai aur DB me disk column update kar deta hai.
 *
 * Isko chalane se pehle .env me AWS_* credentials abhi bhi valid hone chahiye,
 * warna S3 se file padhi nahi ja sakegi.
 */
class MigrateS3MediaToLocal extends Command
{
    protected $signature = 'media:migrate-s3-to-local
                            {--dry-run : Sirf report dikhaye, kuch copy/update na kare}
                            {--chunk=100 : Ek baar me kitne media rows process karne hain}';

    protected $description = 'S3 par padi purani media files ko local uploads disk par migrate karta hai';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $mediaModel = config('media-library.media_model');
        $target = 'uploads';

        if (! array_key_exists('s3', config('filesystems.disks', []))) {
            $this->error("config/filesystems.php me 's3' disk defined nahi hai - migrate nahi kar sakte.");

            return self::FAILURE;
        }

        $query = $mediaModel::query()->where('disk', 's3');
        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('S3 par koi media row nahi mili. Kuch karne ki zarurat nahi.');

            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "{$total} media rows S3 par mili. Migration shuru...");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $migrated = 0;
        $missing = 0;
        $failed = [];

        $query->chunkById((int) $this->option('chunk'), function ($chunk) use (
            &$migrated, &$missing, &$failed, $dryRun, $target, $bar
        ) {
            foreach ($chunk as $media) {
                $bar->advance();
                $path = $media->getPath();

                try {
                    if (! Storage::disk('s3')->exists($path)) {
                        $missing++;
                        continue;
                    }

                    if ($dryRun) {
                        $migrated++;
                        continue;
                    }

                    $stream = Storage::disk('s3')->readStream($path);
                    Storage::disk($target)->writeStream($path, $stream);

                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    $update = ['disk' => $target];
                    if (array_key_exists('conversions_disk', $media->getAttributes())) {
                        $update['conversions_disk'] = $target;
                    }
                    $media->forceFill($update)->saveQuietly();

                    $migrated++;
                } catch (Throwable $e) {
                    $failed[] = "media #{$media->getKey()} ({$path}): " . $e->getMessage();
                }
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->info("Migrate hui: {$migrated}");
        $this->warn("S3 par file hi nahi mili: {$missing}");

        if ($failed) {
            $this->error('Fail hui: ' . count($failed));
            foreach (array_slice($failed, 0, 20) as $line) {
                $this->line('  - ' . $line);
            }
            if (count($failed) > 20) {
                $this->line('  ... aur ' . (count($failed) - 20) . ' aur');
            }
        }

        if ($dryRun) {
            $this->comment('Dry run tha - DB me kuch change nahi hua.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
