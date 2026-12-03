<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each record keeps where it was saved from: one file at a time, or a batch.
 *
 * Saved Records used to ask scan_batch_pages, but a batch is only working data:
 * documents:prune-pages deletes it after crms.scan_batches.keep_days, and with
 * it every sign of where its records came from.
 *
 * saved_from is "single", "batch", or null: not known (saved before this).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('records', function (Blueprint $table) {
            $table->string('saved_from', 10)->nullable()->after('source_hash')->index();
            // No foreign key: the batch itself is deleted later, its number stays here.
            $table->unsignedBigInteger('scan_batch_id')->nullable()->after('saved_from')->index();
            $table->timestamp('scan_batch_started_at')->nullable()->after('scan_batch_id');
        });

        // The batches still kept say which records they saved.
        DB::table('scan_batch_pages')
            ->join('scan_batches', 'scan_batches.id', '=', 'scan_batch_pages.scan_batch_id')
            ->whereNotNull('scan_batch_pages.record_id')
            ->distinct()
            ->get(['scan_batch_pages.record_id', 'scan_batches.id as batch_id', 'scan_batches.created_at as started_at'])
            ->each(fn (object $link) => DB::table('records')->where('id', $link->record_id)->update([
                'saved_from' => 'batch',
                'scan_batch_id' => $link->batch_id,
                'scan_batch_started_at' => $link->started_at,
            ]));
    }

    public function down(): void
    {
        Schema::table('records', function (Blueprint $table) {
            $table->dropIndex(['saved_from']);
            $table->dropIndex(['scan_batch_id']);
            $table->dropColumn(['saved_from', 'scan_batch_id', 'scan_batch_started_at']);
        });
    }
};
