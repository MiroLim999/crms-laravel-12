<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * What the Docker web server (docker/nginx) must say, which no request in these
 * tests reaches: they read the files that configure it.
 */
class NginxConfigTest extends TestCase
{
    private function config(): string
    {
        return (string) file_get_contents(base_path('docker/nginx/crms.conf'));
    }

    /**
     * nginx's mime.types has no ".mjs": PDF.js's worker would be sent as
     * application/octet-stream, which a browser refuses for a module script
     * ("Setting up fake worker failed: Failed to fetch dynamically imported module",
     * seen on a Mac in Docker after choosing a sample in the Template Builder).
     */
    public function test_nginx_sends_the_pdf_worker_as_javascript(): void
    {
        $config = $this->config();
        $start = strpos($config, 'location ~* \.mjs$ {');

        $this->assertNotFalse($start, 'No location for .mjs files in docker/nginx/crms.conf.');
        $block = substr($config, $start, (int) strpos($config, '}', $start) - $start);
        $this->assertStringContainsString('default_type text/javascript;', $block);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $block);
        $this->assertStringContainsString('try_files $uri =404;', $block);
    }

    public function test_the_mjs_rule_comes_before_the_catch_all_that_hands_everything_to_php(): void
    {
        $config = $this->config();

        $this->assertLessThan(
            strpos($config, "location / {\n"),
            strpos($config, 'location ~* \.mjs$ {'),
        );
    }

    /**
     * An older CRMS's containers ran as root: files they left in docker-data/storage
     * and ml/models stop the new ones (user crms, 1000) from saving a page, a sample
     * or a log line ("Server error"). Both start scripts hand them back on every start.
     */
    public function test_both_start_scripts_hand_old_root_files_back_to_the_containers_user(): void
    {
        foreach (['docker-start.ps1', 'docker-start.sh'] as $script) {
            $text = (string) file_get_contents(base_path($script));

            $this->assertStringContainsString('--user root --entrypoint sh', $text, $script);
            $this->assertStringContainsString('find /crms/storage /crms/models ! -uid 1000 -print -quit', $text, $script);
            $this->assertStringContainsString('chown -R 1000:1000 /crms/storage /crms/models', $text, $script);
            // With the local app image: nothing to download on an offline computer.
            $this->assertStringContainsString(' crms-app -c ', $text, $script);
        }

        // The users the images run as are the number the scripts hand the files to.
        $this->assertStringContainsString('ARG APP_UID=1000', (string) file_get_contents(base_path('docker/app/Dockerfile')));
        $this->assertStringContainsString('ARG APP_UID=1000', (string) file_get_contents(base_path('docker/ocr/Dockerfile')));
    }

    public function test_the_pdf_worker_path_the_scripts_ask_for_is_the_one_the_build_copies_and_the_image_keeps(): void
    {
        $path = '/vendor/pdfjs/pdf.worker.min.mjs';

        foreach (['resources/js/pdf-source.js', 'resources/js/field-marker.js'] as $script) {
            $this->assertStringContainsString("workerSrc = '{$path}'", (string) file_get_contents(base_path($script)), $script);
        }
        $this->assertStringContainsString("'public/vendor/pdfjs/pdf.worker.min.mjs'", (string) file_get_contents(base_path('tools/copy-pdf-worker.mjs')));
        $this->assertStringContainsString(
            'COPY --from=assets /src/public/vendor/pdfjs public/vendor/pdfjs',
            (string) file_get_contents(base_path('docker/app/Dockerfile')),
        );
    }
}
