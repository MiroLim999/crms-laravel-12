<?php

namespace Tests\Unit;

use App\Support\RegistryFields;
use Tests\TestCase;

/** Register dates as YYYY-MM-DD: read, repaired from the page, and in the right century. */
class RegisterDatesTest extends TestCase
{
    public function test_a_page_of_dates_is_written_as_year_month_day(): void
    {
        $rows = [
            ['date_of_birth' => '2-11-57', 'date_of_reg' => '3-1957', 'parents_marriage_date' => '7-15-25'],
            ['date_of_birth' => '22-22-57', 'date_of_reg' => '3-11-57', 'parents_marriage_date' => '10-13-46'],
            ['date_of_birth' => '2-24-57', 'date_of_reg' => '3-11-57', 'parents_marriage_date' => '63-34'],
            ['date_of_birth' => '1957-02-18', 'date_of_reg' => '1957-03-14', 'parents_marriage_date' => '2025-07-15'],
        ];

        $changes = RegistryFields::normalizedDates($rows);

        $this->assertSame('1957-02-11', $changes[0]['date_of_birth']);
        // No registration year on its own row: the page's (1957), so "25" is 1925.
        $this->assertSame('1925-07-15', $changes[0]['parents_marriage_date']);
        // One stray digit, repaired from the page's usual month (February 1957).
        $this->assertSame('1957-02-22', $changes[1]['date_of_birth']);
        $this->assertSame('1957-03-11', $changes[1]['date_of_reg']);
        // Saved before with the year in the wrong century.
        $this->assertSame('1925-07-15', $changes[3]['parents_marriage_date']);
        // Not worked out: left as it is.
        $this->assertArrayNotHasKey('date_of_reg', $changes[0]);
        $this->assertArrayNotHasKey('parents_marriage_date', $changes[2]);
        $this->assertArrayNotHasKey(3, array_filter([3 => $changes[3]['date_of_birth'] ?? null]));
    }

    public function test_the_verified_data_shows_a_persons_dates_as_year_month_day(): void
    {
        $fields = collect([
            new class { public $id = 1; public $name = 'date of birth · row 1'; public $line_column = 'date of birth'; public $verified_value = '2-11-57'; public function getKey() { return $this->id; } },
            new class { public $id = 2; public $name = 'date of registration · row 1'; public $line_column = 'date of registration'; public $verified_value = '3-1-57'; public function getKey() { return $this->id; } },
            new class { public $id = 3; public $name = 'date of mirriage of parents · row 1'; public $line_column = 'date of mirriage of parents'; public $verified_value = '7-15-25'; public function getKey() { return $this->id; } },
            new class { public $id = 4; public $name = 'date of birth · row 2'; public $line_column = 'date of birth'; public $verified_value = '33-37'; public function getKey() { return $this->id; } },
            new class { public $id = 5; public $name = 'place of birth · row 1'; public $line_column = 'place of birth'; public $verified_value = '2-11-57'; public function getKey() { return $this->id; } },
        ]);

        $this->assertSame(
            [1 => '1957-02-11', 2 => '1957-03-01', 3 => '1925-07-15'],
            RegistryFields::shownDates($fields),
        );
    }

    /**
     * The AI read 2-18-58 on a page registered in 1957. 1958 is after the
     * registration, and moving it back a century made 1858-02-18, a clean-looking
     * but wrong date. It is now left as written, for the reviewer to fix.
     */
    public function test_a_two_digit_year_after_the_registration_is_not_moved_back_a_century(): void
    {
        $this->assertNull(RegistryFields::isoDate('2-18-58', 1957, strict: true));
        $this->assertSame('1957-02-18', RegistryFields::isoDate('2-18-57', 1957, strict: true));
        $this->assertSame('1925-07-15', RegistryFields::isoDate('7-15-25', 1957, strict: true));
        // Without a registration year, today's: "58" is 1958 as before.
        $this->assertSame('1958-02-18', RegistryFields::isoDate('2-18-58'));

        $row = ['date_of_reg' => '3-1-57', 'date_of_birth' => '2-18-58', 'parents_marriage_date' => '7-15-25'];
        $this->assertNull(RegistryFields::dateOf('date_of_birth', '2-18-58', RegistryFields::registrationYear($row)));

        $changes = RegistryFields::normalizedDates([$row, ['date_of_reg' => '1957-03-01', 'date_of_birth' => '1958-02-18']]);
        $this->assertArrayNotHasKey('date_of_birth', $changes[0] ?? []);
        // Saved as 1958 on a 1957 entry: left for a person to check, not made 1858.
        $this->assertArrayNotHasKey('date_of_birth', $changes[1] ?? []);
        $this->assertSame('1925-07-15', $changes[0]['parents_marriage_date']);
    }

