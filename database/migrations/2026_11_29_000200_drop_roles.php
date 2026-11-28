<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRMS has one account and nothing to tell apart by role: the role column and
 * the roles table go. The Audit Log keeps its actor_role column untouched
 * (entries can never be changed); new entries leave it empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropIndex(['role_id']);
            $table->dropColumn('role_id');
        });

        Schema::dropIfExists('roles');
    }

    public function down(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('name', 64);
            $table->string('description')->nullable();
            $table->timestamps();
        });

        $role = DB::table('roles')->insertGetId([
            'slug' => 'super_admin',
            'name' => 'Super Admin',
            'description' => 'Full access: scanning, records, templates and OCR models.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('password');
        });
        DB::table('users')->update(['role_id' => $role]);

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable(false)->change();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            $table->index('role_id');
        });
    }
};
