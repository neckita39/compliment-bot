<?php

namespace App\Repository;

use App\Entity\ComplimentHistory;
use App\Entity\Subscription;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ComplimentHistory>
 */
class ComplimentHistoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ComplimentHistory::class);
    }

    /**
     * @return ComplimentHistory[]
     */
    public function findPaginated(Subscription $subscription, int $offset = 0, int $limit = 5): array
    {
        return $this->createQueryBuilder('ch')
            ->where('ch.subscription = :subscription')
            ->setParameter('subscription', $subscription)
            ->orderBy('ch.sentAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countBySubscription(Subscription $subscription): int
    {
        return (int) $this->createQueryBuilder('ch')
            ->select('COUNT(ch.id)')
            ->where('ch.subscription = :subscription')
            ->setParameter('subscription', $subscription)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Уникальные даты отправки ('Y-m-d') по убыванию — для подсчёта стрика.
     *
     * @return string[]
     */
    public function findRecentSentDates(Subscription $subscription, int $limit = 365): array
    {
        $rows = $this->createQueryBuilder('ch')
            ->select('ch.sentAt')
            ->where('ch.subscription = :subscription')
            ->setParameter('subscription', $subscription)
            ->orderBy('ch.sentAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        $dates = array_map(
            static fn($sentAt) => $sentAt instanceof \DateTimeInterface
                ? $sentAt->format('Y-m-d')
                : (new \DateTime((string) $sentAt))->format('Y-m-d'),
            $rows
        );

        return array_values(array_unique($dates));
    }

    /**
     * @return string[]
     */
    public function findRecentTexts(Subscription $subscription, int $limit = 50): array
    {
        return $this->createQueryBuilder('ch')
            ->select('ch.complimentText')
            ->where('ch.subscription = :subscription')
            ->setParameter('subscription', $subscription)
            ->orderBy('ch.sentAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();
    }
}
