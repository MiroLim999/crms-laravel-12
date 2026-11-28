<?php

namespace App\Console\Commands;

use App\Enums\RoleSlug;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/**
 * The account's name and username can be changed once from Account Settings.
 * A mistake in that one change? Run this on the CRMS computer: they can be
 * changed once more.
 */
class UnlockDetails extends Command
{
    protected $signature = 'crms:unlock-details';

    protected $description = 'Let the CRMS account change its name and username once more';

    public function handle(AuditLogger $audit): int
    {
        $user = User::where('role_id', Role::of(RoleSlug::SuperAdmin)->getKey())->orderBy('id')->first();

        if ($user === null) {
            $this->error('There is no account yet. Open CRMS in the browser to set it up.');

            return self::FAILURE;
        }

        if ($user->details_locked_at === null) {
            $this->info('The name and username are not locked: they can already be changed once in Account Settings.');

            return self::SUCCESS;
        }

        $user->forceFill(['details_locked_at' => null])->save();

        $audit->log(
            'user.details_unlocked',
            $user,
            description: 'Name and username unlocked from the command line (crms:unlock-details).',
            actor: $user,
        );

        $this->info('Done. The name and username can be changed once more in Account Settings.');

        return self::SUCCESS;
    }
}
