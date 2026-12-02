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

    /** The end of an encrypted copy's name while it is written beside its file. */
    public const TEMPORARY_SUFFIX = '.encrypting';

    /** How often taking the original's place is tried before giving up (the file left as it is). */
    private const REPLACE_TRIES = 5;

    /**
     * Encrypt a file in place. The encrypted copy is written beside it, checked
     * (every byte written, and it reads back to the whole file), and only then
     * takes its place in one step. The original is never deleted first: if
     * anything goes wrong (a full disk, the file open in another program), it
     * is left exactly as it was and an exception says why.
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
        // A name of its own, so two runs at once (a record being saved, the
        // daily job) never write into the same copy.
        $temporary = $file.'.'.bin2hex(random_bytes(4)).self::TEMPORARY_SUFFIX;

        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot encrypt {$file}: it cannot be read.");
        }
        $out = @fopen($temporary, 'xb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Cannot encrypt {$file}: its encrypted copy cannot be written beside it.");
        }

        $plainBytes = 0;
        $written = 0;
        try {
            $written += self::write($out, self::MAGIC.$salt, $temporary);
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
                $written += self::write($out, $nonce.pack('N', strlen($cipher)).$cipher.$tag, $temporary);
                $plainBytes += strlen($chunk);
                $chunk = $next;
                $index++;
            } while (! $final);

            if (! fflush($out)) {
                throw new RuntimeException("Cannot write {$temporary} (is the disk full?).");
            }
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($temporary);
            throw $e;
        }
        fclose($in);
        $closed = fclose($out);

        // Checked before it replaces anything: complete, and it reads back to
        // the very length of the original.
        clearstatcache(true, $temporary);
        if (! $closed || filesize($temporary) !== $written || ! self::isIntact($temporary) || self::plainSize($temporary) !== $plainBytes) {
            @unlink($temporary);
            throw new RuntimeException("Cannot encrypt {$file}: its encrypted copy did not read back (is the disk full?). It was left as it was.");
        }

        // rename() replaces the file it is given in one step, on Windows too. It
        // fails while another program holds the original open: then wait and
        // try again, and in the end give up and keep the original.
        for ($try = 1; ! @rename($temporary, $file); $try++) {
            if ($try >= self::REPLACE_TRIES) {
                @unlink($temporary);
                throw new RuntimeException("Cannot replace {$file} with its encrypted copy (is it open in another program?). It was left as it was.");
            }
            usleep(200_000 * $try);
        }

        return true;
    }

    /**
     * Whether `file` is a whole encrypted file this APP_KEY (or a previous one)
     * reads to the end: no chunk changed, missing or cut short.
     */
    public static function isIntact(string $file): bool
    {
        if (! self::isEncrypted($file)) {
            return false;
        }

        try {
            foreach (self::chunks($file) as $ignored) {
                // Each chunk is authenticated as it is read.
            }
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /**
     * Write all of `data`, or throw: a short write (a full disk) must never
     * pass for a finished copy.
     *
     * @param  resource  $handle
     */
    private static function write($handle, string $data, string $file): int
    {
        $length = strlen($data);
        $done = 0;
        while ($done < $length) {
            $wrote = fwrite($handle, $done === 0 ? $data : substr($data, $done));
            if ($wrote === false || $wrote === 0) {
                throw new RuntimeException("Cannot write {$file} (is the disk full?).");
            }
            $done += $wrote;
        }

        return $length;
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
