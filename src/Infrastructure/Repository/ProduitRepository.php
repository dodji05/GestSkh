<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Magasin;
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
     * UC-M2-05 : résout la sélection multiple de produits soumise par le
     * formulaire de transfert. Triés par IDProduit (ordre stable, même
     * convention que le verrouillage Stock M5) — l'appelant compare
     * `count($ids)` au nombre de résultats pour détecter un identifiant
     * inconnu (produit supprimé entre l'affichage du formulaire et la
     * soumission, par exemple).
     *
     * @param list<string> $ids
     *
     * @return list<Produit>
     */
    public function trouverParIdentifiants(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->andWhere('p.idProduit IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('p.idProduit', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * UC-M2-05 (alerte non bloquante, même patron que RG-REF-07) : libellés
     * des produits déjà présents dans le magasin de destination — base de
     * comparaison de `DetecteurSimilarite::estSimilaire()`.
     *
     * @return list<string>
     */
    public function trouverLibellesParMagasin(Magasin $magasin): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['libelle'],
            $this->createQueryBuilder('p')
                ->select('p.libelle')
                ->andWhere('p.magasin = :magasin')
                ->andWhere('p.libelle IS NOT NULL')
                ->setParameter('magasin', $magasin)
                ->getQuery()
                ->getArrayResult(),
        );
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
