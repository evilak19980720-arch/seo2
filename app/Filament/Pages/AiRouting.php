<?php

namespace App\Filament\Pages;

use App\Enums\AiPurpose;
use App\Filament\Concerns\EditableNavigation;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Services\Ai\AiManager;
use App\Support\Settings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Which AI provider (and backup) each kind of work uses. */
class AiRouting extends Page
{
    use EditableNavigation;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'AI';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'AI 用途分配';

    protected static ?string $slug = 'ai-routing';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(): void
    {
        $this->form->fill(['routes' => Settings::get('ai_routes', [])]);
    }

    public function form(Schema $schema): Schema
    {
        $providers = AiProvider::where('is_active', true)->orderBy('name')->get();
        $options = $providers->mapWithKeys(fn (AiProvider $p) => [$p->id => $p->name])->all();
        $spend = $this->monthSpend();

        return $schema->statePath('data')->components(collect(AiPurpose::cases())->map(function (AiPurpose $purpose) use ($providers, $options, $spend) {
            // Chat purposes may keep the provider's model; image and embedding models are set only here.
            $own = $purpose->modelField() !== 'model';
            $example = [AiPurpose::Image->value => 'gpt-image-1', AiPurpose::Embedding->value => 'text-embedding-3-small'][$purpose->value] ?? null;
            $hint = fn (?string $id) => $own ? '例如 '.$example : (($p = $providers->firstWhere('id', (int) $id)) && filled($p->model) ? '留空用接口里的 '.$p->model : '留空用接口里的模型');
            // The chosen provider's models for this purpose: a drop-down list that still takes any name.
            $list = fn (?string $id) => ($p = $providers->firstWhere('id', (int) $id)) ? app(AiManager::class)->models($p, $purpose) : [];
            $model = fn (string $which) => TextInput::make("routes.{$purpose->value}.{$which}_model")->label($own ? '模型' : '模型（可空）')
                ->placeholder(fn (Get $get) => $hint($get("routes.{$purpose->value}.{$which}")))
                ->datalist(fn (Get $get) => $list($get("routes.{$purpose->value}.{$which}")))
                ->helperText(fn (Get $get) => filled($get("routes.{$purpose->value}.{$which}")) ? '点输入框可从这个接口的模型里选，也能手填' : null)
                ->required(fn (Get $get) => $own && filled($get("routes.{$purpose->value}.{$which}")));
            // Picking a provider fills the model with its first fitting one (a chat purpose may stay empty to use the provider's own).
            $fill = fn (string $which) => function ($state, Set $set) use ($purpose, $which, $own, $list, $providers) {
                $first = $list($state)[0] ?? null;
                $p = $providers->firstWhere('id', (int) $state);
                $set("routes.{$purpose->value}.{$which}_model", $own ? $first : ($p?->model ?: $first));
            };

            return Section::make($purpose->getLabel())->key('purpose-'.$purpose->value)
                ->description($purpose->description().'　本月花费 $'.number_format($spend[$purpose->value] ?? 0, 2))
                ->headerActions($purpose === AiPurpose::Image ? [
                    Action::make('testImage')->label('测试图片生成')->icon(Heroicon::OutlinedPhoto)
                        ->requiresConfirmation()->modalDescription('用填好的主接口和备用接口各画一张小图（会按图片价格计费一次），不用先保存')
                        ->action(fn () => $this->testImages((array) ($this->data['routes']['image'] ?? []))),
                ] : [])
                ->columns(2)
                ->schema([
                    Select::make("routes.{$purpose->value}.primary")->label('主接口')->options($options)->placeholder('未分配（用默认接口）')->live()
                        ->afterStateUpdated($fill('primary')),
                    $model('primary'),
                    Select::make("routes.{$purpose->value}.fallback")->label('备用接口')->options($options)->placeholder('无')->live()
                        ->afterStateUpdated($fill('fallback'))
                        ->helperText('主接口出错、超时或超出月预算时自动改用'),
                    $model('fallback'),
                ]);
        })->all());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('保存')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $routes = [];
        foreach (AiPurpose::cases() as $purpose) {
            $row = (array) ($this->form->getState()['routes'][$purpose->value] ?? []);
            $routes[$purpose->value] = [
                'primary' => filled($row['primary'] ?? null) ? (int) $row['primary'] : null,
                'primary_model' => trim((string) ($row['primary_model'] ?? '')) ?: null,
                'fallback' => filled($row['fallback'] ?? null) ? (int) $row['fallback'] : null,
                'fallback_model' => trim((string) ($row['fallback_model'] ?? '')) ?: null,
            ];
        }
        Settings::set('ai_routes', $routes);
        Notification::make()->success()->title('已保存')->send();
    }

    protected function testImages(array $row): void
    {
        $lines = [];
        foreach (['primary' => '主接口', 'fallback' => '备用接口'] as $which => $label) {
            $provider = filled($row[$which] ?? null) ? AiProvider::find((int) $row[$which]) : null;
            $model = trim((string) ($row["{$which}_model"] ?? ''));
            if (! $provider) {
                continue;
            }
            try {
                $result = $model === '' ? 'FAIL: 没填图片模型' : app(AiManager::class)->testImage($provider, $model);
            } catch (\Throwable $e) {
                $result = 'FAIL: '.AiManager::reason($e);
            }
            $lines[] = $label.' '.$provider->name.'：'.$result;
        }
        if ($lines === []) {
            Notification::make()->warning()->title('先选图片生成的主接口')->send();

            return;
        }
        $ok = collect($lines)->every(fn ($l) => str_contains($l, 'OK: '));
        Notification::make()->{$ok ? 'success' : 'danger'}()->title($ok ? '图片生成正常' : '图片生成测试失败')->body(implode("\n", $lines).($this->unsavedImageRoute($row) ? "\n注意：测试用的是页面上填的内容，还没保存，点「保存」后生成站点才会用它" : ''))->persistent(! $ok)->send();
    }

    protected function unsavedImageRoute(array $row): bool
    {
        $saved = (array) (Settings::get('ai_routes', [])['image'] ?? []);
        foreach (['primary', 'primary_model', 'fallback', 'fallback_model'] as $key) {
            if (trim((string) ($row[$key] ?? '')) !== trim((string) ($saved[$key] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, float> this month's AI cost per purpose */
    protected function monthSpend(): array
    {
        return AiUsageLog::where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('purpose, sum(cost) as total')->groupBy('purpose')->pluck('total', 'purpose')
            ->groupBy(fn ($total, $purpose) => AiPurpose::forCall((string) $purpose)->value, preserveKeys: true)
            ->map(fn ($group) => (float) $group->sum())->all();
    }
}
