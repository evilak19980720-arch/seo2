<?php

namespace Tests\Feature;

use App\Models\GenerationTask;
use Tests\TestCase;

class TaskDurationTest extends TestCase
{
    public function test_duration_label(): void
    {
        $task = new GenerationTask(['status' => 'succeeded', 'started_at' => now()->subSeconds(725), 'finished_at' => now()]);
        $this->assertSame('12 分 05 秒', $task->durationLabel());

        $task = new GenerationTask(['status' => 'running', 'started_at' => now()->subSeconds(42)]);
        $this->assertSame('42 秒（进行中）', $task->durationLabel());

        $this->assertNull((new GenerationTask(['status' => 'queued']))->durationLabel());
    }
}
