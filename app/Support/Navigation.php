<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;

/**
 * Sidebar definition. Replaces SNEAT's static verticalMenu.json.
 *
 * CRMS has one account, which may open every page, so nothing is filtered by
 * permission: an item is left out only when its route does not exist.
 */
class Navigation
{
    /**
     * @return list<array{header: string|null, items: list<array<string, mixed>>}>
     */
    public static function sections(): array
    {
        $sections = [
            [
                'header' => null,
                'items' => [
                    self::item('Dashboard', 'dashboard', 'bx-home-smile'),
                ],
            ],
            [
                'header' => 'Digitization',
                'items' => [
                    self::item('New Document', 'documents.create', 'bx-scan'),
                    self::item('Saved Records', 'records.index', 'bx-folder-open'),
                ],
            ],
            [
                'header' => 'History',
                'items' => [
                    self::item('Audit Log', 'audit.index', 'bx-history'),
                ],
            ],
            [
                'header' => 'System',
                'items' => [
                    self::item('OCR Workspace', 'ocr.index', 'bx-brain'),
                    self::item('Template Builder', 'templates.index', 'bx-layout'),
                ],
            ],
        ];

        // Drop items whose route does not exist, then any section left empty.
        return collect($sections)
            ->map(fn (array $section) => [
                ...$section,
                'items' => array_values(array_filter($section['items'], fn ($item) => $item['visible'])),
            ])
            ->filter(fn (array $section) => $section['items'] !== [])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(string $label, string $route, string $icon): array
    {
        return [
            'label' => $label,
            'route' => $route,
            'icon' => $icon,
            'visible' => Route::has($route),
            'active' => self::isActive($route),
            'badge' => null,
        ];
    }

    /**
     * A nav item is active for its own route and any nested route beneath it,
     * so `records.show` still highlights "Saved Records".
     */
    private static function isActive(string $route): bool
    {
        $current = Route::currentRouteName() ?? '';
        $prefix = str_contains($route, '.')
            ? substr($route, 0, strrpos($route, '.'))
            : $route;

        return $current === $route || str_starts_with($current, $prefix.'.');
    }
}
