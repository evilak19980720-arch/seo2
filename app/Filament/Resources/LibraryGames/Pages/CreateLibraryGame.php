<?php

namespace App\Filament\Resources\LibraryGames\Pages;

use App\Filament\Resources\LibraryGames\LibraryGameResource;
use Filament\Resources\Pages\CreateRecord;

class CreateLibraryGame extends CreateRecord
{
    protected static string $resource = LibraryGameResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return LibraryGameResource::prepare($data);
    }
}
