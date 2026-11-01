<?php

namespace App\Console\Commands;

use App\Services\Install\ServerConfig;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Prints the generated server configuration so deploy/install.sh can write it to disk. */
class ServerConfigCommand extends Command
{
    protected $signature = 'app:server-config {type : nginx|supervisor|cron}';

    protected $description = '输出 Nginx / Supervisor / crontab 配置';

    public function handle(): int
    {
        $config = match ($this->argument('type')) {
            'nginx' => ServerConfig::nginx(),
            'supervisor' => ServerConfig::supervisor(),
            'cron' => ServerConfig::crontab(),
            default => null,
        };
        if ($config === null) {
            $this->error('类型只能是 nginx、supervisor 或 cron');

            return self::FAILURE;
        }
        $this->output->getOutput()->writeln($config, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
