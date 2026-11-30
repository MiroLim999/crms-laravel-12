<?php

namespace App\Console\Commands;

use App\Support\FileVault;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Encrypt saved records' files still stored plain (App\Support\FileVault):
 * those saved before files were encrypted, or while encrypting failed.
 *
 * Safe to run any time and as often as wanted: an encrypted file is left as it
 * is. Scheduled daily (routes/console.php).
 */
class EncryptStoredFiles extends Command
{
    protected $signature = 'crms:encrypt-files';

    protected $description = "Encrypt saved records' scans, page images and crops still stored plain";

    public function handle(): int
    {
        if (! FileVault::enabled()) {
            $this->warn('File encryption is off (CRMS_ENCRYPT_FILES=false): nothing done.');

            return self::SUCCESS;
        }

        $disk = Storage::disk('local');
        $encrypted = 0;
        $already = 0;
        $failed = 0;

        foreach (FileVault::FOLDERS as $folder) {
            foreach ($disk->allFiles($folder) as $path) {
                if (str_ends_with($path, '.encrypting')) {
                    $disk->delete($path); // left by an interrupted run
                    continue;
                }
                try {
                    FileVault::encryptFile($disk->path($path)) ? $encrypted++ : $already++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("{$path}: {$e->getMessage()}");
                }
            }
        }

        $this->info("Encrypted {$encrypted} file(s); {$already} already encrypted".($failed ? "; {$failed} failed" : '').'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
