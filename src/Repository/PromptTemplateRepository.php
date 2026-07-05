<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PromptTemplate;
use App\Enum\Role;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PromptTemplate>
 */
class PromptTemplateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PromptTemplate::class);
    }

    /**
     * Оверрайды промптов роли. Читает напрямую через DBAL в обход identity map:
     * долгоживущие процессы (polling, воркеры очередей) видят правку из админки
     * сразу, без рестарта.
     *
     * @return array{persona: ?string, task: ?string}
     */
    public function findTexts(Role $role): array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT persona, task FROM prompt_templates WHERE role = ?',
            [$role->value]
        );

        return [
            'persona' => $row === false ? null : $row['persona'],
            'task' => $row === false ? null : $row['task'],
        ];
    }

    public function findOneByRole(Role $role): ?PromptTemplate
    {
        return $this->findOneBy(['role' => $role->value]);
    }
}
