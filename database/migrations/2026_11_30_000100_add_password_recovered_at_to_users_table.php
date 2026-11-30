<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     *  password_recovered_at  when the password was last set with a recovery
     *                         code; until a sign-in with the authenticator app
     *                         clears it, the code step takes only the app's code,
     *                         so recovery codes alone never replace both factors
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_recovered_at')->nullable()->after('two_factor_last_step');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_recovered_at');
        });
    }
};
