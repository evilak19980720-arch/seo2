<?php

namespace Tests\Unit;

use App\Services\Integrations\Screenshot;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ScreenshotTest extends TestCase
{
    public function test_failed_large_capture_retries_and_returns_valid_images(): void
    {
        require __DIR__.'/../Fixtures/chromium.php';
        $calls = 0;
        \App\Support\Chromium::$handler = function ($args, $timeout, $done) use (&$calls) {
            $calls++;
            $file = substr(current(array_filter($args, fn ($a) => str_starts_with($a, '--screenshot='))), 13);
            if ($calls === 1) {
                file_put_contents($file, 'partial PNG');

                return null;
            }
            $this->assertLessThan(45, $timeout);
            $this->assertTrue((bool) array_filter($args, fn ($a) => str_starts_with($a, '--timeout=')));
            $image = imagecreatetruecolor(16, 16);
            imagepng($image, $file);
            $this->assertTrue($done(''));

            return '';
        };

        $capture = new Screenshot;
        $shots = $capture->capture('https://example.test/');

        $this->assertCount(2, $shots);
        $this->assertSame(3, $calls);
        $this->assertSame([], $capture->errors);
        foreach ($shots as $shot) {
            $this->assertInstanceOf(\GdImage::class, imagecreatefromstring(base64_decode(substr($shot, 22))));
        }
    }

    public function test_failed_captures_return_no_partial_images_and_report_each_viewport(): void
    {
        require __DIR__.'/../Fixtures/chromium.php';
        $files = [];
        \App\Support\Chromium::$handler = function ($args, $timeout, $done) use (&$files) {
            $file = substr(current(array_filter($args, fn ($a) => str_starts_with($a, '--screenshot='))), 13);
            $files[] = $file;
            file_put_contents($file, 'partial PNG');
            \App\Support\Chromium::$lastError = 'Unexpected renderer destruction';
            $this->assertFalse($done(''));

            return null;
        };

        $capture = new Screenshot;
        $this->assertSame([], $capture->capture('https://example.test/'));
        $this->assertCount(4, $files);
        $this->assertCount(2, $capture->errors);
        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }
}
