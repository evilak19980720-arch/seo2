<?php

namespace App\Filament\Resources\LibraryProviders;

use App\Filament\Concerns\EditableNavigation;
use App\Filament\Resources\LibraryProviders\Pages\ManageLibraryProviders;
use App\Models\LibraryGame;
use App\Models\LibraryProvider;
use App\Support\Media;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** 厂商库: providers of the game library; sites that draw library games get these providers' pages. */
class LibraryProviderResource extends Resource
{
    use EditableNavigation;

    protected static ?string $model = LibraryProvider::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = '游戏';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = '厂商';

    protected static ?string $pluralModelLabel = '厂商列表';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('厂商名称')->required()->maxLength(80),
            TextInput::make('data.founded')->label('成立年份'),
            TextInput::make('data.owner')->label('所有者'),
            FileUpload::make('logo')->label('LOGO')->image()->disk(Media::DISK)->directory('library')->maxSize(2048),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                ImageColumn::make('logo')->label('')->disk(Media::DISK),
                TextColumn::make('name')->label('厂商')->searchable()->sortable(),
                TextColumn::make('data.founded')->label('成立年份'),
                TextColumn::make('library_games')->label('游戏列表里的游戏')
                    ->state(fn (LibraryProvider $r) => LibraryGame::where('provider', $r->name)->count()),
            ])
            ->recordActions([EditAction::make()->mutateDataUsing(fn (array $data) => $data + ['key' => LibraryGame::keyFor((string) $data['name']), 'source' => 'manual'])])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageLibraryProviders::route('/')];
    }
}
