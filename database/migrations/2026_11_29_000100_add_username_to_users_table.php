<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in with a username instead of an email (CRMS is offline: nothing ever
 * mails the address). An existing account gets the part of its email before
 * the "@" as its username (superadmin@admin.com: superadmin), and the email
 * column is removed: the username is the one name the account signs in with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable()->after('name');
        });

        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'email']) as $user) {
            $base = strtolower((string) preg_replace('/[^A-Za-z0-9._-]+/', '', strstr((string) $user->email, '@', true) ?: (string) $user->email));
            $base = substr(trim($base, '._-'), 0, 26);
            if (strlen($base) < 3) {
                $base = 'user'.$user->id;
            }

            $username = $base;
            for ($n = 2; isset($taken[$username]); $n++) {
                $username = $base.$n;
            }
            $taken[$username] = true;

            DB::table('users')->where('id', $user->id)->update(['username' => $username]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable(false)->change();
            $table->unique('username');
            $table->dropUnique(['email']);
            $table->dropColumn('email');
        });
    }

    public function down(): void
    {
        // The old addresses are gone: each account gets <username>@crms.local.
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->after('name');
        });

        DB::table('users')->update(['email' => DB::raw("CONCAT(username, '@crms.local')")]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
            $table->unique('email');
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
