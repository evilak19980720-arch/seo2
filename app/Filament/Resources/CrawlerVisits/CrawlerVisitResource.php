<?php

namespace App\Filament\Resources\CrawlerVisits;

use App\Filament\Concerns\EditableNavigation;
use App\Filament\Resources\CrawlerVisits\Pages\ListCrawlerVisits;
use App\Models\CrawlerVisit;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** 蜘蛛访问: every Googlebot / Bingbot request behind the dashboard's crawl counts (last 30 days). */
class CrawlerVisitResource extends Resource
{
    use EditableNavigation;

    protected static ?string $model = CrawlerVisit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static string|UnitEnum|null $navigationGroup = '站点';

    protected static ?int $navigationSort = 9;

    protected static ?string $modelLabel = '蜘蛛访问';

    protected static ?string $pluralModelLabel = '蜘蛛访问';

    public static function canCreate(): bool
    {
        return false;
    }

    /** The list, filtered to one crawler (and site), as the dashboard links it. */
    public static function urlFor(string $bot, ?int $siteId = null, ?int $days = null): string
    {
        $filters = ['bot' => ['value' => $bot]];
        if ($siteId) {
            $filters['site_id'] = ['value' => $siteId];
        }
        if ($days) {
            $filters['visited_at'] = ['from' => now()->subDays($days - 1)->toDateString()];
        }

        return static::getUrl('index', ['filters' => $filters]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('visited_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('site.domain'))
            ->columns([
                TextColumn::make('visited_at')->label('时间')->dateTime('m-d H:i:s')->sortable(),
                TextColumn::make('bot')->label('蜘蛛')->badge()->formatStateUsing(fn ($state) => ['googlebot' => 'Googlebot', 'bingbot' => 'Bingbot'][$state] ?? $state),
                IconColumn::make('verified')->label('真实')->boolean()->tooltip(fn (CrawlerVisit $r) => $r->verified ? 'IP 反查是搜索引擎' : '伪造 UA：IP 不属于搜索引擎'),
                TextColumn::make('site.domain.name')->label('站点')->placeholder('—')->searchable(),
                TextColumn::make('path')->label('访问地址')->limit(70)->tooltip(fn (CrawlerVisit $r) => $r->path)->searchable()
                    ->url(fn (CrawlerVisit $r) => $r->site?->domain ? 'https://'.$r->site->domain->name.$r->path : null, shouldOpenInNewTab: true),
                TextColumn::make('status')->label('状态码')->badge()->sortable()
                    ->color(fn (int $state) => $state >= 500 ? 'danger' : ($state >= 400 ? 'warning' : ($state >= 300 ? 'gray' : 'success'))),
                TextColumn::make('ip')->label('IP')->searchable()->copyable(),
                TextColumn::make('bytes')->label('大小')->formatStateUsing(fn (int $state) => $state >= 1024 ? round($state / 1024, 1).' KB' : $state.' B')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('user_agent')->label('User-Agent')->limit(60)->tooltip(fn (CrawlerVisit $r) => $r->user_agent)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('bot')->label('蜘蛛')->options(['googlebot' => 'Googlebot', 'bingbot' => 'Bingbot']),
                SelectFilter::make('site_id')->label('站点')->relationship('site', 'name')->searchable(),
                TernaryFilter::make('verified')->label('真实蜘蛛')->trueLabel('只看真实')->falseLabel('只看伪造'),
                SelectFilter::make('status_class')->label('状态码')->options(['2' => '2xx 正常', '3' => '3xx 跳转', '4' => '4xx 错误', '5' => '5xx 错误'])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->whereBetween('status', [(int) $data['value'] * 100, (int) $data['value'] * 100 + 99]) : $query),
                Filter::make('visited_at')->label('日期')
                    ->schema([DatePicker::make('from')->label('从'), DatePicker::make('until')->label('到')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('visited_at', '>=', $d.' 00:00:00'))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->where('visited_at', '<=', $d.' 23:59:59'))),
            ])
            ->emptyStateHeading('还没有蜘蛛访问记录')
            ->emptyStateDescription('每 10 分钟从 Nginx 访问日志读取一次，只保留最近 30 天。');
    }

    public static function getPages(): array
    {
        return ['index' => ListCrawlerVisits::route('/')];
    }
}
