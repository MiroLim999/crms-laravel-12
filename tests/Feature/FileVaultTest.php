<?php

namespace Tests\Feature;

use App\Support\FileVault;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Saved records' files are encrypted on disk (App\Support\FileVault).
 */
class FileVaultTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vault');
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_files_come_back_exactly_as_they_were(): void
    {
        foreach (['empty' => '', 'small' => 'scan bytes', 'two chunks and a bit' => random_bytes(2 * 1048576 + 777), 'exactly one chunk' => random_bytes(1048576)] as $label => $plain) {
            $file = $this->file($plain);

            $this->assertTrue(FileVault::encryptFile($file), $label);
            $this->assertTrue(FileVault::isEncrypted($file), $label);
            if ($plain !== '') {
                $this->assertStringNotContainsString(substr($plain, 0, 64), (string) file_get_contents($file), $label);
            }
            $this->assertSame(strlen($plain), FileVault::plainSize($file), $label);
            $this->assertSame($plain, FileVault::contents($file), $label);

            // Encrypting again leaves it as it is.
            $this->assertFalse(FileVault::encryptFile($file), $label);
            $this->assertSame($plain, FileVault::contents($file), $label);
            unlink($file);
        }
    }

    public function test_a_changed_file_is_refused(): void
    {
        $file = $this->file(random_bytes(5000));
        FileVault::encryptFile($file);

        $bytes = file_get_contents($file);
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents($file, $bytes);

        $this->expectException(RuntimeException::class);
        FileVault::contents($file);
    }

    public function test_a_file_cut_short_is_refused(): void
    {
        $file = $this->file(random_bytes(2 * 1048576 + 10));
        FileVault::encryptFile($file);

        // Drop the last chunk whole: what is left still decrypts chunk by chunk,
        // but the last chunk left was not written as the last one.
        $bytes = file_get_contents($file);
        file_put_contents($file, substr($bytes, 0, 8 + 16 + 2 * (12 + 4 + 1048576 + 16)));

        $this->expectException(RuntimeException::class);
        FileVault::contents($file);
    }

    public function test_another_app_key_cannot_read_it_but_a_previous_key_can(): void
    {
        $file = $this->file('a civil registry page');
        FileVault::encryptFile($file);
        $original = config('app.key');

        config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'))]);
        try {
            FileVault::contents($file);
            $this->fail('Read with the wrong key.');
        } catch (RuntimeException) {
        }

        // After a key change, APP_PREVIOUS_KEYS keeps the old files readable.
        config(['app.previous_keys' => [$original]]);
        $this->assertSame('a civil registry page', FileVault::contents($file));
    }

    public function test_plain_files_are_still_read(): void
    {
        $file = $this->file('saved before encryption');

        $this->assertFalse(FileVault::isEncrypted($file));
        $this->assertSame('saved before encryption', FileVault::contents($file));
        $this->assertSame(23, FileVault::plainSize($file));
    }

    public function test_the_browser_gets_the_plain_file(): void
    {
        $plain = random_bytes(1048576 + 5);
        $file = $this->file($plain);
        FileVault::encryptFile($file);

        $response = FileVault::response($file, ['Content-Type' => 'image/png']);
        ob_start();
        $response->sendContent();
        $sent = ob_get_clean();

        $this->assertSame($plain, $sent);
        $this->assertSame((string) strlen($plain), $response->headers->get('Content-Length'));
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }

    public function test_the_command_encrypts_what_is_left_plain(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('scans/a.pdf', 'old scan');
        $disk->put('records/1/crops/001.png', 'old crop');
        $disk->put('documents/1/page.png', 'work in progress');

        $this->artisan('crms:encrypt-files')->expectsOutputToContain('Encrypted 2 file(s)')->assertSuccessful();

        $this->assertTrue(FileVault::isEncrypted($disk->path('scans/a.pdf')));
        $this->assertTrue(FileVault::isEncrypted($disk->path('records/1/crops/001.png')));
        $this->assertSame('old crop', FileVault::contents($disk->path('records/1/crops/001.png')));
        // A scan still being worked on stays plain: Kraken and TrOCR read it.
        $this->assertFalse(FileVault::isEncrypted($disk->path('documents/1/page.png')));

        $this->artisan('crms:encrypt-files')->expectsOutputToContain('Encrypted 0 file(s); 2 already encrypted')->assertSuccessful();
    }
}
