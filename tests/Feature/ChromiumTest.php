<?php

namespace Tests\Feature;

use App\Support\Chromium;
use Tests\TestCase;

class ChromiumTest extends TestCase
{
    public function test_renderer_failure_is_reported_without_waiting_for_timeout(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The fake browser executable requires a POSIX shell.');
        }
        $bin = $this->tmp.'/fake-chromium';
        file_put_contents($bin, "#!/bin/sh\necho 'Unexpected renderer destruction.' >&2\nsleep 10\n");
        chmod($bin, 0700);
        config(['platform.chromium_bin' => $bin]);

        $start = microtime(true);
        $result = Chromium::run(['--screenshot='.$this->tmp.'/shot.png'], 5, fn () => false);

        $this->assertNull($result);
        $this->assertLessThan(3, microtime(true) - $start);
        $this->assertStringContainsString('Unexpected renderer destruction', Chromium::$lastError);
        $this->assertStringNotContainsString('5 秒内没有完成', Chromium::$lastError);
    }
}
