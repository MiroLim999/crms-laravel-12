<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\LocalTime;
use App\Support\SealedSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Read-only view over the audit trail.
 *
 * There is deliberately no store, update, or destroy action here, and none may be
 * added: the log is append-only and the model itself throws on any attempt to
 * change or remove an entry. A rewritable log is not evidence of anything.
 */
class AuditLogController extends Controller
{
    public const PER_PAGE = 10;

    /** The filter form: its words are sealed before they reach the address bar. Reads and writes nothing. */
    public function search(Request $request): RedirectResponse
    {
        return redirect()->route('audit.index', SealedSearch::address($request->post()));
    }

    public function index(Request $request): View|RedirectResponse
    {
        if (is_string($request->query('q'))) {
            return redirect()->route('audit.index', SealedSearch::address($request->query()));
        }

        $filters = validator(SealedSearch::input($request), [
            'action' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $entries = AuditLog::query()
            // Every row falls back to the account's name, so load it up front
            // rather than firing a query per row.
            ->with(['user'])
            ->when($filters['action'] ?? null, fn (Builder $q, $action) => $q->where('action', $action))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->where(
                'created_at',
                '>=',
                LocalTime::dayStart($from),
            ))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->where(
                'created_at',
                '<=',
                LocalTime::dayEnd($to),
            ))
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.$term.'%';

                $q->where(fn (Builder $inner) => $inner->where('description', 'like', $like)
                    ->orWhere('actor_name', 'like', $like));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            // Ten rows fit one screen with the filters above, so the pager
            // takes over instead of the page scrolling.
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('audit.index', [
            'entries' => $entries,
            'filters' => $filters,
            'actions' => $this->recordedActions(),
        ]);
    }

    /**
     * Actions that actually appear in the log, so the filter never offers a value
     * that returns nothing.
     *
     * @return Collection<int, string>
     */
    private function recordedActions(): Collection
    {
        return AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');
    }
}
