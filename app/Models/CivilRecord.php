<?php

namespace App\Models;

use App\Enums\DocumentType;
use App\Enums\RecordStatus;
use App\Support\SearchWords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A digitised civil registry record.
 *
 * Named CivilRecord rather than Record to keep it unambiguous in a codebase that
 * also talks about audit records and change records. The table is `records`.
 */
class CivilRecord extends Model
{
    use HasFactory;

    protected $table = 'records';

    protected $fillable = [
        'doc_type', 'document_type_id', 'document_template_id', 'status',
        'scan_path', 'scan_mime', 'scan_rotation', 'page_image_path', 'ocr_model_key', 'created_by',
        'submitted_by', 'submitted_at',
        // The file the scan came from, and which of its pages (see sourceLabel()).
        'source_name', 'source_page', 'source_page_count', 'source_hash',
        // "single" or "batch" (null: not known), and which batch. Kept here
        // because the batch itself is deleted after a while.
        'saved_from', 'scan_batch_id', 'scan_batch_started_at',
    ];

    protected function casts(): array
    {
        return [
            'doc_type' => DocumentType::class,
            'status' => RecordStatus::class,
            'submitted_at' => 'datetime',
            'source_page' => 'integer',
            'source_page_count' => 'integer',
            'scan_batch_id' => 'integer',
            'scan_batch_started_at' => 'datetime',
        ];
    }

    /**
     * Whether the record page can draw the scan as a picture with the field
     * boxes over it: an image upload, or any upload whose page Detect kept
     * (a PDF page included). Older PDF records open in a new tab instead.
     */
    public function showsScanImage(): bool
    {
        return $this->page_image_path !== null || ! str_contains((string) $this->scan_mime, 'pdf');
    }

