<?php

namespace Tests;

use App\Enums\DocumentType;
use App\Models\DocumentTemplate;
use App\Models\DocumentTypeDefinition;
use App\Models\User;
use App\Services\SessionStamp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * actingAs() stands for a full sign-in (password and code) just now, so the
     * session gets what SignIn::complete gives it: the stamp, and its sign-in
     * and last-use times set to now. Without them EnsureSessionIsCurrent signs
     * the session out at once, or (in a test that moves the clock on) as left
     * unused. A test that changes the password or authenticator elsewhere then
     * sees what another browser would: signed out.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);

        if ($user instanceof User) {
            $this->app['session']->put([
                SessionStamp::KEY => SessionStamp::for($user),
                SessionStamp::SIGNED_IN_AT => now()->getTimestamp(),
                SessionStamp::ACTIVE_AT => now()->getTimestamp(),
            ]);
        }

        return $this;
    }

    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * Refuse to run against anything but a test database.
     *
     * RefreshDatabase begins by dropping every table it can see, so pointing the
     * suite at the wrong connection destroys the development data rather than
     * failing. That is exactly what happened here: .env is also exported as real
     * environment variables on this machine, the PHP CLI copies those into $_SERVER,
     * Laravel's env() prefers $_SERVER, and phpunit.xml's DB_DATABASE never took
     * effect (see tests/bootstrap.php for the mirroring that fixes it).
     *
     * This check is the backstop for that class of mistake. It runs here rather than
     * in setUp() because RefreshDatabase is triggered by setUpTraits(), which is
     * already too late - the tables would be gone.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests against the '{$database}' database: the suite drops "
                ."every table it finds, and this name does not end in '_test'. Check that "
                .'phpunit.xml is being used and that no DB_DATABASE is exported in the '
                .'environment, which would override it.'
            );
        }
    }

    /**
     * One active layout per register book (Birth, Death, Marriage), with each
     * book's default field boxes, for tests that need something to scan with.
     * CRMS itself seeds none: on a new install they are built by hand.
     */
    protected function makeStarterLayouts(): void
    {
        foreach ([DocumentType::Birth, DocumentType::Death, DocumentType::Marriage] as $type) {
            $template = DocumentTemplate::firstOrCreate(
                ['doc_type' => $type->value, 'name' => $type->label()],
                [
                    'document_type_id' => DocumentTypeDefinition::where('key', $type->value)->firstOrFail()->getKey(),
                    'description' => 'Test layout.',
                    'page_ratio' => DocumentTemplate::DEFAULT_PAGE_RATIO,
                    'is_active' => true,
                ],
            );

            if ($template->fields()->exists()) {
                continue;
            }

            foreach ($type->defaultFields() as $index => $field) {
                $template->fields()->create([...$field, 'sort_order' => $index, 'is_required' => true]);
            }
        }
    }
}