    public function test_a_row_with_a_year_after_its_registration_is_refused_with_its_row(): void
    {
        $problems = RegistryFields::problems('birth', [
            'book_no' => '1', 'page_no' => '2', 'reg_no' => '442', 'name' => 'A Child',
            'date_of_reg' => '1957-03-01', 'date_of_birth' => '2-18-58',
        ]);

        $this->assertSame(
            'has a two-digit year after the registration year (1957): write the whole date as YYYY-MM-DD',
            $problems['date_of_birth'],
        );
        // Written in full, either century is the reviewer's to choose.
        $this->assertSame([], RegistryFields::problems('birth', [
            'book_no' => '1', 'page_no' => '2', 'reg_no' => '442', 'name' => 'A Child',
            'date_of_reg' => '1957-03-01', 'date_of_birth' => '1858-02-18',
        ]));
    }

    public function test_the_record_page_does_not_show_a_year_after_the_registration_as_a_century_earlier(): void
    {
        $fields = collect([
            new class { public $id = 1; public $name = 'date of birth · row 1'; public $line_column = 'date of birth'; public $verified_value = '2-18-58'; public function getKey() { return $this->id; } },
            new class { public $id = 2; public $name = 'date of registration · row 1'; public $line_column = 'date of registration'; public $verified_value = '3-1-57'; public function getKey() { return $this->id; } },
        ]);

        $this->assertSame([2 => '1957-03-01'], RegistryFields::shownDates($fields));
    }

    public function test_ages_and_counts_must_be_in_a_sensible_range(): void
    {
        $row = ['book_no' => '1', 'page_no' => '2', 'reg_no' => '5', 'name' => 'A Child'];

        // 70000 passed "plain digits" and then failed the save in MySQL (SMALLINT).
        $this->assertSame('must be between 10 and 120', RegistryFields::problems('birth', [...$row, 'mother_age' => '70000'])['mother_age']);
        $this->assertSame('must be between 10 and 120', RegistryFields::problems('birth', [...$row, 'mother_age' => '2'])['mother_age']);
        $this->assertSame([], RegistryFields::problems('birth', [...$row, 'mother_age' => '27', 'father_age' => '120']));

        $death = $row;
        $this->assertSame('must be between 0 and 11', RegistryFields::problems('death', [...$death, 'age_months' => '12'])['age_months']);
        $this->assertSame('must be between 0 and 23', RegistryFields::problems('death', [...$death, 'age_hours' => '24'])['age_hours']);
        $this->assertSame([], RegistryFields::problems('death', [...$death, 'age_years' => '0', 'age_days' => '3', 'age_mins' => '59']));
    }

    public function test_sex_is_one_of_the_list_and_is_kept_as_the_list_writes_it(): void
    {
        $row = ['book_no' => '1', 'page_no' => '2', 'reg_no' => '5', 'name' => 'A Child'];

        $this->assertSame('must be one of: MALE, FEMALE', RegistryFields::problems('birth', [...$row, 'sex' => 'Malo'])['sex']);
        $this->assertSame('must be one of: MALE, FEMALE', RegistryFields::problems('birth', [...$row, 'sex' => 'Lourla'])['sex']);
        foreach (['Male' => 'MALE', 'M' => 'MALE', 'female' => 'FEMALE', 'F.' => 'FEMALE'] as $read => $kept) {
            $this->assertSame([], RegistryFields::problems('birth', [...$row, 'sex' => $read]), $read);
            $this->assertSame($kept, RegistryFields::attributes('birth', [...$row, 'sex' => $read])['sex'], $read);
        }
        // Still read from the scan: not a field typed by hand.
        $sex = collect(RegistryFields::for('death'))->firstWhere('key', 'sex');
        $this->assertSame(['kind' => 'choice', 'manual' => false, 'options' => RegistryFields::SEX], [
            'kind' => $sex['kind'], 'manual' => $sex['manual'], 'options' => $sex['options'],
        ]);
    }

    public function test_a_download_writes_dates_as_year_month_day(): void
    {
        $this->assertSame('1957-02-11', RegistryFields::exportCell('date_of_birth', '2-11-57'));
        $this->assertSame('33-37', RegistryFields::exportCell('date_of_birth', '33-37'));
        $this->assertSame('MAASIN, LEYTE', RegistryFields::exportCell('place_of_birth', 'Maasin, Leyte'));
    }
}