    /**
     * "Page 3 of 12 · BIRTHS-1995.pdf" ("Pages 1–2 of 12" for a two-page
     * record), "BIRTHS-1995.pdf" for a file of one page, or null for a record
     * saved before the source was kept.
     */
    public function sourceLabel(): ?string
    {
        $name = filled($this->source_name) ? (string) $this->source_name : null;
        $page = null;
        if ($this->source_page_count > 1 && $this->source_page !== null) {
            $numbers = collect([(int) $this->source_page])
                ->merge($this->extraPages->pluck('source_page')->filter()->map(fn ($number) => (int) $number))
                ->unique()
                ->sort()
                ->values();
            $page = $numbers->count() > 1 && $numbers->last() - $numbers->first() + 1 === $numbers->count()
                ? "Pages {$numbers->first()}–{$numbers->last()} of {$this->source_page_count}"
                : ($numbers->count() > 1
                    ? 'Pages '.$numbers->implode(', ')." of {$this->source_page_count}"
                    : "Page {$this->source_page} of {$this->source_page_count}");
        }

        $parts = array_filter([$page, $name]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    // ---------------------------------------------------------------- relations

    public function fields(): HasMany
    {
        return $this->hasMany(RecordField::class, 'record_id')->orderBy('sort_order');
    }

    /**
     * The same fields under a second name, for loading the ones a search
     * matched. Loading them as `fields` would replace the title field there.
     */
    public function matchedFields(): HasMany
    {
        return $this->hasMany(RecordField::class, 'record_id')->orderBy('sort_order')->orderBy('id');
    }

    /** Pages 2 and on of a record saved from a multi-page spread (page 1 is the record's own). */
    public function extraPages(): HasMany
    {
        return $this->hasMany(RecordPage::class, 'record_id')->orderBy('page_no');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }

    public function documentTypeDefinition(): BelongsTo
    {
        return $this->belongsTo(DocumentTypeDefinition::class, 'document_type_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    // ------------------------------------------------------------------- state

    /**
     * Submitted records are locked: their values change only in Review &
     * Export (records/{record}/review), which logs each old and new value.
     */
    public function isLocked(): bool
    {
        return $this->status->isLocked();
    }

    // ----------------------------------------------------------------- display

    /**
     * Best available human label: the first non-empty verified value, which for
     * every template is a name field.
     */
    public function title(): string
    {
        $first = $this->fields->first(fn (RecordField $f) => filled($f->verified_value));

        return $first?->verified_value ?? 'Untitled record';
    }

    /**
     * Eager-load only the field title() reads, for list pages. A ledger record
     * has hundreds of fields, and a list shows just this one, so `fields` on
     * these records holds at most one field.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithTitleField(Builder $query): void
    {
        $query->with(['fields' => fn ($fields) => $fields
            ->whereNotNull('verified_value')
            ->where('verified_value', '!=', '')
            ->limit(1)]);
    }

    public function typeLabel(): string
    {
        return $this->documentTypeDefinition?->label() ?? $this->doc_type->label();
    }

    public function typeShortLabel(): string
    {
        return $this->documentTypeDefinition?->shortLabel() ?? $this->doc_type->shortLabel();
    }

    public function typeIcon(): string
    {
        return $this->documentTypeDefinition?->icon() ?? $this->doc_type->icon();
    }

    /**
     * Fields the model was unsure about. Confidence is the model's certainty in
     * its own output, not accuracy, so this is a review prompt.
     *
     * @return Collection<int, RecordField>
     */
    public function lowConfidenceFields(): Collection
    {
        $threshold = OcrSetting::threshold();

        return $this->fields->filter(
            fn (RecordField $f) => $f->ocr_confidence !== null && $f->ocr_confidence < $threshold,
        );
    }

    // ------------------------------------------------------------------ search

    /**
     * Records with every word in one verified field. The words can come in
     * any order. No words, no filter.
     *
     * @param  Builder<self>  $query
     * @param  list<string>  $words  From SearchWords::from().
     */
    public function scopeSearch(Builder $query, array $words): void
    {
        if ($words === []) {
            return;
        }

        // Any verified value, or the name of the file it was scanned from ("aged - Copy").
        $query->where(fn (Builder $match) => $match
            ->whereHas('fields', fn (Builder $field) => SearchWords::whereContainsAll($field, 'verified_value', $words))
            ->orWhere(fn (Builder $file) => SearchWords::whereContainsAll($file, 'source_name', $words)));
    }

    /**
     * For a results list: load the first fields each record matched, and count
     * them all, so the list can show why a record is in the results. Two are
     * loaded because one of them may be the title field.
     *
     * @param  Builder<self>  $query
     * @param  list<string>  $words  The words given to search().
     */
    public function scopeWithSearchMatches(Builder $query, array $words): void
    {
        if ($words === []) {
            return;
        }

        $query
            ->with(['matchedFields' => function (HasMany $fields) use ($words) {
                SearchWords::whereContainsAll($fields, 'verified_value', $words);
                $fields->limit(2);
            }])
            ->withCount(['matchedFields as matched_fields_count' => fn (Builder $fields) => SearchWords::whereContainsAll($fields, 'verified_value', $words)]);
    }

    /**
     * The first field the search matched other than the title field, and how
     * many further fields matched. Null when nothing besides the title matched:
     * then the title shows the match.
     * Needs withTitleField() and withSearchMatches().
     *
     * @return array{field: RecordField, more: int}|null
     */
    public function searchMatch(): ?array
    {
        if (! $this->relationLoaded('matchedFields') || ! $this->relationLoaded('fields')) {
            return null;
        }

        $titleFieldId = $this->fields->first()?->getKey();
        $shown = $this->matchedFields->first(fn (RecordField $field) => $field->getKey() !== $titleFieldId);

        if ($shown === null) {
            return null;
        }

        $titleMatched = $this->matchedFields->contains(fn (RecordField $field) => $field->getKey() === $titleFieldId);

        return [
            'field' => $shown,
            'more' => max(0, (int) $this->matched_fields_count - 1 - ($titleMatched ? 1 : 0)),
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $record) {
            if ($record->document_type_id !== null) {
                return;
            }

            $key = $record->doc_type instanceof DocumentType
                ? $record->doc_type->value
                : (string) $record->doc_type;
            $record->document_type_id = DocumentTypeDefinition::where('key', $key)->value('id');
        });
    }
}
