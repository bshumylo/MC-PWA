<?php

namespace tests\unit\Scripts;

use Espo\Core\Container;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../src/scripts/BeforeUninstall.php';

class BeforeUninstallTest extends TestCase
{
    public function testUpgradeKeepsTheData(): void
    {
        // On an upgrade the script must not touch the database at all.
        $container = $this->createMock(Container::class);
        $container->expects($this->never())->method('getByClass');

        (new \BeforeUninstall())->run($container, ['isUpgrade' => true]);
    }
}
