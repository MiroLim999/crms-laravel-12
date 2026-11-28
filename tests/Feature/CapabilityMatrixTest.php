<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRMS has one account and no roles (docs/SUPER-ADMIN-ONLY-PLAN.md). It opens
 * every page; a guest is sent to sign in; the pages that only existed for the
 * removed roles are gone.
 */
class CapabilityMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        return [
            'dashboard' => ['dashboard'],
            'new document' => ['documents.create'],
            'saved records' => ['records.index'],
            'audit log' => ['audit.index'],
            'template builder' => ['templates.index'],
            'OCR workspace' => ['ocr.index'],
            'settings' => ['settings.edit'],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_account_opens_every_page(string $route): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route($route))
            ->assertOk();
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_sign_in(string $route): void
    {
        User::factory()->create(); // with no account at all, Set up CRMS comes first

        $this->get(route($route))->assertRedirect(route('login'));
    }

    public function test_there_are_no_roles_or_permission_checks(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('roles'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('users', 'role_id'));

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertStringStartsNotWith('can:', (string) $middleware, "{$route->uri()} still checks a permission.");
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removedPages(): array
    {
        return [
            'user accounts' => ['/users'],
            'new account' => ['/users/create'],
            'old analytics link' => ['/analytics'],
            'reports (removed)' => ['/reports'],
            'reports export (removed)' => ['/reports/export'],
            'corrections (replaced by Review & Export)' => ['/change-requests'],
        ];
    }

    #[DataProvider('removedPages')]
    public function test_pages_of_the_removed_roles_are_gone(string $url): void
    {
        $this->actingAs(User::factory()->create())
            ->get($url)
            ->assertNotFound();
    }

    public function test_the_sidebar_has_no_user_accounts_and_no_corrections(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('User Accounts')
            ->assertDontSee('href="'.url('change-requests').'"', false)
            // Reports is gone; what was under it, the Audit Log, sits under History.
            ->assertDontSee('>Reports<', false)
            ->assertDontSee('Reports &amp; history', false)
            ->assertSee('>History<', false)
            ->assertSee('>Saved Records<', false)
            ->assertDontSee('Records Archive')
            ->assertDontSee('Signed in as');
    }
}
