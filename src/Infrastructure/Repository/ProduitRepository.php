<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ProduitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Produit::class);
    }

    /**
     * RG-REF-01 : unicité de la référence sur l'ensemble de la base — la
     * comparaison se fait sur la valeur exacte, l'appelant décide si le
     * résultat trouvé est le produit qu'il modifie déjà (auquel cas ce n'est
     * pas un doublon) ou un autre (RG-REF-01 déclenchée).
     */
    public function rechercherParReference(string $reference): ?Produit
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.reference = :reference')
            ->setParameter('reference', $reference)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * RG-REF-13 : unicité applicative du code-barre avant attribution —
     * aucune contrainte UNIQUE en base (cohabitation WinDev, dette D15).
     */
    public function rechercherParCodeBarre(string $codeBarre): ?Produit
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.codeBarreProduit = :codeBarre')
            ->setParameter('codeBarre', $codeBarre)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * RG-REF-12 : plus grand code-barre interne existant (préfixe '2', 13
     * chiffres) — base de la numérotation séquentielle du prochain code à
     * générer (`CreerModifierProduitUseCase`).
     *
     * `REGEXP` en SQL natif plutôt qu'un `LIKE` DQL : il faut écarter les
     * codes-barres commerciaux GS1 (préfixe différent) ET les codes internes
     * mal formés de l'historique (dette : doublons, longueur incohérente) —
     * un simple `LIKE '2%'` les laisserait fausser le tri.
     *
     * Tri LEXICOGRAPHIQUE volontaire, pas de CAST numérique : tous les codes
     * retenus par le motif ont la même longueur (13 chiffres), un tri
     * lexicographique DESC y est donc rigoureusement équivalent à un tri
     * numérique DESC.
     */
    public function trouverPlusGrandCodeBarreInterne(): ?string
    {
        $code = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT code_barre_produit FROM Produit WHERE code_barre_produit REGEXP '^2[0-9]{12}$' ORDER BY code_barre_produit DESC LIMIT 1",
        );

        return false === $code ? null : (string) $code;
    }
}
