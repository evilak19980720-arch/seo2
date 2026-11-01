<?php

namespace App\Filament\Resources\LibraryProviders\Pages;

use App\Filament\Resources\LibraryProviders\LibraryProviderResource;
use App\Models\LibraryGame;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLibraryProviders extends ManageRecords
{
    protected static string $resource = LibraryProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->mutateDataUsing(fn (array $data) => $data + ['key' => LibraryGame::keyFor((string) $data['name']), 'source' => 'manual'])];
    }
}
