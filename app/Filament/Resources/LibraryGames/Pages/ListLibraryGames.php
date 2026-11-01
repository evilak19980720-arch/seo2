<?php

namespace App\Filament\Resources\LibraryGames\Pages;

use App\Filament\Resources\LibraryGames\LibraryGameResource;
use App\Models\LibraryGame;
use App\Services\Sites\SiteDataGenerator;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use App\Services\Sites\GameLibrary;
use Illuminate\Support\Facades\Storage;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListLibraryGames extends ListRecords
{
    protected static string $resource = LibraryGameResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importFile')->label('上传 JSON 导入')->icon('heroicon-o-document-arrow-up')
                ->schema([
                    FileUpload::make('file')->label('游戏目录 JSON')->disk('local')->directory('imports')->maxSize(102400)->required()
                        ->acceptedFileTypes(['application/json', 'text/plain', 'text/json'])
                        ->helperText('采集脚本生成的 library.json（游戏、厂商和图片都在里面）。超过 100 MB 时把文件传到服务器后运行：php artisan games:import 文件路径'),
                ])
                ->action(function (array $data) {
                    @ini_set('memory_limit', '2048M');
                    $path = Storage::disk('local')->path((string) $data['file']);
                    $json = json_decode((string) @file_get_contents($path), true);
                    Storage::disk('local')->delete((string) $data['file']);
                    if (! is_array($json)) {
                        Notification::make()->danger()->title('不是有效的 JSON 文件')->send();

                        return;
                    }
                    $count = app(GameLibrary::class)->import($json);
                    Notification::make()->success()->title("导入完成：游戏 {$count['games']} 款，厂商 {$count['providers']} 家，图片 {$count['pictures']} 张")->send();
                }),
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
