<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Magasin;
use App\Infrastructure\Repository\MagasinRepository;
use Doctrine\ORM\EntityManagerInterface;

final class ListerMagasinsUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MagasinRepository $magasinRepository,
    ) {
    }

    /**
     * @return list<Magasin>
     */
    public function execute(): array
    {
        // Le wrapInTransaction() est conservé y compris sur ce cas d'usage en
        // LECTURE SEULE : AR-06 impose que tout service applicatif ouvre et ferme
        // sa transaction au même endroit. Choix de conception acté au plan M0 —
        // une règle sans exception se fait respecter plus sûrement qu'une règle
        // à exceptions.
        return $this->entityManager->wrapInTransaction(
            fn (): array => $this->magasinRepository
                ->createQueryBuilder('m')
                ->orderBy('m.nomMagasin', 'ASC')
                ->getQuery()
                ->getResult(),
        );
    }
}
