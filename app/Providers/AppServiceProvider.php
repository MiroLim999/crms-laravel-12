<?php

namespace App\Providers;

use App\Services\Ocr\OcrClient;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OcrClient::class, fn () => new OcrClient(
            config('services.ocr.url'),
            (int) config('services.ocr.timeout'),
            config('services.ocr.upload_secret'),
        ));
    }

    public function boot(): void
    {
        // The scan workspace view is large (its script is inline): compiling it needs a
        // little over PHP's default 1,000,000 regex backtracks, and the compile silently
        // drops most of the page when that runs out. Ten times the default leaves room.
        ini_set('pcre.backtrack_limit', '10000000');

        Vite::prefetch(concurrency: 3);

        // <script @nonce>: an inline script the Content-Security-Policy lets run
        // (App\Http\Middleware\SecurityHeaders). A script without it is blocked.
        Blade::directive('nonce', fn () => "<?php echo 'nonce=\"'.e(\\Illuminate\\Support\\Facades\\Vite::cspNonce()).'\"'; ?>");

        // Laravel's own pager is drawn for Tailwind, which CRMS does not load: every
        // list uses the CRMS one (resources/views/vendor/pagination/crms.blade.php).
        Paginator::defaultView('vendor.pagination.crms');
    }
}
