<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\BirthRecord;
use App\Models\CivilRecord;
use App\Models\RecordField;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionStamp;
use App\Services\TwoFactor;
use App\Support\FileVault;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * The fixes from the security review of 1 December 2026: other browsers are
 * signed out when the password or the authenticator changes, no "remember me",
 * reliable audit entries, safe file encryption, codes that work once even when
 * sent twice at the same moment, and the authenticator's code (not the
 * password alone) to change the authenticator or the recovery codes.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function twoFactor(): TwoFactor
    {
        return app(TwoFactor::class);
    }

    /** Signs in the way a person does: password, then the authenticator code. */
    private function signIn(User $user, string $password = 'password'): void
    {
        $this->post(route('login.store'), ['username' => $user->username, 'password' => $password])
            ->assertRedirect(route('two-factor.challenge'));
        $this->post(route('two-factor.challenge.store'), ['code' => $this->twoFactor()->currentCode($user->two_factor_secret)])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * The next request as the server sees it: the account read again from the
     * database. (Inside one test the guard keeps the copy it loaded at sign-in.)
     */
    private function newRequest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    // ----------------------------------------------------- 1, 6: settings

    public function test_php_upload_progress_tracking_is_off_in_the_docker_image(): void
    {
        $ini = (string) file_get_contents(base_path('docker/app/php.ini'));

        $this->assertMatchesRegularExpression('/^session\.upload_progress\.enabled = Off$/m', $ini);
    }

    public function test_private_files_have_no_signed_storage_routes(): void
    {
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }

    // ------------------------------------------- 2: other browsers signed out

    public function test_a_password_changed_elsewhere_signs_this_browser_out(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);
        $this->get(route('dashboard'))->assertOk();

        // As if changed from another browser, recovered, or reset at the command line.
        $user->forceFill(['password' => 'Another-pass1'])->save();

        $this->newRequest()->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'You were signed out because your password or authenticator app was changed. Sign in again.');
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.session_ended')->exists());
    }

    public function test_an_authenticator_reset_elsewhere_signs_this_browser_out(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        $user->forgetTwoFactor();

        $this->newRequest()->get(route('records.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_reset_command_signs_every_browser_out(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        $this->artisan('crms:reset-password')->assertSuccessful();

        $this->newRequest()->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_browser_that_changes_the_password_stays_signed_in(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        $this->from(route('settings.edit'))->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'Another-pass1',
            'password_confirmation' => 'Another-pass1',
        ])->assertRedirect(route('settings.edit'))->assertSessionHas('success');

        $this->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_browser_that_sets_up_a_new_phone_stays_signed_in(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $codes = $user->generateRecoveryCodes();
        $this->signIn($user);

        // The phone is lost: a recovery code instead of the app's code.
        $this->post(route('settings.two-factor.reset'), [
            'two_factor_password' => 'password',
            'two_factor_code' => $codes[0],
        ])->assertRedirect(route('two-factor.setup'));
        $this->newRequest();

        // Still signed in: straight on to the setup, then into CRMS.
        $this->get(route('two-factor.setup'))->assertOk();
        $secret = Crypt::decryptString(session('two_factor_setup'));
        $this->post(route('two-factor.setup.store'), ['code' => $this->twoFactor()->currentCode($secret)])
            ->assertRedirect(route('settings.edit'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_a_sign_in_that_skipped_the_password_and_code_is_signed_out(): void
    {
        $user = User::factory()->create();

        // Signed in without SignIn::complete (a "remember me" cookie, or a
        // session from before this change): no stamp.
        Auth::guard('web')->setUser($user);

        $this->get(route('dashboard'))->assertRedirect(route('login'))->assertSessionHas('warning', 'Sign in again to continue.');
        $this->assertGuest();
    }

    public function test_a_page_asking_for_json_gets_401_when_signed_out(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);
        $user->forceFill(['password' => 'Another-pass1'])->save();

        $this->newRequest()->getJson(route('documents.ocr-status'))->assertUnauthorized();
    }

    // ------------------------------------------- idle and maximum sign-in length

    public function test_a_sign_in_left_unused_is_signed_out(): void
    {
        config(['crms.session.idle_minutes' => 30]);
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        $this->travel(29)->minutes();
        $this->get(route('dashboard'))->assertOk();

        // 29 minutes after that click: still in. 31: out.
        $this->travel(29)->minutes();
        $this->get(route('dashboard'))->assertOk();
        $this->travel(31)->minutes();
        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'You were signed out after 30 minutes without use. Sign in again.');
        $this->assertGuest();
        $this->assertStringContainsString('without use', AuditLog::where('action', 'auth.session_ended')->sole()->description);
    }

    public function test_background_checks_do_not_keep_a_sign_in_alive(): void
    {
        config(['crms.session.idle_minutes' => 30]);
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        // The OCR page asks for the service's status all the time, all night.
        foreach (range(1, 2) as $ignored) {
            $this->travel(10)->minutes();
            $this->withHeader('X-CRMS-Background', '1')->getJson(route('ocr.engine.status'))->assertOk();
        }

        // 35 minutes since anyone used it: those checks did not count, so this one is signed out.
        $this->travel(15)->minutes();
        $this->withHeader('X-CRMS-Background', '1')->getJson(route('ocr.engine.status'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_a_sign_in_ends_after_the_maximum_length_however_busy(): void
    {
        config(['crms.session.idle_minutes' => 30, 'crms.session.max_hours' => 12]);
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);

        foreach (range(1, 48) as $ignored) {
            $this->travel(15)->minutes();
            $this->get(route('dashboard'))->assertOk();
        }

        $this->travel(15)->minutes();
        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'You were signed out 12 hours after signing in. Sign in again.');
    }

    public function test_the_page_tells_the_browser_when_to_sign_out(): void
    {
        config(['crms.session.idle_minutes' => 25]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<meta name="crms-idle-minutes" content="25">', false)
            ->assertSee('<meta name="crms-logout-url" content="'.route('logout').'">', false)
            ->assertDontSee('crms-signed-out');

        $this->post(route('logout'));
        $this->get(route('login'))->assertOk()->assertSee('<meta name="crms-signed-out" content="1">', false);
    }

    public function test_the_browser_signing_itself_out_is_logged_and_explained(): void
    {
        config(['crms.session.idle_minutes' => 30]);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('logout'), ['reason' => 'idle'])->assertNoContent();
        $this->assertGuest();
        $this->assertStringContainsString('after 30 minutes without use', AuditLog::where('action', 'auth.logout')->sole()->description);

        $this->get(route('login', ['signed_out' => 'idle']))->assertOk()->assertSee('You were signed out after 30 minutes without use.');
    }

    // --------------------------------------- the browser keeps nothing of a page

    public function test_pages_are_never_kept_by_the_browser(): void
    {
        $user = User::factory()->create();

        $page = $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($this->get(route('settings.edit'))->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($this->get(route('records.index'))->headers->hasCacheControlDirective('no-store'));
    }

    public function test_signing_out_clears_what_the_browser_kept(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('logout'))
            ->assertRedirect(route('login'))
            ->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_an_automatic_sign_out_clears_what_the_browser_kept_too(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->signIn($user);
        $user->forceFill(['password' => 'Another-pass1'])->save();

        $this->newRequest()->get(route('dashboard'))->assertHeader('Clear-Site-Data', '"cache"');
    }

    // ------------------------------------------------- what the session holds

    public function test_passwords_and_codes_typed_into_a_form_are_not_kept_after_an_error(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.two-factor.reset'), ['two_factor_password' => 'my-real-password', 'two_factor_code' => '123456'])
            ->assertSessionHasErrors('two_factor_password');
        $this->assertNull(session()->getOldInput('two_factor_password'));
        $this->assertNull(session()->getOldInput('two_factor_code'));

        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.recovery-codes.generate'), ['recovery_password' => 'my-real-password', 'recovery_app_code' => '123456'])
            ->assertSessionHasErrors('recovery_password');
        $this->assertNull(session()->getOldInput('recovery_password'));
        $this->assertNull(session()->getOldInput('recovery_app_code'));

        $this->post(route('logout'));
        $this->from(route('password.recover'))
            ->post(route('password.recover.store'), ['username' => $user->username, 'code' => 'ABCDE-12345'])
            ->assertSessionHasErrors('code');
        $this->assertNull(session()->getOldInput('code'));
        $this->assertSame($user->username, session()->getOldInput('username'));
    }

    public function test_signing_in_gives_a_new_form_token(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        $this->get(route('login'));
        $before = session()->token();

        $this->signIn($user);

        $this->assertNotSame($before, session()->token());
    }

    public function test_the_stamp_holds_no_password_hash_or_key(): void
    {
        $user = User::factory()->create();
        $stamp = SessionStamp::for($user);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stamp);
        $this->assertStringNotContainsString((string) $user->getAttributes()['password'], $stamp);
    }

    // ------------------------------------------------------- 3: remember me

    public function test_there_is_no_remember_me_and_no_remember_cookie(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        $this->get(route('login'))->assertOk()->assertDontSee('Remember me')->assertDontSee('name="remember"', false);

        // Sent anyway: ignored.
        $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password', 'remember' => '1']);
        $response = $this->post(route('two-factor.challenge.store'), ['code' => $this->twoFactor()->currentCode($user->two_factor_secret)]);

        $response->assertRedirect(route('dashboard'));
        $response->assertCookieMissing(Auth::guard('web')->getRecallerName());
    }

    // ------------------------------------------------------------ 4: audit

    public function test_a_username_that_is_not_utf8_is_still_logged_as_a_failed_sign_in(): void
    {
        User::factory()->create();

        $this->post(route('login.store'), ['username' => "ad\xFFmin\x00\u{202E}", 'password' => 'wrong'])
            ->assertSessionHasErrors('password');

        $entry = AuditLog::where('action', 'auth.login_failed')->sole();
        $this->assertTrue(mb_check_encoding($entry->description, 'UTF-8'));
        $this->assertStringNotContainsString("\x00", $entry->description);
        $this->assertStringNotContainsString("\u{202E}", $entry->description);
        $this->assertStringContainsString('ad', $entry->description);
    }

    public function test_a_long_broken_user_agent_is_cut_to_whole_characters(): void
    {
        $user = User::factory()->create();

        // 999 bytes, then a 3-byte character that a byte cut at 1000 would split, then a stray byte.
        $agent = str_repeat('a', 999)."\u{20AC}\xC3";
        $this->actingAs($user)->withHeader('User-Agent', $agent)->post(route('logout'));

        $stored = (string) AuditLog::where('action', 'auth.logout')->sole()->user_agent;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertLessThanOrEqual(1000, strlen($stored));
        $this->assertSame(str_repeat('a', 999), $stored);
    }

    public function test_a_record_edit_is_undone_when_its_audit_entry_cannot_be_written(): void
    {
        $user = User::factory()->create();
        $record = CivilRecord::factory()->ofType(DocumentType::Birth)->submitted($user)->create(['created_by' => $user->getKey()]);
        $field = RecordField::factory()->for($record, 'record')->create([
            'page_no' => 1, 'name' => 'Name · row 1', 'ocr_text' => 'Ana', 'verified_value' => 'Ana',
            'person_group' => 1, 'person_field_order' => 0, 'sort_order' => 0,
        ]);

        // The audit log refuses the entry (a full disk, a broken database link).
        $this->app->instance(AuditLogger::class, new class extends AuditLogger
        {
            public function log(string $action, ?Model $subject = null, ?array $old = null, ?array $new = null, ?string $description = null, ?User $actor = null): AuditLog
            {
                if ($action === 'record.edited') {
                    throw new RuntimeException('The audit log could not be written.');
                }

                return parent::log($action, $subject, $old, $new, $description, $actor);
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user)->patchJson(route('records.review.update', $record), [
                'changes' => [['id' => $field->getKey(), 'value' => 'Changed without a trace']],
            ]);
            $this->fail('The save went through without its audit entry.');
        } catch (RuntimeException $e) {
            $this->assertSame('The audit log could not be written.', $e->getMessage());
        }

        $this->assertSame('Ana', $field->fresh()->verified_value);
    }

    // ------------------------------------------------- 5: file encryption

    public function test_a_file_open_elsewhere_is_never_lost_while_encrypting(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'vault');
        $plain = random_bytes(5000);
        file_put_contents($file, $plain);

        // Held open, as by a viewer or an antivirus scan: on Windows the
        // encrypted copy cannot take its place.
        $handle = fopen($file, 'rb');
        try {
            FileVault::encryptFile($file);
            $replaced = true;
        } catch (RuntimeException) {
            $replaced = false;
        } finally {
            fclose($handle);
        }

        // Either way, the file is all there, and no copy is left beside it.
        $this->assertFileExists($file);
        $this->assertSame($plain, FileVault::contents($file));
        $this->assertSame($replaced, FileVault::isEncrypted($file));
        $this->assertSame([], glob($file.'.*'.FileVault::TEMPORARY_SUFFIX) ?: []);
        unlink($file);
    }

    public function test_the_command_puts_back_a_file_whose_only_copy_is_its_encrypted_one(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $old = now()->subHours(2)->getTimestamp();

        // An older CRMS deleted the original first and stopped before the
        // copy took its place: the copy is all that is left.
        $disk->put('scans/lost.pdf', 'the only scan of this page');
        FileVault::encryptFile($disk->path('scans/lost.pdf'));
        rename($disk->path('scans/lost.pdf'), $disk->path('scans/lost.pdf.encrypting'));
        touch($disk->path('scans/lost.pdf.encrypting'), $old);

        // A copy left beside a file that is still there: only that one goes.
        $disk->put('scans/kept.pdf', 'still here');
        $disk->put('scans/kept.pdf.0a1b2c3d.encrypting', 'half written');
        touch($disk->path('scans/kept.pdf.0a1b2c3d.encrypting'), $old);

        // One still being written by a record save: left alone.
        $disk->put('records/1/page.png.ffffffff.encrypting', 'in the writing');

        $this->artisan('crms:encrypt-files')->expectsOutputToContain('1 put back from an encrypted copy')->assertSuccessful();

        $this->assertSame('the only scan of this page', FileVault::contents($disk->path('scans/lost.pdf')));
        $this->assertFalse($disk->exists('scans/lost.pdf.encrypting'));
        $this->assertFalse($disk->exists('scans/kept.pdf.0a1b2c3d.encrypting'));
        $this->assertSame('still here', FileVault::contents($disk->path('scans/kept.pdf')));
        $this->assertTrue($disk->exists('records/1/page.png.ffffffff.encrypting'));
    }

    public function test_the_command_never_deletes_a_broken_only_copy(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');

        $disk->put('scans/gone.pdf.encrypting', FileVault::MAGIC.'not a whole file');
        touch($disk->path('scans/gone.pdf.encrypting'), now()->subHours(2)->getTimestamp());

        $this->artisan('crms:encrypt-files')->expectsOutputToContain('restore the file from a backup')->assertFailed();

        $this->assertTrue($disk->exists('scans/gone.pdf.encrypting'));
    }

    public function test_the_scheduled_jobs_never_run_twice_at_once(): void
    {
        $events = collect(app(Schedule::class)->events());

        foreach (['documents:prune-pages', 'crms:encrypt-files'] as $command) {
            $event = $events->first(fn ($event) => str_contains((string) $event->command, $command));
            $this->assertNotNull($event, $command);
            $this->assertTrue($event->withoutOverlapping, $command);
        }
    }

    // ------------------------------------------- 7: codes work once, counted first

    public function test_a_recovery_code_works_once_even_from_two_copies_of_the_account(): void
    {
        $user = User::factory()->create();
        $codes = $user->generateRecoveryCodes();

        // Two requests that each loaded the account before either used a code.
        $first = User::findOrFail($user->getKey());
        $second = User::findOrFail($user->getKey());

        $this->assertTrue($first->useRecoveryCode($codes[0]));
        $this->assertFalse($second->useRecoveryCode($codes[0]));

        // Using another code from the stale copy does not bring the first one back.
        $this->assertTrue($second->useRecoveryCode($codes[1]));
        $this->assertSame(8, $user->refresh()->recoveryCodesLeft());
        $this->assertNull($user->matchRecoveryCode($codes[0]));
    }

    public function test_an_authenticator_code_works_once_even_from_two_copies_of_the_account(): void
    {
        $user = User::factory()->create();
        $step = $this->twoFactor()->verify($user->two_factor_secret, $this->twoFactor()->currentCode($user->two_factor_secret));

        $first = User::findOrFail($user->getKey());
        $second = User::findOrFail($user->getKey());

        $this->assertTrue($first->useTwoFactorStep($step));
        $this->assertFalse($second->useTwoFactorStep($step));
        $this->assertSame($step, $user->refresh()->two_factor_last_step);
    }

    public function test_forgot_password_counts_a_try_before_checking_it(): void
    {
        $user = User::factory()->create();
        $codes = $user->generateRecoveryCodes();
        $key = 'password-recovery|'.$user->username;

        foreach (range(1, 5) as $ignored) {
            $this->post(route('password.recover.store'), ['username' => $user->username, 'code' => 'ABCDE-12345']);
        }
        // The right code now waits too.
        $this->post(route('password.recover.store'), ['username' => $user->username, 'code' => $codes[0]])
            ->assertSessionHasErrors(['code']);
        $this->assertStringContainsString('Too many tries', session('errors')->first('code'));
        $this->assertSame(10, $user->refresh()->recoveryCodesLeft());
        $this->assertGreaterThan(5, RateLimiter::attempts($key));
    }

    // ------------------------------------------------ 8: the reset command

    public function test_the_reset_command_clears_the_recovery_codes(): void
    {
        $user = User::factory()->create();
        $codes = $user->generateRecoveryCodes();

        $this->artisan('crms:reset-password')
            ->expectsOutputToContain('Your old recovery codes no longer work')
            ->assertSuccessful();

        $user->refresh();
        $this->assertSame(0, $user->recoveryCodesLeft());
        $this->assertNull($user->recovery_codes_generated_at);
        $this->assertStringContainsString('the recovery codes were cleared', AuditLog::where('action', 'user.password_reset')->sole()->description);

        // So an old code cannot replace the password while no authenticator is set up.
        $this->post(route('password.recover.store'), ['username' => $user->username, 'code' => $codes[0]])
            ->assertSessionHasErrors('code');
    }

    // --------------------------------------------- 9: username needs the password

    public function test_changing_the_username_needs_the_current_password(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa', 'password' => 'password']);

        $this->actingAs($user)->from(route('settings.edit'))
            ->put(route('settings.profile.update'), ['name' => 'Rosa', 'username' => 'taken.over'])
            ->assertSessionHasErrors('current_password');
        $this->actingAs($user)->from(route('settings.edit'))
            ->put(route('settings.profile.update'), ['current_password' => 'wrong', 'name' => 'Rosa', 'username' => 'taken.over'])
            ->assertSessionHasErrors('current_password');

        $user->refresh();
        $this->assertSame('rosa', $user->username);
        $this->assertNull($user->details_locked_at);
    }

    // ------------------------------------------------- 10: CSV quote escape

    public function test_a_backslash_before_a_quote_cannot_split_a_book_cell(): void
    {
        $user = User::factory()->create();
        $sneaky = 'X\\",=1+1,\\"';
        BirthRecord::create(['book_no' => '7', 'page_no' => '1', 'reg_no' => '1', 'name' => $sneaky]);

        $csv = $this->actingAs($user)
            ->get(route('records.books.download', ['type' => 'birth', 'book_no' => '7']))
            ->assertOk()
            ->streamedContent();

        // Read as Excel reads it: a doubled quote is a quote, a backslash is a backslash.
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), preg_split('/\R/', trim(ltrim($csv, "\xEF\xBB\xBF"))));
        $header = $rows[0];
        $this->assertCount(count($header), $rows[1]);
        $cell = $rows[1][array_search('name', $header, true)];
        $this->assertSame(mb_strtoupper($sneaky), $cell);
        $this->assertNotContains('=1+1', $rows[1]);
    }

    // ------------------------------------- 11: the authenticator's code in settings

    public function test_a_wrong_code_does_not_reset_the_authenticator(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $right = $this->twoFactor()->currentCode($user->two_factor_secret);

        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.two-factor.reset'), ['two_factor_password' => 'password', 'two_factor_code' => $right === '000000' ? '000001' : '000000'])
            ->assertSessionHasErrors('two_factor_code');

        $this->assertTrue($user->refresh()->hasTwoFactor());
        $this->assertTrue(AuditLog::where('action', 'auth.two_factor_check_failed')->exists());
    }

    public function test_a_lost_phone_resets_the_authenticator_with_a_recovery_code_which_is_used_up(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $codes = $user->generateRecoveryCodes();

        $this->actingAs($user)
            ->post(route('settings.two-factor.reset'), ['two_factor_password' => 'password', 'two_factor_code' => $codes[3]])
            ->assertRedirect(route('two-factor.setup'));

        $user->refresh();
        $this->assertFalse($user->hasTwoFactor());
        $this->assertSame(9, $user->recoveryCodesLeft());
        $this->assertStringContainsString('Confirmed with a recovery code', AuditLog::where('action', 'user.two_factor_reset')->sole()->description);
    }

    public function test_a_wrong_password_never_uses_up_a_recovery_code(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $codes = $user->generateRecoveryCodes();

        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.two-factor.reset'), ['two_factor_password' => 'wrong', 'two_factor_code' => $codes[0]])
            ->assertSessionHasErrors('two_factor_password');

        $this->assertSame(10, $user->refresh()->recoveryCodesLeft());
        $this->assertNotNull($user->matchRecoveryCode($codes[0]));
    }

    public function test_new_recovery_codes_need_the_apps_code_not_a_recovery_code(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $codes = $user->generateRecoveryCodes();

        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.recovery-codes.generate'), ['recovery_password' => 'password'])
            ->assertSessionHasErrors('recovery_app_code');
        $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.recovery-codes.generate'), ['recovery_password' => 'password', 'recovery_app_code' => $codes[0]])
            ->assertSessionHasErrors('recovery_app_code');

        $this->assertNotNull($user->refresh()->matchRecoveryCode($codes[0]));
    }

    public function test_an_apps_code_works_once_in_settings_too(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $code = $this->twoFactor()->currentCode($user->two_factor_secret);
        $make = fn () => $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.recovery-codes.generate'), ['recovery_password' => 'password', 'recovery_app_code' => $code]);

        $make()->assertSessionHasNoErrors()->assertSessionHas('recovery_codes');
        $made = $user->refresh()->recovery_codes;

        $make()->assertSessionHasErrors('recovery_app_code');
        $this->assertSame($made, $user->refresh()->recovery_codes);
    }

    public function test_guessing_the_apps_code_in_settings_is_paused_after_five(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $right = $this->twoFactor()->currentCode($user->two_factor_secret);
        $wrong = $right === '000000' ? '000001' : '000000';
        $try = fn (string $code) => $this->actingAs($user)->from(route('settings.edit'))
            ->post(route('settings.recovery-codes.generate'), ['recovery_password' => 'password', 'recovery_app_code' => $code]);

        foreach (range(1, 5) as $ignored) {
            $try($wrong)->assertSessionHasErrors('recovery_app_code');
        }

        $try($right)->assertSessionHasErrors(['recovery_app_code' => 'Too many wrong codes. Try again in 15 minutes.']);
        $this->assertSame(0, $user->refresh()->recoveryCodesLeft());
    }

    public function test_settings_ask_for_the_apps_code(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('settings.edit'))
            ->assertOk()
            ->assertSee('name="two_factor_code"', false)
            ->assertSee('name="recovery_app_code"', false);
    }
}
