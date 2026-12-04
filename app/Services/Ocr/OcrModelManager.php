<?php

namespace App\Services\Ocr;

use App\Models\OcrModel;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles the OCR service's on-disk models with the durable CRMS registry.
 *
 * The weights are the service's business; this class owns the Laravel-side facts:
 * which model scans use, who installed it, and whether a folder CRMS knew
 * about has since disappeared.
 */
class OcrModelManager
{
    public function __construct(
        private readonly OcrClient $client,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{reachable: bool, error: string|null, device: string|null, models: Collection<int, array<string, mixed>>}
     */
    public function overview(): array
    {
        $health = $this->client->health();

        if (! $health['reachable']) {
            return [
                'reachable' => false,
                'error' => $health['error'],
                'device' => null,
                // Still list what CRMS knows about, so the page says something
                // useful while the service is down.
                'models' => OcrModel::whereNull('disk_deleted_at')
                    ->orderByDesc('is_active')->orderBy('key')->get()
                    ->map(fn (OcrModel $model) => $this->describe($model, null))
                    ->values(),
            ];
        }

        $registry = OcrModel::all()->keyBy('key');
        $onDisk = collect($health['models']);
        $models = $onDisk->map(
            fn (array $remote) => $this->describe($registry->get($remote['key']), $remote)
        );
        $missing = $registry->keys()->diff($onDisk->pluck('key'))
            ->map(fn (string $key) => $this->describe($registry->get($key), null));

        return [
            'reachable' => true,
            'error' => null,
            'device' => $health['device'],
            'models' => $models->concat($missing)
                ->filter(fn (array $model) => $model['disk_deleted_at'] === null)
                ->sortByDesc(fn (array $model) => (int) $model['is_active'])
                ->values(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $remote
     * @return array<string, mixed>
     */
    private function describe(?OcrModel $local, ?array $remote): array
    {
        $key = $local?->key ?? $remote['key'];

        return [
            'key' => $key,
            'label' => $local?->label ?? $remote['label'] ?? $key,
            'is_base' => $key === 'base',
            'on_disk' => $remote !== null,
            // Files the service actually holds for this model. The base model can be
            // listed with none (it is then read online), and there is nothing to delete.
            'has_files' => ! empty($remote['files'] ?? []),
            'loaded' => (bool) ($remote['loaded'] ?? false),
            'is_active' => (bool) $local?->is_active,
            'registered' => $local !== null,
            'registered_at' => $local?->created_at,
            'registrar' => $local?->registrar?->name,
            'notes' => $local?->notes,
            'disk_deleted_at' => $local?->disk_deleted_at,
            'model' => $local,
        ];
    }

    /**
     * Keys the service can actually serve, for validating a submitted choice.
     *
     * @return list<string>
     */
    public function servableKeys(): array
    {
        if ($this->client->isKnownUnreachable()) {
            return [];
        }

        try {
            return collect($this->client->models()['models'])->pluck('key')->all();
        } catch (OcrServiceException) {
            return [];
        }
    }

    public function activate(string $key, User $actor): OcrModel
    {
        if (! in_array($key, $this->servableKeys(), true)) {
            throw new OcrServiceException(
                "The OCR service cannot serve '{$key}'. Rescan, or check ml/models/.",
            );
        }

        $model = $this->register($key, $actor);
        $previous = OcrModel::active();

        if ($previous?->key === $key) {
            return $model;      // nothing changed; do not write a no-op audit entry
        }

        $model->activate();

        $this->audit->log(
            'ocr_model.activated',
            $model,
            old: $previous ? ['active_model' => $previous->key] : null,
            new: ['active_model' => $key],
            description: "Set '{$key}' as the OCR model used for scanning.",
            actor: $actor,
        );

        return $model;
    }

    /**
     * Ensure a registry row exists and revive it if the service reports it again.
     */
    public function register(
        string $key,
        User $actor,
        ?string $label = null,
        bool $artifactReplaced = false,
    ): OcrModel {
        $model = OcrModel::firstOrNew(['key' => $key]);

        if (! $model->exists) {
            $model->fill([
                'label' => $label ?? $key,
                'registered_by' => $actor->getKey(),
            ])->save();

            $this->audit->log(
                'ocr_model.registered',
                $model,
                new: ['key' => $key],
                description: "Registered OCR model '{$key}'.",
                actor: $actor,
            );

            return $model;
        }

        $wasDeleted = $model->disk_deleted_at !== null;

        if ($wasDeleted) {
            $model->fill([
                'disk_deleted_at' => null,
                'disk_deleted_by' => null,
                'registered_by' => $actor->getKey(),
                'label' => $label ?? $model->label,
            ]);
        } elseif ($model->registered_by === null) {
            $model->registered_by = $actor->getKey();
        }

        if ($artifactReplaced) {
            $model->registered_by = $actor->getKey();
        }

        if ($model->isDirty()) {
            $action = $wasDeleted
                ? 'ocr_model.restored'
                : ($artifactReplaced ? 'ocr_model.replaced' : 'ocr_model.registered');
            $description = $wasDeleted
                ? "Restored OCR model '{$key}' to the registry."
                : ($artifactReplaced
                    ? "Replaced the files behind OCR model '{$key}'."
                    : "Updated registration metadata for OCR model '{$key}'.");

            $this->audit->saveAndLog($action, $model, $description, $actor);
        }

        return $model;
    }

    /**
     * Register a model after FastAPI has accepted the direct browser upload.
     *
     * FastAPI's inventory is the source of truth for both existence and file names;
     * browser-supplied metadata never enters the audit trail. Repeating this call
     * after a lost response is intentionally a no-op.
     */
    public function registerInstalled(string $name, User $actor): OcrModel
    {
        $inventory = collect($this->client->models()['models']);
        $remote = $inventory->first(fn (array $model) => ($model['key'] ?? null) === $name);

        if ($remote === null) {
            throw new OcrServiceException(
                "The OCR service does not report '{$name}' as installed. Rescan, or check ml/models/.",
            );
        }

        $files = collect($remote['files'] ?? [])
            ->filter(fn (mixed $file) => is_string($file))
            ->values()
            ->all();

        // The upload may have carried the base model's scores from the same test
        // run, which FastAPI installs on the base model. Pick them up now, so the
        // workspace overlay compares like with like without a Rescan.
        $baseRemote = $name === 'base' ? null
            : $inventory->first(fn (array $model) => ($model['key'] ?? null) === 'base');

        return DB::transaction(function () use ($name, $files, $remote, $baseRemote, $actor) {
            if ($baseRemote !== null) {
                $base = OcrModel::query()->where('key', 'base')->lockForUpdate()->first();
                if ($base !== null) {
                    $this->syncEvaluation($base, $baseRemote, $actor);
                }
            }

            $existing = OcrModel::query()->where('key', $name)->lockForUpdate()->first();

            if ($existing !== null && $existing->disk_deleted_at === null) {
                $this->syncEvaluation($existing, $remote, $actor);

                return $existing;
            }

            $model = $this->register($name, $actor, artifactReplaced: true);
            $this->syncEvaluation($model, $remote, $actor);

            $this->audit->log(
                'ocr_model.added',
                $model,
                new: ['key' => $name, 'files' => $files],
                description: "Installed OCR model '{$name}'.",
                actor: $actor,
            );

            return $model;
        });
    }

    public function rename(string $key, string $newName, User $actor): string
    {
        $this->guardNotBase($key, 'renamed');
        $this->guardNotActive($key, 'Rename');

        // A deleted model keeps its row (saved records name it), so its name stays taken.
        if ($newName !== $key && OcrModel::where('key', $newName)->whereNotNull('disk_deleted_at')->exists()) {
            throw new OcrServiceException(
                "'{$newName}' is the name of a deleted model that saved records still name. Choose another name.",
            );
        }

        $result = $this->client->renameModel($key, $newName);
        $resolved = $result['name'] ?? $newName;
        $model = OcrModel::where('key', $key)->first();

        if ($model) {
            $model->key = $resolved;
            $model->label = $resolved;
            $this->audit->saveAndLog(
                'ocr_model.renamed',
                $model,
                "Renamed OCR model '{$key}' to '{$resolved}'.",
                $actor,
            );
        }

        return $resolved;
    }

    public function delete(string $key, User $actor): void
    {
        // The base model may be deleted like any other (its local copy in ml/models/base).
        // Renaming it stays blocked: its key is how CRMS recognises it.
        $this->guardNotActive($key, 'Delete');
        $this->client->deleteModel($key);

        $model = OcrModel::firstOrNew(['key' => $key]);
        if (! $model->exists) {
            $model->fill([
                'label' => $key,
                'registered_by' => $actor->getKey(),
            ])->save();
        }

        // The row stays, marked deleted: saved records name the model that read
        // them (records.ocr_model_key), and its test scores and test-set
        // fingerprints are the evidence for those readings. Deleted models are
        // left out of the model list, scanning and the dashboard; installing a
        // model of the same name again restores the row (register()).
        $model->fill([
            'disk_deleted_at' => now(),
            'disk_deleted_by' => $actor->getKey(),
            'is_active' => false,
        ]);

        $this->audit->saveAndLog(
            'ocr_model.deleted',
            $model,
            "Deleted OCR model '{$key}' from disk. Its record and test scores are kept for the records it read.",
            $actor,
        );
    }

    /**
     * Fetch the service model list once and durably reconcile every transition.
     * This is the documented fallback for a model folder placed on disk by hand.
     *
     * @return array{remote: int, registered: int, restored: int, tombstoned: int}
     */
    public function reconcile(User $actor): array
    {
        $remote = collect($this->client->models()['models'])->keyBy('key');
        $registry = OcrModel::all()->keyBy('key');
        $counts = ['remote' => $remote->count(), 'registered' => 0, 'restored' => 0, 'tombstoned' => 0];

        foreach ($remote as $key => $row) {
            $local = $registry->get($key);
            if ($local === null) {
                $counts['registered']++;
            } elseif ($local->disk_deleted_at !== null) {
                $counts['restored']++;
            }

            $model = $this->register(
                $key,
                $actor,
                $row['label'] ?? null,
                artifactReplaced: $local?->disk_deleted_at !== null,
            );
            $this->syncEvaluation($model, $row, $actor);
        }

        foreach ($registry as $key => $model) {
            // The base model too: the service lists it only while ml/models/base
            // holds it (nothing is downloaded by itself), so absent means gone.
            if ($remote->has($key)) {
                continue;
            }

            if ($model->disk_deleted_at === null) {
                $model->fill([
                    'disk_deleted_at' => now(),
                    'disk_deleted_by' => null,
                    'is_active' => false,
                ]);
                $this->audit->saveAndLog(
                    'ocr_model.marked_missing',
                    $model,
                    "Marked OCR model '{$key}' deleted because it is absent from disk.",
                    $actor,
                );
                $counts['tombstoned']++;
            }
        }

        return $counts;
    }

    /**
     * Persist only the normalized report returned by FastAPI. Browser-supplied
     * metrics never reach this method, and absence of a report clears stale
     * benchmark data when a model artifact has been replaced or rescanned.
     *
     * @param  array<string, mixed>  $remote
     */
    private function syncEvaluation(OcrModel $model, array $remote, User $actor): void
    {
        $evaluation = $remote['evaluation'] ?? null;
        $metrics = is_array($evaluation) ? ($evaluation['metrics'] ?? null) : null;
        $complete = is_array($metrics)
            && isset($metrics['cer'], $metrics['wer'], $metrics['exact_match'])
            && isset(
                $evaluation['dataset'],
                $evaluation['manifest_sha256'],
                $evaluation['weights_sha256'],
                $evaluation['evaluated_at'],
            )
            && ($evaluation['split'] ?? null) === 'test'
            && (int) ($evaluation['sample_count'] ?? 0) > 0;

        // Rounded as the columns keep them (DECIMAL(6,4)): a report's 0.04328… is
        // stored as 0.0433, so unrounded it would look changed on every Rescan and
        // page visit, and log a new evaluation_imported entry each time.
        $attributes = $complete ? [
            'cer' => round((float) $metrics['cer'], 4),
            'wer' => round((float) $metrics['wer'], 4),
            'exact_match' => round((float) $metrics['exact_match'], 4),
            'evaluation_dataset' => (string) $evaluation['dataset'],
            'evaluation_split' => 'test',
            'evaluation_sample_count' => (int) $evaluation['sample_count'],
            'evaluation_manifest_sha256' => (string) $evaluation['manifest_sha256'],
            'evaluation_weights_sha256' => (string) $evaluation['weights_sha256'],
            'evaluated_at' => (string) $evaluation['evaluated_at'],
        ] : [
            'cer' => null,
            'wer' => null,
            'exact_match' => null,
            'evaluation_dataset' => null,
            'evaluation_split' => null,
            'evaluation_sample_count' => null,
            'evaluation_manifest_sha256' => null,
            'evaluation_weights_sha256' => null,
            'evaluated_at' => null,
        ];

        $model->fill($attributes);
        if (! $model->isDirty()) {
            return;
        }

        $this->audit->saveAndLog(
            $complete ? 'ocr_model.evaluation_imported' : 'ocr_model.evaluation_cleared',
            $model,
            $complete
                ? "Imported the locked test-set evaluation for '{$model->key}'."
                : "Cleared benchmark data because '{$model->key}' has no valid evaluation report.",
            $actor,
        );
    }

    private function guardNotBase(string $key, string $verb): void
    {
        if ($key === 'base') {
            throw new OcrServiceException("The base model cannot be {$verb}.");
        }
    }

    private function guardNotActive(string $key, string $verb): void
    {
        if (OcrModel::where('key', $key)->where('is_active', true)->exists()) {
            throw new OcrServiceException(
                "{$verb} is blocked while '{$key}' is the model scans use. "
                .'Activate another model first.',
            );
        }
    }
}
