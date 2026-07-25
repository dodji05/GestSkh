<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\UseCase\ListerMagasinsUseCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class MagasinController
{
    #[Route('/magasins', name: 'magasin_liste', methods: ['GET'])]
    public function liste(ListerMagasinsUseCase $listerMagasins): JsonResponse
    {
        $magasins = $listerMagasins->execute();

        return new JsonResponse(array_map(
            static fn ($magasin) => [
                'id' => $magasin->getIdMagasin(),
                'nom' => $magasin->getNomMagasin(),
            ],
            $magasins,
        ));
    }
}
