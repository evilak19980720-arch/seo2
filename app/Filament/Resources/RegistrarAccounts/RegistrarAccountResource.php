<?php

namespace App\Filament\Resources\RegistrarAccounts;

use App\Filament\Concerns\EditableNavigation;
use App\Filament\Resources\RegistrarAccounts\Pages\ManageRegistrarAccounts;
use App\Models\RegistrarAccount;
use App\Services\Registrars\Registrars;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Throwable;
use UnitEnum;

/** 域名商账户: registrar API accounts whose domains 域名管理 can add to Cloudflare and point there. */
class RegistrarAccountResource extends Resource
{
    use EditableNavigation;

    protected static ?string $model = RegistrarAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = '站点';

    protected static ?string $modelLabel = '域名商账户';

    protected static ?string $pluralModelLabel = '域名商账户';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        $groups = [];
        foreach (Registrars::PROVIDERS as $key => $provider) {
            $fields = [Text::make($provider['hint'])->columnSpanFull()];
            foreach ($provider['fields'] as $field => $spec) {
                $input = TextInput::make($field)->label($spec['label'])->required($spec['required'] ?? true)->helperText($spec['hint'] ?? null);
                $fields[] = ($spec['secret'] ?? false) ? $input->password()->revealable() : $input;
            }
            // Each registrar keeps its fields under its own key; saving keeps only the chosen one.
            $groups[] = Group::make($fields)->statePath("credentials_by.{$key}")->columns(2)->columnSpanFull()
                ->visible(fn (Get $get) => $get('provider') === $key);
        }

        return $schema->columns(2)->components([
            Select::make('provider')->label('域名商')->options(Registrars::options())->required()->live()->native(false),
            TextInput::make('name')->label('备注名')->placeholder('例如：主账户')->maxLength(80),
            ...$groups,
            Toggle::make('is_active')->label('启用')->default(true),
        ]);
    }

    /** Form data → model attributes. */
    public static function toRecord(array $data): array
    {
        $data['credentials'] = array_filter((array) ($data['credentials_by'][$data['provider']] ?? []), fn ($v) => $v !== null && $v !== '');
        unset($data['credentials_by']);
        $data['name'] = filled($data['name'] ?? null) ? $data['name'] : (Registrars::options()[$data['provider']] ?? $data['provider']);

        return $data;
    }

    /** Model attributes → form data. */
    public static function toForm(array $data, RegistrarAccount $record): array
    {
        return $data + ['credentials_by' => [$record->provider => (array) $record->credentials]];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading('还没有域名商账户')
            ->emptyStateDescription('添加 NameSilo、GoDaddy、Namecheap 等账户的 API 信息后，在「域名管理」可一键把域名加到 Cloudflare 并改好 NS。')
            ->columns([
                TextColumn::make('provider')->label('域名商')->badge()->formatStateUsing(fn (string $state) => Registrars::options()[$state] ?? $state),
                TextColumn::make('name')->label('备注名')->searchable(),
                TextColumn::make('domain_count')->label('账户里的域名')->placeholder('—'),
                TextColumn::make('domains_count')->label('已接入平台')->counts('domains'),
                TextColumn::make('checked_at')->label('最近检查')->since()->placeholder('从未'),
                TextColumn::make('last_error')->label('最近错误')->limit(60)->tooltip(fn (RegistrarAccount $r) => $r->last_error)->placeholder('—')->color('danger'),
                ToggleColumn::make('is_active')->label('启用'),
            ])
            ->filters([SelectFilter::make('provider')->label('域名商')->options(Registrars::options())])
            ->recordActions([
                Action::make('test')->label('测试连接')->icon(Heroicon::OutlinedSignal)
                    ->action(function (RegistrarAccount $record) {
                        try {
                            $count = count($record->registrar()->listDomains());
                            $record->update(['domain_count' => $count, 'checked_at' => now(), 'last_error' => null]);
                            Notification::make()->success()->title("连接正常，账户里有 {$count} 个域名")->send();
                        } catch (Throwable $e) {
                            $record->update(['checked_at' => now(), 'last_error' => $e->getMessage()]);
                            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                        }
                    }),
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, RegistrarAccount $record) => self::toForm($data, $record))
                    ->mutateDataUsing(fn (array $data) => self::toRecord($data)),
                DeleteAction::make()->modalDescription('只删除平台里保存的 API 信息，不影响域名商和 Cloudflare 里的域名。'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageRegistrarAccounts::route('/')];
    }
}
