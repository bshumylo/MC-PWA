<?php

namespace Espo\Modules\McPwa\Classes\Push;

use Espo\ORM\EntityManager;

/**
 * Deletes PwaSubscription rows from the database.
 *
 * The entity has a `deleted` attribute, so `EntityManager::removeEntity()` only
 * marks a row as deleted. Such a row keeps the endpoint and the keys, and its
 * `endpointHash` still holds the unique index. The same browser then cannot
 * subscribe again: the insert fails with a duplicate key (HTTP 500).
 *
 * The module deletes rows for real. Rows that the generic REST API (an
 * administrator) or an older version of the module marked as deleted are
 * purged: one row before a new subscription takes its endpoint, all rows by
 * the daily cleanup job.
 */
class SubscriptionRemover
{
    private const ENTITY_TYPE = 'PwaSubscription';

    public function __construct(
        private EntityManager $entityManager,
    ) {}

    public function remove(string $id): void
    {
        $this->delete(['id' => $id]);
    }

    /**
     * @return int The number of deleted rows.
     */
    public function removeForUser(string $userId): int
    {
        return $this->delete(['userId' => $userId]);
    }

    /**
     * Purges rows that are marked as deleted. With an endpoint hash, only the
     * marked row that holds this hash.
     *
     * @return int The number of deleted rows.
     */
    public function purgeMarkedDeleted(?string $endpointHash = null): int
    {
        $where = ['deleted' => true];

        if ($endpointHash !== null) {
            $where['endpointHash'] = $endpointHash;
        }

        return $this->delete($where);
    }

    /**
     * @param array<string, mixed> $where
     */
    private function delete(array $where): int
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(self::ENTITY_TYPE)
            ->where($where)
            ->build();

        return $this->entityManager->getQueryExecutor()->execute($query)->rowCount();
    }
}
