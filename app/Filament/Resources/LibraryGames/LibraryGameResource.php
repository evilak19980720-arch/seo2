<?php

namespace App\Filament\Resources\LibraryGames;

use App\Filament\Concerns\EditableNavigation;
use App\Filament\Resources\LibraryGames\Pages\CreateLibraryGame;
use App\Filament\Resources\LibraryGames\Pages\EditLibraryGame;
use App\Filament\Resources\LibraryGames\Pages\ListLibraryGames;
use App\Models\LibraryGame;
use App\Support\Media;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** 游戏库: games shared by all sites; sites with too few reference games draw from it. */
class LibraryGameResource extends Resource
{
    use EditableNavigation;

    protected static ?string $model = LibraryGame::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = '游戏';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = '游戏';

    protected static ?string $pluralModelLabel = '游戏列表';

    public const SOURCES = ['reference' => '参考网站采集', 'ai' => 'AI 补充', 'manual' => '手动添加', 'import' => 'JSON 导入'];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->columnSpanFull()->description('保存后标记为「手动添加」，之后的采集不会再改它。游戏简介等文案在每个站生成时按站点语言单独撰写')->schema([
                TextInput::make('title')->label('游戏名称')->required()->maxLength(120)
                    ->rule(fn (?LibraryGame $record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                        if (LibraryGame::where('key', LibraryGame::keyFor((string) $value))->when($record, fn ($q) => $q->whereKeyNot($record->id))->exists()) {
                            $fail('游戏列表里已有这款游戏');
                        }
                    }),
                TextInput::make('provider')->label('供应商')->maxLength(80),
                TextInput::make('data.rtp')->label('RTP')->placeholder('96.5%'),
                TextInput::make('data.volatility')->label('波动性'),
                TextInput::make('data.max_win')->label('最高赢率')->placeholder('5000x'),
                TextInput::make('data.paylines')->label('赔付线'),
                TextInput::make('data.reels')->label('卷轴数'),
                TextInput::make('data.release_date')->label('发布日期')->placeholder('YYYY-MM-DD'),
                TagsInput::make('data.themes')->label('主题'),
                TagsInput::make('data.mechanics')->label('特色机制'),
                FileUpload::make('image')->label('封面图')->image()->disk(Media::DISK)->directory('library')->maxSize(4096),
                Toggle::make('is_active')->label('启用')->default(true)->helperText('关闭后不再分给新站，已用到的站不受影响'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                ImageColumn::make('image')->label('')->disk(Media::DISK)->square(),
                TextColumn::make('title')->label('游戏')->searchable()->sortable(),
                TextColumn::make('provider')->label('供应商')->searchable()->sortable(),
                TextColumn::make('data.rtp')->label('RTP'),
                TextColumn::make('source')->label('来源')->badge()->formatStateUsing(fn ($state) => self::SOURCES[$state] ?? $state),
                TextColumn::make('site.name')->label('来自站点')->toggleable(isToggledHiddenByDefault: true),
                ToggleColumn::make('is_active')->label('启用'),
            ])
            ->filters([
                SelectFilter::make('source')->label('来源')->options(self::SOURCES),
                SelectFilter::make('image')->label('封面')->options(['with' => '有封面', 'without' => '无封面'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'with' => $query->whereNotNull('image'),
                        'without' => $query->whereNull('image'),
                        default => $query,
                    }),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    /** Admin edits are protected from later collection. */
    public static function prepare(array $data): array
    {
        $data['key'] = LibraryGame::keyFor((string) ($data['title'] ?? ''));
        $data['source'] = 'manual';
        $data['data'] = array_filter((array) ($data['data'] ?? []), fn ($v) => filled($v));
        if (filled($data['provider'] ?? null)) {
            $data['data']['provider'] = $data['provider'];
        }

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLibraryGames::route('/'),
            'create' => CreateLibraryGame::route('/create'),
            'edit' => EditLibraryGame::route('/{record}/edit'),
        ];
    }
}
