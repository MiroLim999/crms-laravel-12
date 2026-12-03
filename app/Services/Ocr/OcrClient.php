<?php

namespace App\Services\Ocr;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Server-side bridge to the FastAPI TrOCR service.
 *
 * Ordinary calls stay server-side. Model bytes are the one exception: the browser
 * sends them directly with a short-lived Laravel-signed authorization ticket, then
 * Laravel verifies and registers the installed model.
 *
 * The surface is deliberately small - health, the model list, recognition, and the
 * model-list and model-lifecycle calls. Training, evaluation, datasets, and batch prediction
 * are command-line work under ml/, not something the web app drives.
 */
class OcrClient
{
    /**
     * Health for the current request.
     *
     * The workspace page asks several collaborators about the service, and each one
     * wants to know whether it is up. When it is *down*, every one of those probes
     * pays the full connection-refused cost, which added seconds to the page. This
     * is an HTTP response cached for the life of one request - not a database row -
     * so nothing here can outlive a transaction or hand out a stale primary key.
     *
     * @var array<string, mixed>|null
     */
    private ?array $health = null;

    /**
     * @param  string|null  $serviceKey  The secret Laravel and the service share
     *                                   (services.ocr.upload_secret). The service
     *                                   refuses every call but /health without it,
     *                                   and /health then lists no models.
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout = 120,
        private readonly ?string $serviceKey = null,
    ) {}

    // ------------------------------------------------------------------ reading

    /**
     * Is the service up, and what is it running on?
     *
     * @return array{reachable: bool, status: string|null, device: string|null, precision: string|null, default: string|null, models: list<array<string, mixed>>, error: string|null}
     */
    public function health(bool $fresh = false): array
    {
        if (! $fresh && $this->health !== null) {
            return $this->health;
        }

        return $this->health = $this->probeHealth();
    }

    /**
     * Health as last checked within $seconds, for pages that only show it.
     *
     * The New Document step shows whether the service is online on every load.
     * With the service down each probe waits for the refused connection (about
     * two seconds on Windows), so probing every time made the user wait that long
     * whenever they chose a type or cancelled a scan.
     *
     * @return array{reachable: bool, status: string|null, device: string|null, precision: string|null, default: string|null, models: list<array<string, mixed>>, error: string|null}
     */
    public function recentHealth(int $seconds = 30): array
    {
        return $this->health ??= Cache::remember('ocr.health', $seconds, fn () => $this->probeHealth());
    }

    /**
     * @return array<string, mixed>
     */
    private function probeHealth(): array
    {
        try {
            $data = $this->request(5)->get('/health')->throw()->json();

            return [
                'reachable' => true,
                'status' => $data['status'] ?? null,
                'device' => $data['device'] ?? null,
                // "fp16" or "fp32"; null from a service older than the field.
                'precision' => $data['precision'] ?? null,
                'default' => $data['default'] ?? null,
                'models' => $data['models'] ?? [],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'reachable' => false,
                'status' => null,
                'device' => null,
                'precision' => null,
                'default' => null,
                'models' => [],
                'error' => $this->reason($e),
            ];
        }
    }

    /**
     * Has the service already been found unreachable in this request?
     *
     * Lets a caller skip a call it knows will fail, rather than paying another
     * connection-refused timeout to learn the same thing.
     */
    public function isKnownUnreachable(): bool
    {
        return $this->health !== null && ! $this->health['reachable'];
    }

    /**
     * How long a page read found the service down is remembered. While it is, each
     * page asks /health before finding its lines (seconds) instead of finding them
     * (about 20 s) only to fail at the read.
     */
    private const DOWN_KEY = 'ocr.down';

    private const DOWN_SECONDS = 600;

    /** A read just found the service unreachable. */
    public function markDown(): void
    {
        Cache::put(self::DOWN_KEY, true, self::DOWN_SECONDS);
    }

    /** The service answers again. */
    public function clearDown(): void
    {
        Cache::forget(self::DOWN_KEY);
    }

