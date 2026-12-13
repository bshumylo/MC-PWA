<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Push;

use Espo\Modules\McPwa\Classes\Push\EndpointHashBackfill;
use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Rows saved before the endpoint hash existed get the hash, so the lookup by hash finds them.
 */
class EndpointHashBackfillTest extends TestCase
{
    private const OLD_ENDPOINT = 'https://fcm.googleapis.com/fcm/send/old';
    private const DUPLICATE_ENDPOINT = 'https://fcm.googleapis.com/fcm/send/dup';

    public function testRowsGetTheHashAndDuplicatesAreRemoved(): void
    {
        $old = $this->createRow('old-1', self::OLD_ENDPOINT);
        $duplicate = $this->createRow('dup-1', self::DUPLICATE_ENDPOINT);

        $lastWhere = [];

        $select = $this->createStub(RDBSelectBuilder::class);
        $select->method('where')->willReturnCallback(function (array $where) use (&$lastWhere, &$select) {
            $lastWhere = $where;

            return $select;
        });
        $select->method('find')->willReturnCallback(function () use (&$lastWhere, $old, $duplicate) {
            $this->assertSame(['endpointHash' => null], $lastWhere);

            return new EntityCollection([$old, $duplicate]);
        });
        // The browser of the duplicate already has a row with the hash.
        $select->method('findOne')->willReturnCallback(function () use (&$lastWhere) {
            return $lastWhere === ['endpointHash' => hash('sha256', self::DUPLICATE_ENDPOINT)]
                ? $this->createStub(Entity::class)
                : null;
        });

        $repository = $this->createStub(RDBRepository::class);
        $repository->method('select')->willReturn($select);

        $queries = [];

        $executor = $this->createStub(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function (Query $query) use (&$queries) {
            $queries[] = $query;

            return $this->createStub(PDOStatement::class);
        });

        $entityManager = $this->createStub(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturn($repository);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($executor);

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('purgeMarkedDeleted');
        $remover->expects($this->once())->method('remove')->with('dup-1');

        $count = (new EndpointHashBackfill($entityManager, $remover))->run();

        $this->assertSame(1, $count);
        $this->assertCount(1, $queries);

        $update = $queries[0];

        $this->assertInstanceOf(Update::class, $update);
        $this->assertSame('PwaSubscription', $update->getIn());
        $this->assertSame(['endpointHash' => hash('sha256', self::OLD_ENDPOINT)], $update->getSet());
        $this->assertSame(['id' => 'old-1'], $update->getWhere()?->getRaw());
    }

    private function createRow(string $id, string $endpoint): Entity
    {
        $row = $this->createStub(Entity::class);
        $row->method('getId')->willReturn($id);
        $row->method('get')->willReturnCallback(fn (string $name) => $name === 'endpoint' ? $endpoint : null);

        return $row;
    }
}
