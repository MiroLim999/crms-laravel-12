<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;

/**
 * Single entry point for writing audit entries.
 *
 * Every state change on a record, layout, account, or OCR model goes
 * through here. Do not write AuditLog rows directly - routing through this class
 * is what keeps actor and request metadata consistent.
 */
class AuditLogger
{
    /**
     * Record an action.
     *
     * @param  string  $action  Dotted verb, e.g. 'user.created', 'record.submitted'.
     * @param  Model|null  $subject  The thing acted upon.
     * @param  array<string, mixed>|null  $old  Values before the change.
     * @param  array<string, mixed>|null  $new  Values after the change.
     */
    public function log(
        string $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        ?string $description = null,
        ?User $actor = null,
    ): AuditLog {
        if ($actor === null) {
            $authenticated = Auth::user();
            $actor = $authenticated instanceof User ? $authenticated : null;
        }

        // Every text is made safe to store first. Much of it was typed by someone
        // (a username at sign-in, a register value) or sent by a browser (its
        // User-Agent): bytes that are not UTF-8 would make MySQL refuse the row,
        // and the action would then go unrecorded.
        return AuditLog::create([
            'user_id' => $actor?->getKey(),
            'actor_name' => self::text($actor?->name, maxBytes: 255 * 4, maxChars: 255),
            'action' => $action,
            'auditable_type' => $subject ? $subject::class : null,
            'auditable_id' => $subject?->getKey(),
            'description' => self::text($description, maxBytes: self::TEXT_COLUMN_BYTES),
            'old_values' => self::values($this->redact($old)),
            'new_values' => self::values($this->redact($new)),
            'ip_address' => Request::ip(),
            'user_agent' => self::text(Request::userAgent(), maxBytes: 1000),
        ]);
    }

    /** What a MySQL TEXT column holds. */
    private const TEXT_COLUMN_BYTES = 65535;

    /**
     * `value` as stored: valid UTF-8 (anything else becomes "?"), without
     * control or direction-changing characters (which could make an entry look
     * like something it is not; tab and newline stay), cut at a whole character.
     */
    private static function text(?string $value, int $maxBytes = PHP_INT_MAX, ?int $maxChars = null): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $value) ?? '';
        if ($maxChars !== null) {
            $value = mb_substr($value, 0, $maxChars, 'UTF-8');
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8');
    }

    /**
     * Old or new values with every key and text made safe as text() does (not
     * shortened: they are the record of what changed).
     *
     * @param  array<array-key, mixed>|null  $values
     * @return array<array-key, mixed>|null
     */
    private static function values(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $clean = [];
        foreach ($values as $key => $value) {
            $key = is_string($key) ? (string) self::text($key) : $key;
            $clean[$key] = match (true) {
                is_array($value) => self::values($value),
                is_string($value) => self::text($value),
                default => $value,
            };
        }

        return $clean;
    }

    /**
     * Persist a pending change and log the diff.
     *
     * Call this with the model still dirty - Eloquent re-syncs originals during
     * save(), so the before values are unrecoverable afterwards. Saving and
     * logging happen in one transaction so the trail cannot drift from the data.
     *
     * @param  Model  $subject  A model with unsaved changes.
     */
    public function saveAndLog(
        string $action,
        Model $subject,
        ?string $description = null,
        ?User $actor = null,
    ): AuditLog {
        $new = $subject->getDirty();
        unset($new['updated_at']);

        $old = array_intersect_key($subject->getOriginal(), $new);

        return DB::transaction(function () use ($action, $subject, $old, $new, $description, $actor) {
            $subject->save();

            return $this->log($action, $subject, $old, $new, $description, $actor);
        });
    }

    /**
     * Strip anything secret before it reaches storage. Audit logs are read by
     * admins, so they must never carry credentials or tokens.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $secret = ['password', 'password_confirmation', 'remember_token', 'temporary_password'];

        foreach ($secret as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = '[redacted]';
            }
        }

        return $values;
    }
}
