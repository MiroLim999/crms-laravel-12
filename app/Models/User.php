<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'username',
        'password',
        'must_change_password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'recovery_codes',
        'two_factor_secret',
    ];

    /**
     * What a username may be: 3 to 30 letters, digits, dots, dashes and
     * underscores. Stored in lower case; signing in ignores case.
     *
     * @return array<int, mixed>
     */
    public static function usernameRules(): array
    {
        return ['required', 'string', 'min:3', 'max:30', 'regex:/^[A-Za-z0-9._-]+$/'];
    }

    /** @var array<string, string> */
    public const USERNAME_MESSAGES = [
        'username.required' => 'Enter a username.',
        'username.min' => 'A username is at least 3 characters.',
        'username.max' => 'A username is at most 30 characters.',
        'username.regex' => 'Use only letters, digits, dots (.), dashes (-) and underscores (_), with no spaces.',
    ];

    public static function normalizeUsername(?string $username): string
    {
        return mb_strtolower(trim((string) $username));
    }

    /** How many recovery codes are made at a time. */
    public const RECOVERY_CODE_COUNT = 10;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'recovery_codes' => 'array',
            'recovery_codes_generated_at' => 'datetime',
            // Encrypted with APP_KEY: a copy of the database alone cannot make codes.
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
            // Password set with a recovery code: the next sign-in needs the app's code.
            'password_recovered_at' => 'datetime',
            // Name and username changed once from settings: locked since then (null: still editable).
            'details_locked_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    // ---------------------------------------------------------------- relations

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    // -------------------------------------------------------- two-factor sign-in
    //
    // Required: an account without a confirmed authenticator is sent to set one
    // up before anything else (EnsureTwoFactorIsEnabled).

    /** Whether an authenticator app is set up and confirmed. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    /**
     * Whether the code step takes only the authenticator app's code: the
     * password was set with a recovery code, and the app has not been used
     * since. A recovery code must not replace both the password and the phone.
     */
    public function needsAppCode(): bool
    {
        return $this->password_recovered_at !== null;
    }

    /** Forget the authenticator: the account must set one up again at its next page. */
    public function forgetTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
            'password_recovered_at' => null,
        ])->save();
    }

    // ----------------------------------------------------------- recovery codes
    //
    // Ten one-time codes for "Forgot password?": 10 characters from a 32-letter
    // alphabet with no look-alikes (Crockford base32: no I, L, O or U), about
    // 50 bits each, so guessing one is hopeless even without the rate limit.
    // Only a keyed hash of each unused one is stored; a code is crossed off when
    // it is used, and making a new set replaces every old one.
    //
    // Sets made before this were 6 digits. Those still work until a new set
    // replaces them (stored without the "v2$" mark), and Account Settings asks
    // for a new set while any are left.

    /** The letters a code is made of. */
    private const RECOVERY_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const RECOVERY_CODE_LENGTH = 10;

    /** Marks the stored hash of a 10-character code (old 6-digit ones have none). */
    private const RECOVERY_HASH_V2 = 'v2$';

    /**
     * A new set of codes, replacing the old ones. Returned in plain text once:
     * they cannot be shown again.
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];
        $last = strlen(self::RECOVERY_ALPHABET) - 1;
        while (count($codes) < self::RECOVERY_CODE_COUNT) {
            $code = '';
            for ($i = 0; $i < self::RECOVERY_CODE_LENGTH; $i++) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, $last)];
            }
            $codes[$code] = true;
        }
        $codes = array_map('strval', array_keys($codes));

        $this->forceFill([
            'recovery_codes' => array_map(fn (string $code) => self::hashRecoveryCode($code), $codes),
            'recovery_codes_generated_at' => now(),
        ])->save();

        return $codes;
    }

    /** Cross off `code` if it is one of the unused codes; false when it is not. */
    public function useRecoveryCode(string $code): bool
    {
        $hash = self::hashRecoveryCode($code);

        return $hash !== null && $this->useRecoveryCodeHash($hash);
    }

    /**
     * The stored form of `code` when it is one of the unused codes, without
     * crossing it off (null when it is not). "Forgot password?" checks the
     * code first and crosses it off once the new password is saved.
     */
    public function matchRecoveryCode(string $code): ?string
    {
        $hash = self::hashRecoveryCode($code);

        return $hash !== null && $this->recoveryCodeIndex($hash) !== null ? $hash : null;
    }

    /** Whether the code stored as `hash` (from matchRecoveryCode) is still unused. */
    public function hasRecoveryCodeHash(string $hash): bool
    {
        return $this->recoveryCodeIndex($hash) !== null;
    }

    /**
     * Cross off the code stored as `hash` (from matchRecoveryCode); false when it
     * is no longer unused.
     *
     * The codes are read again under a row lock, so two requests using codes at
     * the same moment take turns: a code works only once, and crossing off one
     * code never brings back another that was used meanwhile.
     */
    public function useRecoveryCodeHash(string $hash): bool
    {
        return DB::transaction(function () use ($hash): bool {
            $fresh = static::query()->whereKey($this->getKey())->lockForUpdate()->first();
            $left = $fresh?->recovery_codes ?? [];
            $index = self::indexOfRecoveryCode($left, $hash);

            if ($fresh !== null && $index !== null) {
                unset($left[$index]);
                $left = array_values($left);
                $fresh->forceFill(['recovery_codes' => $left])->save();
            }

            // This copy now holds the codes as they are stored.
            $this->forceFill(['recovery_codes' => $left])->syncOriginalAttribute('recovery_codes');

            return $fresh !== null && $index !== null;
        });
    }

    /** Throw away every recovery code (none work any more). */
    public function forgetRecoveryCodes(): void
    {
        $this->forceFill([
            'recovery_codes' => null,
            'recovery_codes_generated_at' => null,
        ])->save();
    }

    /**
     * Record that the authenticator code of time step `step` was used, with any
     * other changes in `also`; false when that step (or a later one) was used
     * already. One conditional update, so of two requests with the same code at
     * the same moment only one succeeds.
     *
     * @param  array<string, mixed>  $also
     */
    public function useTwoFactorStep(int $step, array $also = []): bool
    {
        $changes = ['two_factor_last_step' => $step, ...$also];

        $updated = static::query()
            ->whereKey($this->getKey())
            ->where(fn ($query) => $query->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update($changes);

        if ($updated === 0) {
            return false;
        }

        $this->forceFill($changes)->syncOriginal();

        return true;
    }

    private function recoveryCodeIndex(string $hash): ?int
    {
        return self::indexOfRecoveryCode($this->recovery_codes ?? [], $hash);
    }

    /** @param  array<int, mixed>  $codes */
    private static function indexOfRecoveryCode(array $codes, string $hash): ?int
    {
        foreach ($codes as $index => $stored) {
            if (is_string($stored) && hash_equals($stored, $hash)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The stored form of `code`, or null when it is not a code's shape.
     *
     * Read the way it may be typed: any case, with spaces or dashes between the
     * groups, and O for 0 or I/L for 1. Six digits is an old-style code.
     */
    private static function hashRecoveryCode(string $code): ?string
    {
        $code = self::normalizeRecoveryCode($code);

        if (preg_match('/^\d{6}$/', $code) === 1) {
            return self::recoveryCodeHash($code);
        }

        return strlen($code) === self::RECOVERY_CODE_LENGTH
            && strspn($code, self::RECOVERY_ALPHABET) === self::RECOVERY_CODE_LENGTH
            ? self::RECOVERY_HASH_V2.self::recoveryCodeHash($code)
            : null;
    }

    /** `code` as stored: upper case, letters and digits only, look-alikes mapped. */
    public static function normalizeRecoveryCode(string $code): string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $code) ?? '');

        return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /** Whether `code` (as typed) has the shape of a recovery code, old or new. */
    public static function looksLikeRecoveryCode(string $code): bool
    {
        return self::hashRecoveryCode($code) !== null;
    }

    /** Whether any unused code is an old 6-digit one, which a new set should replace. */
    public function hasOldRecoveryCodes(): bool
    {
        foreach ($this->recovery_codes ?? [] as $stored) {
            if (is_string($stored) && ! str_starts_with($stored, self::RECOVERY_HASH_V2)) {
                return true;
            }
        }

        return false;
    }

    /** How many unused codes are left. */
    public function recoveryCodesLeft(): int
    {
        return count($this->recovery_codes ?? []);
    }

    private static function recoveryCodeHash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    // ------------------------------------------------------------------ helpers

    public function initials(): string
    {
        return collect(preg_split('/\s+/', trim($this->name)))
            ->filter()
            ->take(2)
            ->map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)))
            ->implode('');
    }
}
