<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ProduitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Produit::class);
    }

    /**
     * N+1 (demande du porteur de projet, 2026-08-28) : `templates/referentiel/produits/liste.html.twig`
     * affiche `produit.magasin.nomMagasin` sur CHAQUE ligne — sans ce
     * `leftJoin`/`addSelect`, chaque accès déclenchait une requête de
     * chargement paresseux séparée sur le proxy `Magasin` (une par produit
     * affiché). `leftJoin` (pas `join`) : `Produit.magasin` est nullable en
     * base (legacy), ne pas exclure un produit orphelin par erreur.
     *
     * Pagination (demande du porteur de projet, 2026-08-28) : `$limite`/
     * `$offset` optionnels, appliqués au niveau SQL — même patron déjà
     * établi ailleurs dans ce projet (`CommandeRepository::listerToutesVisiblesPar()`).
     * Rétro-compatible : tous les appels existants sans ces paramètres
     * gardent le comportement inchangé (liste complète).
     */
    /**
     * `$recherche` (04/09/2026, demande du porteur de projet — écran
     * `ProduitController::liste()`) : filtre référence/libellé, seulement
     * appliqué à partir de 3 caractères (après `trim()`) — en dessous, le
     * filtre est simplement IGNORÉ (liste complète non filtrée), pas de
     * requête vide ni de recherche exécutée pour rien. Même seuil que
     * `rechercherParReferenceOuLibelle()` (autocomplete), mais méthode
     * distincte : celle-ci reste paginée (`$limite`/`$offset`), l'autre est
     * plafonnée à 20 résultats sans pagination — usages différents.
     */
    public function listerVisiblesPar(
        PerimetreMagasin $perimetre,
        ?string $recherche = null,
        ?int $limite = null,
        ?int $offset = null,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.magasin', 'm')
            ->addSelect('m')
            ->orderBy('p.reference', 'ASC');

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('p.magasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        $rechercheNettoyee = null !== $recherche ? trim($recherche) : '';
        if (mb_strlen($rechercheNettoyee) >= 3) {
            $qb->andWhere('p.reference LIKE :recherche OR p.libelle LIKE :recherche')
                ->setParameter('recherche', '%'.$rechercheNettoyee.'%');
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        return $qb->getQuery()->getResult();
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
     * UC-M3-01 (Tâche 2, pas celle-ci) : produits du magasin choisi dans le
     * formulaire de saisie d'entrée de stock — peuple le sélecteur de
     * produits restreint à ce magasin. Pendant de `trouverLibellesParMagasin`
     * mais retourne les ENTITÉS complètes, pas seulement les libellés.
     *
     * @return list<Produit>
     */
    public function trouverParMagasin(Magasin $magasin): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.magasin = :magasin')
            ->setParameter('magasin', $magasin)
            ->orderBy('p.reference', 'ASC')
            ->getQuery()
            ->getResult();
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

    /**
     * UC-M2-06 : produits sans AUCUN code-barre (« 64 produits » constatés,
     * docs/00_REVISION_v2.1_Transfert_CodesBarres.md §1) — premier des deux
     * ensembles listés par l'écran de rattrapage.
     *
     * @return list<Produit>
     */
    public function trouverSansCodeBarre(): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.codeBarreProduit IS NULL')
            ->orderBy('p.reference', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * UC-M2-06 : regroupe par valeur de code-barre les produits qui en
     * PARTAGENT un (« 114 doublons » constatés, docs/00_REVISION_v2.1…md
     * §1). Chaque groupe est trié par `SaisiLe` CROISSANT : le DERNIER
     * élément de chaque groupe est le produit le plus récent — seul éligible
     * à la régénération (UC-M2-06 §Règles : « seul le produit le plus
     * récent reçoit un nouveau code »).
     *
     * Deux requêtes plutôt qu'une seule DQL avec jointure : la première
     * (GROUP BY … HAVING COUNT(*) > 1) isole les VALEURS en doublon, la
     * seconde charge les ENTITÉS concernées triées — plus lisible qu'un
     * GROUP_CONCAT ou une fonction fenêtre, et `code_barre_produit` n'est
     * garanti par aucun index (dette D15, aucune contrainte UNIQUE en base).
     *
     * @return array<string, list<Produit>> code-barre => produits partageant
     *                                      ce code, triés SaisiLe croissant
     */
    public function trouverGroupesCodeBarresEnDoublon(): array
    {
        $codesEnDoublon = array_map(
            static fn (array $ligne): string => (string) $ligne['codeBarreProduit'],
            $this->createQueryBuilder('p')
                ->select('p.codeBarreProduit')
                ->andWhere('p.codeBarreProduit IS NOT NULL')
                ->groupBy('p.codeBarreProduit')
                ->having('COUNT(p.idProduit) > 1')
                ->getQuery()
                ->getArrayResult(),
        );

        if ([] === $codesEnDoublon) {
            return [];
        }

        $produits = $this->createQueryBuilder('p')
            ->andWhere('p.codeBarreProduit IN (:codes)')
            ->setParameter('codes', $codesEnDoublon)
            ->orderBy('p.codeBarreProduit', 'ASC')
            ->addOrderBy('p.saisiLe', 'ASC')
            ->getQuery()
            ->getResult();

        $groupes = [];
        foreach ($produits as $produit) {
            /** @var Produit $produit */
            $groupes[(string) $produit->getCodeBarreProduit()][] = $produit;
        }

        return $groupes;
    }

    /**
     * Recherche dynamique du formulaire de saisie de vente (produit) :
     * déclenchée côté client à partir de 3 caractères, sur référence OU
     * libellé. Même filtrage par périmètre que `listerVisiblesPar()`
     * ci-dessus (défense en profondeur : jamais un produit hors périmètre
     * dans les suggestions d'un non-administrateur).
     *
     * `$idMagasin` (optionnel) restreint en plus la recherche à un seul
     * magasin (saisie d'entrée de stock : RG-APP-05, produit et magasin de
     * l'entrée doivent coïncider) — toujours en intersection avec le périmètre.
     *
     * @return list<Produit>
     */
    public function rechercherParReferenceOuLibelle(string $q, PerimetreMagasin $perimetre, ?string $idMagasin = null): array
    {
        if (mb_strlen($q) < 3) {
            return [];
        }

        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.reference LIKE :q OR p.libelle LIKE :q')
            ->setParameter('q', '%'.$q.'%')
            ->orderBy('p.reference', 'ASC')
            ->setMaxResults(20);

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('p.magasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        if (null !== $idMagasin) {
            $qb->andWhere('IDENTITY(p.magasin) = :idMagasin')
                ->setParameter('idMagasin', $idMagasin);
        }

        return $qb->getQuery()->getResult();
    }
}
