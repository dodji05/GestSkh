<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Magasin;
use Doctrine\ORM\EntityManagerInterface;

final class ListerMagasinsUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<Magasin>
     */
    public function execute(): array
    {
        return $this->entityManager->wrapInTransaction(
            fn (): array => $this->entityManager
                ->getRepository(Magasin::class)
                ->createQueryBuilder('m')
                ->orderBy('m.nomMagasin', 'ASC')
                ->getQuery()
                ->getResult(),
        );
    }
}
