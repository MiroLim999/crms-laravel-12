<?php

use App\Support\RegistryFields;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Book and page numbers are kept without leading zeros ("02" is page 2), as
 * the app now stores and looks them up. A row saved before as "02" would
 * otherwise be missed by "page already saved" and by Download Book 1 CSV.
 *
 * Only rows that start with a zero are touched; "0" itself is left as it is.
 * Nothing to undo: the numbers mean the same without the zeros.
 */
return new class extends Migration
{
    private const TABLES = ['birth_records', 'death_records', 'marriage_records'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)
                ->where(fn ($query) => $query->where('book_no', 'like', '0%')->orWhere('page_no', 'like', '0%'))
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($table) {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update([
                            'book_no' => RegistryFields::plainNumber($row->book_no),
                            'page_no' => RegistryFields::plainNumber($row->page_no),
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        // The zeros carried no meaning: nothing to put back.
    }
};
