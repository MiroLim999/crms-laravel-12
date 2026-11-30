<?php

namespace App\Support;

use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Saved records' files, encrypted on disk: the scans (scans/), the page images
 * and the line crops (records/<id>/). A copy of the storage folder, or of the
 * disk, shows nothing without APP_KEY.
 *
 * AES-256-GCM in 1 MB chunks, so a 200 MB scan is never held in memory whole.
 * Each file has its own key, derived from APP_KEY and a random salt, and every
 * chunk is authenticated with its place in the file: a file that was changed,
 * reordered or cut short is refused, never shown.
 *
 *   "CRMSENC1" | salt (16) | chunk... ; chunk = nonce (12) | length (4) | ciphertext | tag (16)
 *
 * Files written before this (or by a setup without it) are plain; every reader
 * here accepts both, and `crms:encrypt-files` (daily) encrypts what is left.
 * The working files of a scan in progress (documents/) stay plain: Kraken and
 * TrOCR read them, and they are deleted once the record is saved.
 */
class FileVault
{
    public const MAGIC = 'CRMSENC1';

    private const SALT_BYTES = 16;

    private const NONCE_BYTES = 12;

    private const TAG_BYTES = 16;

    private const CHUNK_BYTES = 1048576;

    /** Bytes a chunk adds to its plain text. */
    private const CHUNK_OVERHEAD = self::NONCE_BYTES + 4 + self::TAG_BYTES;

    /** The folders whose files are kept encrypted. */
    public const FOLDERS = ['scans', 'records'];

    public static function enabled(): bool
    {
        return (bool) config('crms.encrypt_files', true);
    }

    /**
     * Encrypt these files of the local disk, where not done yet.
     *
     * @param  iterable<string|null>  $paths  paths on the local disk
     * @return int how many were encrypted now
     */
    public static function encryptStored(iterable $paths): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $disk = Storage::disk('local');
        $done = 0;
        foreach ($paths as $path) {
            if ($path === null || $path === '' || ! $disk->exists($path)) {
                continue;
            }
            if (self::encryptFile($disk->path($path))) {
                $done++;
            }
        }