    /**
     * Why the service still cannot be reached, when a recent read found it down;
     * null when nothing says it is down, or it answers again (the mark is cleared).
     */
    public function stillDown(): ?string
    {
        if (! Cache::get(self::DOWN_KEY)) {
            return null;
        }
        $health = $this->health(fresh: true);
        if ($health['reachable']) {
            $this->clearDown();

            return null;
        }

        return $health['error'] ?? 'It did not answer.';
    }

    /**
     * Drop the cached health.
     */
    public function forgetHealth(): void
    {
        $this->health = null;
    }

    /**
     * Models the service can serve right now, discovered from disk.
     *
     * @return array{default: string|null, models: list<array{key: string, label: string, available: bool, loaded: bool, files?: list<string>}>}
     */
    public function models(): array
    {
        $data = $this->send(fn (PendingRequest $r) => $r->get('/models'))->json();

        return [
            'default' => $data['default'] ?? null,
            'models' => $data['models'] ?? [],
        ];
    }

    // -------------------------------------------------------------- recognition

    /**
     * Run OCR over cropped field images.
     *
     * @param  list<array{name: string, image: string}>  $fields  `image` is a PNG data URL.
     * @return array{results: list<array{name: string, text: string, confidence: float, error?: string}>, model: string, modelKey: string}
     */
    public function recognise(array $fields, ?string $modelKey = null): array
    {
        if ($fields === []) {
            return ['results' => [], 'model' => '', 'modelKey' => ''];
        }

        $response = $this->send(fn (PendingRequest $r) => $r->post('/ocr', [
            'fields' => array_map(fn (array $f) => [
                'name' => $f['name'],
                'image' => $f['image'],
            ], $fields),
            'model' => $modelKey,
        ]));

        $data = $response->json();

        return [
            'results' => $data['results'] ?? [],
            'model' => $data['model'] ?? '',
            'modelKey' => $data['modelKey'] ?? '',
        ];
    }

    // ----------------------------------------------------------- model lifecycle

    /**
     * @return array<string, mixed>
     */
    public function renameModel(string $key, string $newName): array
    {
        return $this->send(fn (PendingRequest $r) => $r->post('/rename_model', [
            'model' => $key,
            'newName' => $newName,
        ]))->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteModel(string $key): array
    {
        return $this->send(fn (PendingRequest $r) => $r->post('/delete_model', [
            'model' => $key,
        ]))->json();
    }

    // ------------------------------------------------------------------ plumbing

    private function request(?int $timeout = null): PendingRequest
    {
        $request = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($timeout ?? $this->timeout)
            ->acceptJson()
            ->asJson();

        // Sent on every call: anything else on this machine that reaches the
        // port, a local web page included, is refused without it.
        return $this->serviceKey === null || $this->serviceKey === ''
            ? $request
            : $request->withHeaders(['X-CRMS-Service-Key' => $this->serviceKey]);
    }

    /**
     * Run a call, turning transport failures and error bodies into a single
     * exception type the UI knows how to present.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            $response = $call($this->request());
        } catch (ConnectionException $e) {
            throw OcrServiceException::unreachable($this->reason($e));
        }

        if ($response->failed()) {
            // The service returns { ok: false, error: "..." } for its own errors.
            $message = $response->json('error')
                ?? $response->json('detail')
                ?? "HTTP {$response->status()}";

            // Carry the status so a 409 can be presented as "already exists"
            // rather than as an opaque failure.
            throw OcrServiceException::refused($message, $response->status());
        }

        return $response;
    }

    private function reason(\Throwable $e): string
    {
        // The module path is ml.api.main, not api.main: all Python lives under ml/
        // and the service is launched from the repo root.
        return $e instanceof ConnectionException
            ? 'Start it with: python -m uvicorn ml.api.main:app --host 127.0.0.1 --port 8001'
            : $e->getMessage();
    }
}
