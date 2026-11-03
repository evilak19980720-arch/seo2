<?php

namespace App\Filament\Resources\Domains;

use App\Filament\Concerns\EditableNavigation;
use App\Filament\Resources\Domains\Pages\EditDomain;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Filament\Resources\Domains\Pages\ManageDnsRecords;
use App\Jobs\ImportRegistrarDomainsJob;
use App\Models\Domain;
use App\Models\DomainImport;
use App\Models\RegistrarAccount;
use App\Services\Domains\DomainSync;
use App\Services\Integrations\Cloudflare;
use App\Services\Sites\SiteProvisioner;
use App\Support\Settings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;
use UnitEnum;

class DomainResource extends Resource
{
    /** Above this many domains the modal takes them all without listing check boxes. */
    public const LIST_LIMIT = 100;

    use EditableNavigation;

    protected static ?string $model = Domain::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = '站点';

    protected static ?string $modelLabel = '域名';

    protected static ?string $pluralModelLabel = '域名管理';

    protected static ?int $navigationSort = 2;

    public const CF_STATUS = ['active' => '已生效', 'pending' => '待修改 NS', 'missing' => 'CF 中已删除'];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('域名')->columns(2)->schema([
                TextInput::make('name')->label('域名')->disabled(),
                TextInput::make('ip')->label('一键接入使用的 IP')->ip()->placeholder('默认使用服务器公网 IP'),
            ]),
            Section::make('状态')->columns(3)->schema([
                TextInput::make('cf_zone_id')->label('Cloudflare Zone ID')->disabled(),
                TextInput::make('cf_ssl_status')->label('SSL 模式')->disabled(),
                TextInput::make('gsc_status')->label('Search Console')->disabled(),
                Textarea::make('last_error')->label('最近错误')->disabled()->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->emptyStateHeading('还没有域名')
            ->emptyStateDescription('点击右上角「从 Cloudflare 同步」拉取 Cloudflare 账号下的全部域名。')
            ->columns([
                TextColumn::make('name')->label('域名')->searchable()->sortable()->copyable(),
                TextColumn::make('cf_status')->label('Cloudflare')->badge()
                    ->formatStateUsing(fn (?string $state) => self::CF_STATUS[$state] ?? '未接入')
                    ->color(fn (?string $state) => match ($state) {
                        'active' => 'success', 'pending' => 'warning', 'missing' => 'danger', default => 'gray',
                    })
                    ->description(fn (Domain $r) => $r->cf_status === 'pending' ? implode(' / ', $r->name_servers ?? []) : null),
                TextColumn::make('registrarAccount.provider')->label('域名商')->placeholder('—')->toggleable()
                    ->formatStateUsing(fn (Domain $r) => $r->registrarAccount?->label()),
                TextColumn::make('site.name')->label('绑定网站')->placeholder('未绑定'),
                TextColumn::make('cf_ssl_status')->label('SSL')->placeholder('—')->badge()->color('gray'),
                TextColumn::make('gsc_status')->label('Search Console')->badge()->color(fn ($state) => match ($state) {
                    'verified' => 'success', 'pending' => 'warning', 'failed' => 'danger', default => 'gray',
                }),
                TextColumn::make('cf_synced_at')->label('同步时间')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('bound')->label('绑定网站')->trueLabel('已绑定')->falseLabel('未绑定')
                    ->queries(true: fn ($query) => $query->whereHas('site'), false: fn ($query) => $query->whereDoesntHave('site')),
                SelectFilter::make('cf_status')->label('Cloudflare 状态')->options(self::CF_STATUS),
                SelectFilter::make('registrar_account_id')->label('域名商账户')->options(fn () => RegistrarAccount::orderBy('id')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])->all()),
            ])
            ->recordActions([
                Action::make('dns')->label('解析')->icon(Heroicon::OutlinedListBullet)
                    ->url(fn (Domain $record) => self::getUrl('dns', ['record' => $record]))
                    ->visible(fn (Domain $record) => filled($record->cf_zone_id) && $record->cf_status !== 'missing'),
                Action::make('registrarNs')->label('NS 改到 Cloudflare')->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->visible(fn (Domain $record) => $record->cf_status === 'pending' && self::registrarAccounts())
                    ->modalDescription('在域名商那里把这个域名的 DNS 服务器改成 Cloudflare 分配的 NS。')
                    ->schema(fn (Domain $record) => [
                        Select::make('account')->label('域名商账户')->options(self::registrarAccounts())->required()->native(false)
                            ->default($record->registrar_account_id ?: array_key_first(self::registrarAccounts())),
                    ])
                    ->action(function (array $data, Domain $record) {
                        try {
                            $res = app(DomainSync::class)->connectFromRegistrar($record->name, RegistrarAccount::findOrFail((int) $data['account']));
                            Notification::make()->success()->title($res['changed'] ? 'NS 已改为 '.implode(', ', (array) $res['domain']->name_servers) : 'NS 已经指向 Cloudflare，等待生效')->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                        }
                    }),
                Action::make('provision')->label('一键接入')->icon(Heroicon::OutlinedBolt)
                    ->requiresConfirmation()->modalDescription('@ 和 www 解析到服务器（开启代理，替换原有的 A/AAAA/CNAME 记录）、SSL Full (strict)、签发源站证书。')
                    ->action(fn (Domain $record) => self::provision(collect([$record]))),
                EditAction::make()->label('编辑'),
                self::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::bulkDnsAction(),
                    BulkAction::make('provision')->label('批量一键接入')->icon(Heroicon::OutlinedBolt)
                        ->requiresConfirmation()->modalDescription('对选中域名：@ 和 www 解析到服务器（开启代理）、SSL Full (strict)、签发源站证书。')
                        ->action(fn (Collection $records) => self::provision($records)),
                    self::bulkDeleteAction(),
                ]),
            ]);
    }

    public static function syncAction(): Action
    {
        return Action::make('sync')->label('从 Cloudflare 同步')->icon(Heroicon::OutlinedArrowPath)
            ->action(function () {
                try {
                    $r = app(DomainSync::class)->pull();
                    Notification::make()->success()->title("同步完成：新增 {$r['added']}，更新 {$r['updated']}".($r['missing'] ? "，{$r['missing']} 个已从 Cloudflare 删除" : ''))->send();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('同步失败：'.$e->getMessage())->send();
                }
            });
    }

    /**
     * Domains of a registrar account that are not yet active in Cloudflare (cached
     * for 10 minutes: the modal re-renders on every click).
     *
     * @return array<string, string>
     */
    public static function registrarDomains(?int $accountId): array
    {
        $account = $accountId ? RegistrarAccount::find($accountId) : null;
        if (! $account) {
            return [];
        }
        try {
            $names = Cache::remember(self::registrarCacheKey($account), 600, function () use ($account) {
                $names = $account->registrar()->listDomains();
                $account->update(['domain_count' => count($names), 'checked_at' => now(), 'last_error' => null]);

                return $names;
            });
        } catch (Throwable $e) {
            $account->update(['checked_at' => now(), 'last_error' => $e->getMessage()]);

            return [];
        }
        $have = Domain::where('cf_status', 'active')->pluck('name')->flip();

        return collect($names)->reject(fn ($d) => isset($have[$d]))->sort()->mapWithKeys(fn ($d) => [$d => $d])->all();
    }

    protected static function registrarCacheKey(RegistrarAccount $account): string
    {
        return $account->domainListCacheKey();
    }

    /** @return array<int, string> active accounts, id => label */
    public static function registrarAccounts(): array
    {
        return RegistrarAccount::where('is_active', true)->orderBy('id')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])->all();
    }

    /** Registrar domains: add to Cloudflare, point the NS there, optionally connect them to the server. */
    public static function registrarAction(): Action
    {
        return Action::make('registrar')->label('从域名商接入')->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalDescription('选中的域名会添加到 Cloudflare，并在域名商那里把 DNS 服务器（NS）改成 Cloudflare 分配的 NS。NS 生效一般几分钟到几小时，生效前显示「待修改 NS」，生效后自动签发证书。')
            ->modalWidth('3xl')
            ->schema([
                Select::make('account')->label('域名商账户')->options(fn () => self::registrarAccounts())->required()->native(false)
                    ->default(fn () => array_key_first(self::registrarAccounts()))
                    ->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('domains', array_keys(self::registrarDomains((int) $state))))
                    ->helperText(fn () => self::registrarAccounts() ? null : '还没有域名商账户，请先在「域名商账户」添加'),
                // A long list of check boxes makes the page crawl: by default every listed domain is taken without showing them.
                Toggle::make('all')->label(fn (Get $get) => '接入账户里全部未生效的域名（'.count(self::registrarDomains((int) $get('account'))).' 个）')
                    ->default(fn () => count(self::registrarDomains((int) array_key_first(self::registrarAccounts()))) > self::LIST_LIMIT)->live()
                    ->helperText('关掉后可以逐个勾选。'),
                CheckboxList::make('domains')->label('账户里的域名')->hidden(fn (Get $get) => (bool) $get('all'))
                    ->options(fn (Get $get) => self::registrarDomains((int) $get('account')))
                    ->default(fn () => array_keys(self::registrarDomains((int) array_key_first(self::registrarAccounts()))))
                    ->bulkToggleable()->searchable()->columns(2)
                    ->helperText(function (Get $get) {
                        $account = RegistrarAccount::find((int) $get('account'));

                        return $account?->last_error ? '读取失败：'.$account->last_error : '默认全选。已在 Cloudflare 生效的域名不列出。';
                    }),
                Textarea::make('more')->label('或直接填写（每行一个）')->rows(3),
                Toggle::make('provision')->label('同时一键接入服务器')->default(true)
                    ->helperText('@ 和 www 解析到服务器（开启代理）、SSL Full (strict)、签发源站证书'),
            ])
            ->action(function (array $data) {
                $account = RegistrarAccount::find((int) ($data['account'] ?? 0));
                $picked = ! empty($data['all']) ? array_keys(self::registrarDomains($account?->id)) : (array) ($data['domains'] ?? []);
                $names = collect($picked)->merge(preg_split('/[\s,]+/', (string) ($data['more'] ?? ''), -1, PREG_SPLIT_NO_EMPTY))
                    ->map(fn ($n) => Domain::normalize($n))->unique()->values();
                if (! $account || $names->isEmpty()) {
                    Notification::make()->warning()->title($account ? '没有选择域名' : '请选择域名商账户')->send();

                    return;
                }
                self::connect($account, $names->all(), (bool) ($data['provision'] ?? false));
            });
    }

    /**
     * The domains are connected in the background (thousands take a long time); the list page shows the progress.
     *
     * @param  array<int, string>  $names
     */
    protected static function connect(RegistrarAccount $account, array $names, bool $provision): void
    {
        $import = DomainImport::create(['registrar_account_id' => $account->id, 'names' => array_values($names), 'provision' => $provision, 'total' => count($names), 'ok' => [], 'failed' => []]);
        ImportRegistrarDomainsJob::dispatch($import);
        Notification::make()->success()->title('已开始在后台接入 '.count($names).' 个域名')->body('进度显示在本页顶部，可以关掉页面，接入不会中断。')->send();
    }

    public static function addAction(): Action
    {
        return Action::make('add')->label('添加域名')->icon(Heroicon::OutlinedPlus)
            ->modalDescription('域名会添加到 Cloudflare 账号；添加后把域名注册商处的 NS 改为 Cloudflare 提供的 NS。')
            ->schema([Textarea::make('domains')->label('域名（每行一个）')->rows(8)->required()])
            ->action(function (array $data) {
                $ok = [];
                $failed = [];
                foreach (preg_split('/[\s,]+/', $data['domains'], -1, PREG_SPLIT_NO_EMPTY) as $name) {
                    try {
                        $domain = app(DomainSync::class)->add($name);
                        $ok[] = $domain->name.'（NS：'.implode(', ', $domain->name_servers ?? []).'）';
                    } catch (Throwable $e) {
                        $failed[] = "{$name}：{$e->getMessage()}";
                    }
                }
                if ($ok) {
                    Notification::make()->success()->title('已添加 '.count($ok).' 个')->body(implode("\n", $ok))->persistent()->send();
                }
                if ($failed) {
                    Notification::make()->danger()->title(count($failed).' 个失败')->body(implode("\n", $failed))->persistent()->send();
                }
            });
    }

    protected static function deleteAction(): Action
    {
        return Action::make('delete')->label('删除')->icon(Heroicon::OutlinedTrash)->color('danger')
            ->disabled(fn (Domain $record) => $record->site()->exists())
            ->tooltip(fn (Domain $record) => $record->site()->exists() ? '已绑定网站，不能删除' : null)
            ->requiresConfirmation()
            ->schema([Toggle::make('delete_zone')->label('同时从 Cloudflare 删除这个域名')->helperText('不可恢复；不勾选则只从平台移除，下次同步会再出现')])
            ->action(function (array $data, Domain $record) {
                try {
                    app(DomainSync::class)->remove($record, (bool) ($data['delete_zone'] ?? false));
                    Notification::make()->success()->title("已删除 {$record->name}")->send();
                } catch (Throwable $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    protected static function bulkDeleteAction(): BulkAction
    {
        return BulkAction::make('delete')->label('批量删除')->icon(Heroicon::OutlinedTrash)->color('danger')
            ->requiresConfirmation()->modalDescription('已绑定网站的域名会被跳过。')
            ->schema([Toggle::make('delete_zone')->label('同时从 Cloudflare 删除这些域名')->helperText('不可恢复')])
            ->action(function (array $data, Collection $records) {
                $done = 0;
                $errors = [];
                foreach ($records as $domain) {
                    try {
                        app(DomainSync::class)->remove($domain, (bool) ($data['delete_zone'] ?? false));
                        $done++;
                    } catch (Throwable $e) {
                        $errors[] = $e->getMessage();
                    }
                }
                Notification::make()->{$errors ? 'warning' : 'success'}()->title("已删除 {$done} 个")->body(implode("\n", $errors) ?: null)->send();
            });
    }

    /** Fields shared by the DNS page and the bulk DNS action. */
    public static function dnsFields(bool $bulk = false): array
    {
        return [
            Select::make('type')->label('类型')->required()->default('A')->live()
                ->options(array_combine($types = ['A', 'AAAA', 'CNAME', 'TXT', 'MX', 'NS', 'CAA'], $types)),
            TextInput::make('name')->label('主机记录')->required()->default('@')
                ->helperText($bulk ? '@ 表示根域名，www 表示 www.域名；会应用到每个选中的域名' : '@ 表示根域名'),
            TextInput::make('content')->label('记录值')->required()
                ->default(fn () => Settings::get('server_ip') ?: config('platform.server_ip'))
                ->helperText(fn (Get $get) => match ($get('type')) {
                    'A' => 'IPv4 地址', 'AAAA' => 'IPv6 地址', 'CNAME' => $bulk ? '目标域名；填 @ 表示指向各自的根域名' : '目标域名',
                    'MX' => '邮件服务器', default => null,
                }),
            Select::make('ttl')->label('TTL')->default(1)->options([1 => '自动', 60 => '1 分钟', 300 => '5 分钟', 3600 => '1 小时', 86400 => '1 天']),
            TextInput::make('priority')->label('优先级')->numeric()->default(10)->visible(fn (Get $get) => $get('type') === 'MX'),
            Toggle::make('proxied')->label('开启 Cloudflare 代理（橙色云）')->default(true)
                ->visible(fn (Get $get) => in_array($get('type'), ['A', 'AAAA', 'CNAME'], true)),
        ];
    }

    protected static function bulkDnsAction(): BulkAction
    {
        return BulkAction::make('dns')->label('批量设置解析')->icon(Heroicon::OutlinedListBullet)
            ->modalDescription('A / AAAA / CNAME 会替换同名的全部 A / AAAA / CNAME 旧记录；TXT、MX 等会新增。')
            ->schema(self::dnsFields(bulk: true))
            ->action(function (array $data, Collection $records) {
                $cf = new Cloudflare;
                $done = 0;
                $errors = [];
                foreach ($records as $domain) {
                    try {
                        if (! $domain->cf_zone_id || $domain->cf_status === 'missing') {
                            throw new \RuntimeException('不在 Cloudflare 中');
                        }
                        $record = array_merge($data, [
                            'name' => $domain->fqdn($data['name']),
                            'content' => $data['type'] === 'CNAME' && trim($data['content']) === '@' ? $domain->name : $data['content'],
                        ]);
                        in_array($data['type'], ['A', 'AAAA', 'CNAME'], true)
                            ? $cf->upsertRecord($domain->cf_zone_id, $data['type'], $record['name'], $record['content'], (bool) ($data['proxied'] ?? false), (int) $data['ttl'])
                            : $cf->createRecord($domain->cf_zone_id, $record);
                        $done++;
                    } catch (Throwable $e) {
                        $errors[] = "{$domain->name}：{$e->getMessage()}";
                    }
                }
                Notification::make()->{$errors ? 'warning' : 'success'}()->title("已设置 {$done} 个域名")->body(implode("\n", $errors) ?: null)->persistent((bool) $errors)->send();
            });
    }

    protected static function provision(Collection|\Illuminate\Support\Collection $domains): void
    {
        $done = 0;
        $errors = [];
        foreach ($domains as $domain) {
            try {
                app(SiteProvisioner::class)->cloudflare($domain);
                $done++;
            } catch (Throwable $e) {
                $domain->recordError($e->getMessage());
                $errors[] = "{$domain->name}：{$e->getMessage()}";
            }
        }
        Notification::make()->{$errors ? 'warning' : 'success'}()->title("已接入 {$done} 个域名")->body(implode("\n", $errors) ?: null)->persistent((bool) $errors)->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDomains::route('/'),
            'edit' => EditDomain::route('/{record}/edit'),
            'dns' => ManageDnsRecords::route('/{record}/dns'),
        ];
    }
}
