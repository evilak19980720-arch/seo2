<?php

namespace App\Jobs;

use App\Models\DomainImport;
use App\Services\Domains\DomainSync;
use App\Services\Sites\SiteProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Connects the domains of a 「从域名商接入」 run a few at a time (Cloudflare zone, NS at the registrar,
 * optionally the server setup), saving progress after each domain, then queues itself for the rest,
 * so thousands of domains never hit the worker's time limit and the page shows how far it is.
 */
class ImportRegistrarDomainsJob implements ShouldQueue
{
    use Queueable;

    public const PER_RUN = 20;

    public int $tries = 1;

    public int $timeout = 850;

    public function __construct(public DomainImport $import) {}

    public function handle(DomainSync $sync, SiteProvisioner $provisioner): void
    {
        $import = $this->import->fresh();
        $account = $import?->account;
        if (! $import || ! $import->running()) {
            return;
        }
        if (! $account) {
            $import->update(['status' => 'failed', 'error' => '域名商账户已删除', 'finished_at' => now()]);

            return;
        }
        $import->update(['status' => 'running']);
        $names = array_slice((array) $import->names, $import->done, self::PER_RUN);
        foreach ($names as $name) {
            $ok = (array) $import->ok;
            $failed = (array) $import->failed;
            try {
                $res = $sync->connectFromRegistrar($name, $account);
                $line = $name.($res['changed'] ? ' → NS 已改为 ' : '（NS 已经是 ').implode(', ', (array) $res['domain']->name_servers).($res['changed'] ? '' : '）');
                if ($import->provision) {
                    try {
                        $provisioner->cloudflare($res['domain']);
                    } catch (Throwable $e) {
                        $res['domain']->recordError($e->getMessage());
                        $line .= '；接入服务器失败：'.mb_substr($e->getMessage(), 0, 200);
                    }
                }
                $ok[] = $line;
            } catch (Throwable $e) {
                $failed[] = $name.'：'.mb_substr($e->getMessage(), 0, 300);
            }
            $import->update(['done' => $import->done + 1, 'ok' => $ok, 'failed' => $failed]);
        }
        if ($import->done < $import->total) {
            self::dispatch($import);

            return;
        }
        $import->update(['status' => 'done', 'finished_at' => now()]);
        $account->forgetDomainList();
    }

    public function failed(?Throwable $e): void
    {
        $this->import->fresh()?->update(['status' => 'failed', 'error' => mb_substr((string) $e?->getMessage(), 0, 500), 'finished_at' => now()]);
    }
}
