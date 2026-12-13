<?php

namespace tests\unit\Espo\Modules\McPwa\Classes;

use Espo\Modules\McPwa\Classes\IconCache;
use PHPUnit\Framework\TestCase;

class IconCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mc-pwa-icon-cache-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testImageIsBuiltOnceAndThenReadFromDisk(): void
    {
        $cache = new IconCache($this->dir);
        $builds = 0;

        $build = function () use (&$builds) {
            $builds++;

            return 'png-bytes';
        };

        $this->assertSame('png-bytes', $cache->get('placeholder|192', $build));
        $this->assertSame('png-bytes', $cache->get('placeholder|192', $build));
        $this->assertSame(1, $builds);
    }

    public function testOtherKeyIsBuiltSeparately(): void
    {
        $cache = new IconCache($this->dir);

        $this->assertSame('a', $cache->get('placeholder|192|#111111', fn () => 'a'));
        $this->assertSame('b', $cache->get('placeholder|192|#222222', fn () => 'b'));
    }

    public function testFailedBuildIsNotCached(): void
    {
        $cache = new IconCache($this->dir);
        $builds = 0;

        $build = function () use (&$builds) {
            $builds++;

            return null;
        };

        $this->assertNull($cache->get('placeholder|512', $build));
        $this->assertNull($cache->get('placeholder|512', $build));
        $this->assertSame(2, $builds);
    }
}
