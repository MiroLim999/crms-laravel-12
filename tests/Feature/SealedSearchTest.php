<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SealedSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Search words are often a person's name, and the browser keeps every address in
 * its history. Saved Records and the Audit Log keep them out of it.
 */
class SealedSearchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function searches(): array
    {
        return [
            'saved records' => ['records.search', 'records.index'],
            'audit log' => ['audit.search', 'audit.index'],
        ];
    }

    #[DataProvider('searches')]
    public function test_a_search_ends_on_an_address_without_the_words(string $search, string $page): void
    {
        $location = $this->actingAs(User::factory()->create())
            ->post(route($search), ['q' => 'Sergio Gonzales', 'from' => '2026-01-01', 'to' => ''])
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith(route($page).'?', $location);
        $this->assertStringNotContainsStringIgnoringCase('Sergio', $location);
        $this->assertStringNotContainsStringIgnoringCase('Gonzales', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['from', 's'], array_keys($query), 'Empty filters and the CSRF token stay out.');

        // The page behind that address searches for the words and shows them in the box.
        $this->get($location)->assertOk()->assertSee('value="Sergio Gonzales"', false);
    }

    #[DataProvider('searches')]
    public function test_an_address_with_the_words_is_swapped_for_a_sealed_one(string $search, string $page): void
    {
        $location = $this->actingAs(User::factory()->create())
            ->get(route($page, ['q' => 'Sergio', 'page' => 2]))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringNotContainsStringIgnoringCase('Sergio', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['page', 's'], array_keys($query));
    }

    #[DataProvider('searches')]
    public function test_a_code_that_cannot_be_opened_is_no_search(string $search, string $page): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route($page, [SealedSearch::PARAM => 'cut-short']))
            ->assertOk()
            ->assertViewHas('filters', fn (array $filters) => ($filters['q'] ?? null) === null);
    }

    #[DataProvider('searches')]
    public function test_a_guest_cannot_search(string $search, string $page): void
    {
        User::factory()->create();

        $this->post(route($search), ['q' => 'Sergio'])->assertRedirect(route('login'));
    }

    #[DataProvider('searches')]
    public function test_the_search_form_posts(string $search, string $page): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route($page))
            ->assertOk()
            ->assertSee('method="POST" action="'.route($search).'"', false);
    }
}
