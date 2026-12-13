<?php

namespace tests\unit\Espo\Modules\McPwa\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\McPwa\Api\GetBottomBar;
use PHPUnit\Framework\TestCase;

/**
 * The bottom bar takes entity tabs and {type: 'url'} buttons.
 * Buttons of the v1.0.x format are converted on install, so the API does not read them.
 */
class GetBottomBarTest extends TestCase
{
    public function testEntityTabAndUrlButtonAreReturned(): void
    {
        $items = $this->getItems([
            'Account',
            (object) ['type' => 'url', 'text' => 'Docs', 'url' => 'https://example.com/docs', 'openInNewTab' => true],
        ]);

        $this->assertCount(2, $items);
        $this->assertSame('#Account', $items[0]['url']);
        $this->assertSame('Accounts', $items[0]['label']);
        $this->assertSame('https://example.com/docs', $items[1]['url']);
        $this->assertSame('Docs', $items[1]['label']);
        $this->assertTrue($items[1]['newTab']);
    }

    public function testButtonOfTheOldFormatIsNotRead(): void
    {
        $items = $this->getItems([
            (object) ['url' => '#Account', 'label' => 'Old', 'iconClass' => 'fas fa-star'],
        ]);

        $this->assertSame([], $items);
    }

    /**
     * @param array<int, mixed> $rawItems
     * @return array<int, array<string, mixed>>
     */
    private function getItems(array $rawItems): array
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(fn (string $name) => match ($name) {
            'pwaEnabled', 'pwaBottomBarEnabled', 'pwaBottomBarShowLabels' => true,
            'pwaBottomBarItems' => $rawItems,
            default => null,
        });

        $user = $this->createStub(User::class);
        $user->method('isPortal')->willReturn(false);

        $metadata = $this->createStub(Metadata::class);
        $metadata->method('get')->willReturnCallback(fn ($key) => match ($key) {
            ['scopes', 'Account'] => ['entity' => true],
            default => null,
        });

        $language = $this->createStub(Language::class);
        $language->method('translate')->willReturnCallback(fn (string $name) => $name . 's');

        $action = new GetBottomBar($config, $user, $this->createStub(Acl::class), $metadata, $language);

        $response = $action->process($this->createStub(Request::class));

        $data = json_decode((string) $response->getBody(), true);

        $this->assertIsArray($data);
        $this->assertTrue($data['enabled']);

        return $data['items'];
    }
}
