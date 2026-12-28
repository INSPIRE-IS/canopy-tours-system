<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Spatie\Browsershot\Browsershot;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class BoardingPassPdf
{
    public function save(Browsershot $shot, string $path): void
    {
        $chromePath = config('browsershot.chrome_path');
        if (empty($chromePath)) {
            Log::warning('Browsershot chrome path not resolved; using default detection.');
        } else {
            $shot->setChromePath($chromePath);
        }

        if (config('browsershot.no_sandbox', false)) {
            $shot->noSandbox();
        }

        // Supervisor can start workers without a home for Chrome's Crashpad and XDG files.
        $home = getenv('HOME');
        $temporaryHome = null;
        if (! $home || $home === '/' || ! is_dir($home) || ! is_writable($home)) {
            $temporaryHome = TemporaryDirectory::make(storage_path('app'));
        }

        try {
            if ($temporaryHome) {
                $shot->setEnvironmentOptions([
                    'HOME' => $temporaryHome->path(),
                    'XDG_DATA_HOME' => $temporaryHome->path('data'),
                    'XDG_CONFIG_HOME' => $temporaryHome->path('config'),
                    'XDG_CACHE_HOME' => $temporaryHome->path('cache'),
                ]);
            }

            $shot->format('A4')
                ->showBackground()
                ->margins(0, 0, 0, 0)
                ->scale(1.0)
                ->timeout(60000)
                ->save($path);
        } finally {
            $temporaryHome?->delete();
        }
    }
}
