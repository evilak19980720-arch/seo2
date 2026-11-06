@php($imports = $this->imports())
<x-filament-widgets::widget>
    @if ($imports->isNotEmpty())
        <div @if ($imports->contains(fn ($i) => $i->running())) wire:poll.3s @endif style="display:flex;flex-direction:column;gap:.75rem">
            @foreach ($imports as $import)
                @php($pct = $import->total ? (int) floor($import->done * 100 / $import->total) : 100)
                @php($failed = (array) $import->failed)
                <x-filament::section compact>
                    <x-slot name="heading">
                        从域名商接入{{ $import->account ? '（'.$import->account->label().'）' : '' }}：
                        @if ($import->stalled())
                            <span style="color:var(--danger-600)">已经 20 分钟没有进展，请检查队列进程（Supervisor 里的 queue:work）是否在运行</span>
                        @elseif ($import->status === 'queued')
                            排队中
                        @elseif ($import->status === 'running')
                            进行中
                        @elseif ($import->status === 'failed')
                            <span style="color:var(--danger-600)">中断：{{ $import->error }}</span>
                        @else
                            已完成
                        @endif
                    </x-slot>
                    @unless ($import->running())
                        <x-slot name="afterHeader">
                            <x-filament::link tag="button" wire:click="dismiss({{ $import->id }})" size="sm" color="gray">不再显示</x-filament::link>
                        </x-slot>
                    @endunless
                    <div style="display:flex;flex-direction:column;gap:.5rem;font-size:.875rem">
                        <div style="height:.5rem;width:100%;overflow:hidden;border-radius:9999px;background:color-mix(in oklab, var(--gray-400) 30%, transparent)">
                            <div style="height:.5rem;border-radius:9999px;width:{{ $pct }}%;background:var({{ $failed ? '--warning-500' : '--primary-500' }});transition:width .5s"></div>
                        </div>
                        <div>
                            {{ $import->done }} / {{ $import->total }}（{{ $pct }}%）· 成功 {{ count((array) $import->ok) }} · 失败 {{ count($failed) }}
                            @if ($import->provision) · 同时接入服务器 @endif
                            · 开始于 {{ $import->created_at->format('m-d H:i') }}
                        </div>
                        @if ($failed)
                            <details>
                                <summary style="cursor:pointer;color:var(--danger-600)">查看失败的域名</summary>
                                <ul style="margin-top:.25rem;max-height:12rem;overflow-y:auto;list-style:disc;padding-inline-start:1.25rem">
                                    @foreach ($failed as $line)
                                        <li>{{ $line }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </div>
                </x-filament::section>
            @endforeach
        </div>
    @endif
</x-filament-widgets::widget>
