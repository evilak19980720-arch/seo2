<?php

namespace App\Filament\Resources\LibraryGames\Pages;

use App\Filament\Resources\LibraryGames\LibraryGameResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLibraryGame extends EditRecord
{
    protected static string $resource = LibraryGameResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Fields of the stored data the form does not show (types, devices…) are kept.
        $data = LibraryGameResource::prepare($data);
        $data['data'] = $data['data'] + array_diff_key((array) $this->record->data, array_flip(['rtp', 'volatility', 'max_win', 'paylines', 'reels', 'release_date', 'themes', 'mechanics', 'provider']));

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
