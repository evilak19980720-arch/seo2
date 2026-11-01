<?php

namespace App\Filament\Resources\RegistrarAccounts\Pages;

use App\Filament\Resources\RegistrarAccounts\RegistrarAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageRegistrarAccounts extends ManageRecords
{
    protected static string $resource = RegistrarAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('添加账户')->mutateDataUsing(fn (array $data) => RegistrarAccountResource::toRecord($data))];
    }
}
