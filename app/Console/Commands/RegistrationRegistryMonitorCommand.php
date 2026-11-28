<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RegistrationRegistryMonitoring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class RegistrationRegistryMonitorCommand extends Command
{
    protected $signature = 'registry:monitor {--notify : Send aggregate database notices if enabled}';
    protected $description = 'Check local registration evidence and expiry dates without changing access';

    public function handle(RegistrationRegistryMonitoring $monitor): int
    {
        if (!$monitor->available()) {
            $this->warn('Registry monitoring is disabled.');
            return self::FAILURE;
        }
        $summary=$monitor->summary();
        $this->line(json_encode($summary,JSON_THROW_ON_ERROR));
        Log::info('Registry monitoring (local data only)',$summary);
        $count=$this->option('notify') ? $monitor->notifyAdministrators($summary) : 0;
        $this->info('Database notices created: '.$count);
        return self::SUCCESS;
    }
}