        return $done;
    }

    public static function isEncrypted(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        $start = fread($handle, strlen(self::MAGIC));
        fclose($handle);

        return $start === self::MAGIC;
    }

    /**
     * Encrypt a file in place. The encrypted copy is written beside it and then
     * takes its place, so the file is never left half-written.
     *
     * @return bool false when it was encrypted already
     */
    public static function encryptFile(string $file): bool
    {
        if (self::isEncrypted($file)) {
            return false;
        }

        $salt = random_bytes(self::SALT_BYTES);
        $key = self::fileKey(self::keys()[0], $salt);
        $temporary = $file.'.encrypting';

        $in = fopen($file, 'rb');
        $out = fopen($temporary, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException("Cannot encrypt {$file}.");
        }

        try {
            fwrite($out, self::MAGIC.$salt);
            $index = 0;
            $chunk = self::read($in, self::CHUNK_BYTES);
            do {
                $next = self::read($in, self::CHUNK_BYTES);
                $final = $next === '';
                $nonce = random_bytes(self::NONCE_BYTES);
                $tag = '';
                $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($index, $final), self::TAG_BYTES);
                if ($cipher === false) {
                    throw new RuntimeException("Cannot encrypt {$file}.");
                }
                fwrite($out, $nonce.pack('N', strlen($cipher)).$cipher.$tag);
                $chunk = $next;
                $index++;
            } while (! $final);
        } finally {
            fclose($in);
            fclose($out);
        }

        if (! @rename($temporary, $file)) {
            // Windows will not replace a file with rename().
            @unlink($file);
            if (! rename($temporary, $file)) {
                throw new RuntimeException("Cannot replace {$file} with its encrypted copy.");
            }
        }

        return true;
    }

    /**
     * The file's plain contents, chunk by chunk (plain files as they are).
     *
     * @return \Generator<int, string>
     */
    public static function chunks(string $file): \Generator
    {
        $in = fopen($file, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        try {
            $magic = self::read($in, strlen(self::MAGIC));
            if ($magic !== self::MAGIC) {
                yield $magic;
                while (($part = self::read($in, self::CHUNK_BYTES)) !== '') {
                    yield $part;
                }

                return;
            }

            $salt = self::read($in, self::SALT_BYTES);
            $keys = array_map(fn (string $appKey) => self::fileKey($appKey, $salt), self::keys());
            $index = 0;
            $final = false;
            while (! $final) {
                $head = self::read($in, self::NONCE_BYTES + 4);
                if (strlen($head) !== self::NONCE_BYTES + 4) {
                    throw new RuntimeException("{$file} is cut short.");
                }
                $nonce = substr($head, 0, self::NONCE_BYTES);
                $length = unpack('N', substr($head, self::NONCE_BYTES))[1];
                if ($length > self::CHUNK_BYTES) {
                    throw new RuntimeException("{$file} is damaged.");
                }
                $cipher = self::read($in, $length);
                $tag = self::read($in, self::TAG_BYTES);
                $final = self::read($in, 1) === '';
                if (! $final) {
                    fseek($in, -1, SEEK_CUR);
                }

                $plain = false;
                foreach ($keys as $key) {
                    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($index, $final));
                    if ($plain !== false) {
                        break;
                    }
                }
                if ($plain === false) {
                    throw new RuntimeException("{$file} was changed, is damaged, or was encrypted with another APP_KEY.");
                }
                yield $plain;
                $index++;
            }
        } finally {
            fclose($in);
        }
    }

    /** Write the file's plain contents to $destination (a training export, say). */
    public static function decryptTo(string $file, string $destination): void
    {
        $out = fopen($destination, 'wb');
        if ($out === false) {
            throw new RuntimeException("Cannot write {$destination}.");
        }
        try {
            foreach (self::chunks($file) as $part) {
                fwrite($out, $part);
            }
        } finally {
            fclose($out);
        }
    }

    public static function contents(string $file): string
    {
        return implode('', iterator_to_array(self::chunks($file), false));
    }

    /** The plain size of a file, without reading it. */
    public static function plainSize(string $file): int
    {
        $size = (int) filesize($file);
        if (! self::isEncrypted($file)) {
            return $size;
        }
        $body = $size - strlen(self::MAGIC) - self::SALT_BYTES;
        $chunks = max(1, (int) ceil($body / (self::CHUNK_BYTES + self::CHUNK_OVERHEAD)));

        return $body - $chunks * self::CHUNK_OVERHEAD;
    }

    /**
     * A stored file as a download for the browser: decrypted on the way out.
     * A plain file goes as before (Response::file, which also answers ranges).
     *
     * @param  array<string, string>  $headers
     */
    public static function response(string $file, array $headers): HttpResponse
    {
        if (! self::isEncrypted($file)) {
            return Response::file($file, $headers);
        }

        return new StreamedResponse(function () use ($file) {
            foreach (self::chunks($file) as $part) {
                echo $part;
                flush();
            }
        }, 200, $headers + [
            'Content-Length' => (string) self::plainSize($file),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function aad(int $index, bool $final): string
    {
        return self::MAGIC.pack('N', $index).($final ? "\x01" : "\x00");
    }

    private static function fileKey(string $appKey, string $salt): string
    {
        return hash_hkdf('sha256', $appKey, 32, 'crms-file-encryption-v1', $salt);
    }

    /**
     * APP_KEY first (new files), then APP_PREVIOUS_KEYS, so files encrypted
     * before a key change can still be read.
     *
     * @return non-empty-list<string>
     */
    private static function keys(): array
    {
        $keys = array_filter([config('app.key'), ...(array) config('app.previous_keys', [])]);
        if ($keys === []) {
            throw new RuntimeException('APP_KEY is not set: stored files cannot be encrypted or read.');
        }

        return array_values(array_map(
            fn (string $key) => str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key,
            $keys,
        ));
    }

    /** Exactly $length bytes, or fewer only at the end of the file. */
    private static function read($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($handle)) {
            $part = fread($handle, $length - strlen($data));
            if ($part === false || $part === '') {
                break;
            }
            $data .= $part;
        }

        return $data;
    }
}
