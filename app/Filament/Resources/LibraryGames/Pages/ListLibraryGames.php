<?php

namespace App\Filament\Resources\LibraryGames\Pages;

use App\Filament\Resources\LibraryGames\LibraryGameResource;
use App\Models\LibraryGame;
use App\Services\Sites\SiteDataGenerator;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListLibraryGames extends ListRecords
{
    protected static string $resource = LibraryGameResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')->label('批量导入')->icon('heroicon-o-arrow-down-tray')
                ->schema([
                    Textarea::make('lines')->label('每行一款游戏')->rows(12)->required()
                        ->placeholder("Fortune Tiger | PG Soft | 96.81% | 中\nGates of Olympus | Pragmatic Play | 96.5% | 高")
                        ->helperText('格式：游戏名称 | 供应商 | RTP | 波动性，后三项可空。已存在的游戏会更新为这里填的信息'),
                ])
                ->action(function (array $data) {
                    $done = 0;
                    foreach (preg_split('/\R/', (string) $data['lines']) as $line) {
                        $cells = array_map('trim', explode('|', $line));
                        $title = mb_substr($cells[0] ?? '', 0, 120);
                        $key = LibraryGame::keyFor($title);
                        if (mb_strlen($key) < 3) {
                            continue;
                        }
                        $row = LibraryGame::firstOrNew(['key' => $key]);
                        $extra = array_filter([
                            'provider' => $cells[1] ?? null,
                            'rtp' => filled($cells[2] ?? null) ? SiteDataGenerator::gameFigure('rtp', $cells[2]) : null,
                            'volatility' => $cells[3] ?? null,
                        ], fn ($v) => filled($v));
                        $row->fill(['title' => $title, 'provider' => $extra['provider'] ?? $row->provider, 'data' => $extra + (array) $row->data, 'source' => 'manual', 'is_active' => true])->save();
                        $done++;
                    }
                    Notification::make()->success()->title("已导入 {$done} 款游戏")->send();
                }),
            CreateAction::make(),
        ];
    }
}
