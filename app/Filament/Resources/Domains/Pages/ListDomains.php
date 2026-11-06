<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Domains\Widgets\DomainImportProgress;
use Filament\Resources\Pages\ListRecords;

class ListDomains extends ListRecords
{
    protected static string $resource = DomainResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DomainResource::syncAction(),
            DomainResource::registrarAction(),
            DomainResource::addAction(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [DomainImportProgress::class];
    }
}
