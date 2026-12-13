<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Push;

use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\QueryBuilder;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * SubscriptionRemover deletes rows for real (a DELETE query), never by
 * marking them as deleted, so the unique endpoint hash is freed.
 */
class SubscriptionRemoverTest extends TestCase
{
    /** @var Query[] */
    private array $queries = [];

    private function createRemover(int $rowCount = 1): SubscriptionRemover
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('rowCount')->willReturn($rowCount);

        $executor = $this->createStub(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function (Query $query) use ($statement) {
            $this->queries[] = $query;

            return $statement;
        });

        $entityManager = $this->createStub(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($executor);

        return new SubscriptionRemover($entityManager);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastDeleteWhere(): array
    {
        $this->assertCount(1, $this->queries);

        $query = $this->queries[0];

        $this->assertInstanceOf(Delete::class, $query);
        $this->assertSame('PwaSubscription', $query->getFrom());

        return $query->getWhere()?->getRaw() ?? [];
    }

    public function testRemoveDeletesOneRowById(): void
    {
        $this->createRemover()->remove('sub-1');

        $this->assertSame(['id' => 'sub-1'], $this->lastDeleteWhere());
    }

    public function testRemoveForUserDeletesAllRowsOfTheUser(): void
    {
        $count = $this->createRemover(3)->removeForUser('user-1');

        $this->assertSame(3, $count);
        $this->assertSame(['userId' => 'user-1'], $this->lastDeleteWhere());
    }

    public function testPurgeDeletesOnlyRowsMarkedAsDeleted(): void
    {
        $count = $this->createRemover(2)->purgeMarkedDeleted();

        $this->assertSame(2, $count);
        $this->assertSame(['deleted' => true], $this->lastDeleteWhere());
    }

    public function testPurgeWithHashDeletesOnlyTheMarkedRowWithThatHash(): void
    {
        $this->createRemover()->purgeMarkedDeleted('abc');

        $this->assertSame(['deleted' => true, 'endpointHash' => 'abc'], $this->lastDeleteWhere());
    }
}
