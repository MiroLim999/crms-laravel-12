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
 *
 * An encrypted copy left beside its file ("<file>.<id>.encrypting") by a run
 * that stopped halfway is only removed when its file is still there. When the
 * file itself is gone (an older CRMS deleted the original before putting the
 * copy in its place, and stopped there), the copy is the only one left: if it
 * reads back whole, it is put back in the file's place, and otherwise kept and
 * reported, never deleted.
 */
class EncryptStoredFiles extends Command
{
    protected $signature = 'crms:encrypt-files';

    protected $description = "Encrypt saved records' scans, page images and crops still stored plain";

    /** A copy younger than this may still be being written by a record save: left alone. */
    private const LEFTOVER_AFTER_SECONDS = 3600;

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
        $restored = 0;

        foreach (FileVault::FOLDERS as $folder) {
            foreach ($disk->allFiles($folder) as $path) {
                if (str_ends_with($path, FileVault::TEMPORARY_SUFFIX)) {
                    match ($this->leftover($path)) {
                        'restored' => $restored++,
                        'kept' => $failed++,
                        default => null,
                    };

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

        $this->info("Encrypted {$encrypted} file(s); {$already} already encrypted"
            .($restored ? "; {$restored} put back from an encrypted copy" : '')
            .($failed ? "; {$failed} failed" : '').'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * An encrypted copy left beside its file: "removed" (its file is there),
     * "restored" (it took the missing file's place), "kept" (the only copy, but
     * it does not read back: left for a person to look at), or "waiting" (young
     * enough to be still in the writing).
     */
    private function leftover(string $path): string
    {
        $disk = Storage::disk('local');
        if (time() - $disk->lastModified($path) < self::LEFTOVER_AFTER_SECONDS) {
            return 'waiting';
        }

        // "<file>.encrypting" (older CRMS) or "<file>.<8 hex>.encrypting".
        $original = (string) preg_replace('/(\.[0-9a-f]{8})?'.preg_quote(FileVault::TEMPORARY_SUFFIX, '/').'$/', '', $path);

        if ($disk->exists($original)) {
            $disk->delete($path);

            return 'removed';
        }

        if (FileVault::isIntact($disk->path($path)) && @rename($disk->path($path), $disk->path($original))) {
            $this->warn("{$original}: was missing; put back from its encrypted copy.");

            return 'restored';
        }

        $this->error("{$original}: is missing, and its encrypted copy {$path} does not read back. Kept for a person to look at; restore the file from a backup.");

        return 'kept';
    }
}
