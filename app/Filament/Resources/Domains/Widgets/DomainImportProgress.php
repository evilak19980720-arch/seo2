<?php

namespace App\Filament\Resources\Domains\Widgets;

use App\Models\DomainImport;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/** Progress of the background 「从域名商接入」 runs, on top of the domain list (refreshes itself while one runs). */
class DomainImportProgress extends Widget
{
    protected string $view = 'filament.widgets.domain-import-progress';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** Runs still going, and the ones finished in the last day. */
    public function imports(): Collection
    {
        return DomainImport::with('account')
            ->where(fn ($q) => $q->whereIn('status', ['queued', 'running'])->orWhere('finished_at', '>=', now()->subDay()))
            ->latest('id')->limit(3)->get();
    }

    public function dismiss(int $id): void
    {
        DomainImport::whereKey($id)->whereNotIn('status', ['queued', 'running'])->update(['finished_at' => now()->subDays(2)]);
    }

    public static function canView(): bool
    {
        return DomainImport::query()->exists();
    }
}
