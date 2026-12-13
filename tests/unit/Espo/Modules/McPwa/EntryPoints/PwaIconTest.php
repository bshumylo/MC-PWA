<?php

namespace tests\unit\Espo\Modules\McPwa\EntryPoints;

use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Utils\Config;
use Espo\Modules\McPwa\Classes\IconCache;
use Espo\Modules\McPwa\EntryPoints\PwaIcon;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class PwaIconTest extends TestCase
{
    public function testPlaceholderGoesThroughTheCache(): void
    {
        // No uploaded icon and no company logo.
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(fn (string $name) => match ($name) {
            'pwaThemeColor' => '#123456',
            'pwaAppName' => 'Mychondo',
            default => null,
        });

        $cache = $this->createMock(IconCache::class);
        $cache->expects($this->once())
            ->method('get')
            ->with($this->logicalAnd(
                $this->stringStartsWith('placeholder|192|'),
                $this->stringContains('#123456'),
                $this->stringContains('Mychondo')
            ))
            ->willReturn('cached-png');

        $request = $this->createStub(Request::class);
        $request->method('getQueryParam')->willReturn(null);
        $request->method('getHeader')->willReturn(null);

        $response = $this->createMock(Response::class);
        $response->method('setHeader')->willReturnSelf();
        $response->method('setStatus')->willReturnSelf();
        $response->expects($this->once())->method('writeBody')->with('cached-png')->willReturnSelf();

        $icon = new PwaIcon(
            $config,
            $this->createStub(EntityManager::class),
            $this->createStub(FileStorageManager::class),
            $cache,
        );

        $icon->run($request, $response);
    }
}
