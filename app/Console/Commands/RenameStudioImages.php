<?php

namespace App\Console\Commands;

use App\Models\LocalStudioAsset;
use App\Services\LocalStudioFiles;
use Illuminate\Console\Command;

class RenameStudioImages extends Command
{
    protected $signature = 'local-studio:rename-images {--project= : Limit changes to this project ID}';

    protected $description = 'Replace GUID image filenames on the local disk, keeping asset URLs unchanged';

    public function handle(LocalStudioFiles $files): int
    {
        $changed = 0;
        $failed = 0;
        $query = LocalStudioAsset::where('mime', 'like', 'image/%');
        if ($this->option('project') !== null) {
            $query->where('project_id', (int) $this->option('project'));
        }
        foreach ($query->lazyById() as $asset) {
            try {
                if ($files->renameLegacy($asset)) {
                    $changed++;
                }
            } catch (\Throwable $error) {
                $this->error("Asset {$asset->id}: ".$error->getMessage());
                $failed++;
            }
        }
        $this->info("Renamed $changed images. $failed errors.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
