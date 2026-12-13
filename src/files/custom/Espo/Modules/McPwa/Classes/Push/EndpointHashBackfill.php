<?php

namespace Espo\Modules\McPwa\Classes\Push;

use Espo\ORM\EntityManager;

/**
 * Sets the endpoint hash on subscriptions saved before the hash existed (before 1.1).
 *
 * The subscription lookup uses the hash, because the hash column has a unique
 * index and the endpoint column (text) has none. A row without a hash would not
 * be found, and the same browser would get a second row.
 *
 * A row without a hash whose browser already has a row with the hash is a
 * duplicate of that browser. It is deleted, so the browser gets each push once.
 */
class EndpointHashBackfill
{
    private const ENTITY_TYPE = 'PwaSubscription';

    public function __construct(
        private EntityManager $entityManager,
        private SubscriptionRemover $remover,
    ) {}

    /**
     * @return int The number of rows that got a hash.
     */
    public function run(): int
    {
        // Rows only marked as deleted are not needed; they would also block the hash.
        $this->remover->purgeMarkedDeleted();

        $repository = $this->entityManager->getRDBRepository(self::ENTITY_TYPE);

        $rows = $repository
            ->select(['id', 'endpoint'])
            ->where(['endpointHash' => null])
            ->find();

        $count = 0;

        foreach ($rows as $row) {
            $hash = hash('sha256', (string) $row->get('endpoint'));

            $taken = $repository
                ->select(['id'])
                ->where(['endpointHash' => $hash])
                ->findOne();

            if ($taken) {
                $this->remover->remove($row->getId());

                continue;
            }

            $query = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(self::ENTITY_TYPE)
                ->set(['endpointHash' => $hash])
                ->where(['id' => $row->getId()])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($query);

            $count++;
        }

        return $count;
    }
}
