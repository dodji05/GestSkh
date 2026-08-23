<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Client;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Client::class);
    }

    /**
     * RG-REF-07 : liste des noms de clients déjà existants, comparée par
     * `DetecteurSimilarite` au nom proposé avant création. Une seule colonne
     * projetée (pas d'hydratation d'entités) — un simple appel de service
     * pur, pas une règle métier en soi.
     *
     * @return list<string>
     */
    public function listerNoms(): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['nom'],
            $this->createQueryBuilder('c')
                ->select('c.nom AS nom')
                ->where('c.nom IS NOT NULL')
                ->getQuery()
                ->getResult(),
        );
    }

    /**
     * Recherche dynamique du formulaire de saisie de vente (client) :
     * déclenchée côté client à partir de 2 caractères (contrôleur Stimulus
     * `autocomplete_controller.js`), reproduite ici côté serveur en défense
     * en profondeur. Aucun cloisonnement par magasin : `Client` n'a pas de
     * notion de magasin dans le schéma (CLAUDE.md, table figée) — tous les
     * clients sont visibles par tout utilisateur pouvant saisir un document
     * de vente, comme c'était déjà le cas du `<select>` complet qu'elle
     * remplace.
     *
     * @return list<Client>
     */
    public function rechercherParNom(string $q): array
    {
        if (mb_strlen($q) < 2) {
            return [];
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.nom LIKE :q')
            ->setParameter('q', '%'.$q.'%')
            ->orderBy('c.nom', 'ASC')
            ->setMaxResults(20)
            ->getQuery()
            ->getResult();
    }
}
