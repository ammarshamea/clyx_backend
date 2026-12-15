<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Support\ImageVariants;
use Illuminate\Console\Command;

class OptimizeProjectImages extends Command
{
    protected $signature = 'projects:optimize-images {--force : Rebuild variants that already exist}';

    protected $description = 'Write WebP/AVIF copies (400, 800, 1600 wide) of every stored project image. Originals are kept.';

    public function handle(): int
    {
        $done = $skipped = $failed = 0;

        Project::query()->orderBy('id')->each(function (Project $project) use (&$done, &$skipped, &$failed) {
            $path = $project->getRawOriginal('image');
            if (! $path || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                $this->line("skip #{$project->id} {$project->slug}: not a stored file");
                $skipped++;

                return;
            }
            if ($project->rawImageVariants() && ! $this->option('force')) {
                $skipped++;

                return;
            }

            ImageVariants::delete($project->rawImageVariants());
            $variants = ImageVariants::generate($path);
            if (! $variants) {
                $this->warn("fail #{$project->id} {$project->slug}: {$path} is missing or unreadable");
                $failed++;

                return;
            }
            $project->image_variants = $variants;
            $project->saveQuietly();
            $sizes = implode(', ', array_keys($variants['webp']));
            $this->info("ok   #{$project->id} {$project->slug}: {$variants['width']}x{$variants['height']} -> {$sizes}");
            $done++;
        });

        $this->newLine();
        $this->line("optimized {$done}, skipped {$skipped}, failed {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
