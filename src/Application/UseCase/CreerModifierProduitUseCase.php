<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Result\CreerModifierProduitResultat;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ReferenceInvalideException;
use App\Domain\Service\GenerateurCodeBarreEan13;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-01 — création et modification d'un produit. Premier consommateur
 * réel de `GestionnaireStock::initialiserStock()` (Tâche 1, RG-REF-05) hors
 * tests, et de `GenerateurCodeBarreEan13` (RG-REF-12/13/14).
 *
 * Contrôle de permission (`Permission::CREER_MODIFIER_PRODUIT`) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3 : ce use case ignore tout de la
 * couche HTTP/sécurité — même philosophie que `ChangerMotDePasseUseCase`).
 */
final class CreerModifierProduitUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** RG-REF-02 : structure figée de la colonne Libellé (VARCHAR(40)). */
    private const LIBELLE_LONGUEUR_MAX = 40;

    /**
     * Structure figée : `Produit.SaisiPar`/`ModifiéPar` sont VARCHAR(40)
     * (docs/Lot1/02_Dictionnaire_Donnees.md), bien plus court que
     * `User::getUserIdentifier()` (email, jusqu'à 180 caractères) — voir
     * `IdentifiantLegacyTronque` pour la convention complète, applicable à
     * tout le projet, pas seulement `Produit`.
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    /**
     * Même patron que `MigrerComptesLoginCommand::genererMotDePasseProvisoire()`
     * (M1) : une boucle courte suffit, un échec répété est le signe d'un
     * bug (ou d'une table Produit dans un état incohérent), pas un cas
     * normal — RG-REF-13 prévoit la collision comme un cas limite improbable.
     */
    private const TENTATIVES_MAX_CODE_BARRE = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProduitRepository $produitRepository,
        private readonly MagasinRepository $magasinRepository,
        private readonly GenerateurCodeBarreEan13 $generateurCodeBarre,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param Produit|null $produitExistant `null` = création ; sinon la fiche
     *                                      à modifier, déjà chargée par le
     *                                      contrôleur (patron
     *                                      `ChangerMotDePasseUseCase::execute(User $user, …)` :
     *                                      un simple accès en lecture par
     *                                      identifiant n'est pas une règle
     *                                      métier, il n'y a donc pas lieu de
     *                                      le refaire ici).
     *
     * @throws ReferenceInvalideException   RG-REF-01, référence déjà utilisée
     *                                      par un AUTRE produit
     * @throws MagasinObligatoireException  RG-REF-03, magasin manquant ou
     *                                      inconnu à la création
     */
    public function execute(
        ?Produit $produitExistant,
        CreerModifierProduitCommande $commande,
        string $utilisateur,
    ): CreerModifierProduitResultat {
        return $this->entityManager->wrapInTransaction(
            function () use ($produitExistant, $commande, $utilisateur): CreerModifierProduitResultat {
                $estCreation = null === $produitExistant;
                $produit = $produitExistant ?? new Produit();

                $this->verifierReferenceUnique($commande->reference, $produit);

                $identifiantLegacy = IdentifiantLegacyTronque::pour(
                    $utilisateur,
                    self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
                );

                if ($estCreation) {
                    $produit->setMagasin($this->resoudreMagasinObligatoire($commande->idMagasin));
                    $produit->setSaisiPar($identifiantLegacy);
                    $produit->setSaisiLe(new \DateTimeImmutable());
                } else {
                    // Décision #2 : le formulaire de modification n'expose
                    // jamais le magasin — le champ n'est donc jamais touché
                    // ici, quelle que soit la valeur (ignorée) de
                    // $commande->idMagasin.
                    $produit->setModifiePar($identifiantLegacy);
                    $produit->setModifieLe(new \DateTimeImmutable());
                }

                $produit->setReference($commande->reference);

                $libelleTronque = $this->depasseLaLongueurMaximale($commande->libelle);
                $produit->setLibelle($this->tronquerLibelleSiNecessaire($commande->libelle));

                $produit->setDescription($commande->description);

                $this->attribuerCodeBarreSiNecessaire($produit);

                $this->entityManager->persist($produit);
                $this->entityManager->flush();

                if ($estCreation) {
                    // RG-REF-05 : la ligne Stock à zéro n'est créée QU'À LA
                    // CRÉATION — jamais en modification (CLAUDE.md règle 4 :
                    // GestionnaireStock, seul écrivain de Stock/MouvementStock).
                    $this->gestionnaireStock->initialiserStock($produit);
                }

                $this->journaliser($produit, $estCreation, $utilisateur);

                return new CreerModifierProduitResultat($produit, $libelleTronque);
            },
        );
    }

    private function verifierReferenceUnique(string $reference, Produit $produit): void
    {
        $existant = $this->produitRepository->rechercherParReference($reference);

        if (null !== $existant && $existant !== $produit) {
            throw ReferenceInvalideException::dejaExistante();
        }
    }

    private function resoudreMagasinObligatoire(?string $idMagasin): Magasin
    {
        if (null === $idMagasin || '' === $idMagasin) {
            throw MagasinObligatoireException::pourProduit();
        }

        $magasin = $this->magasinRepository->find($idMagasin);

        if (!$magasin instanceof Magasin) {
            throw MagasinObligatoireException::pourProduit();
        }

        return $magasin;
    }

    private function depasseLaLongueurMaximale(string $libelle): bool
    {
        return mb_strlen($libelle) > self::LIBELLE_LONGUEUR_MAX;
    }

    private function tronquerLibelleSiNecessaire(string $libelle): string
    {
        return $this->depasseLaLongueurMaximale($libelle)
            ? mb_substr($libelle, 0, self::LIBELLE_LONGUEUR_MAX)
            : $libelle;
    }

    /**
     * RG-REF-14 : un produit qui possède déjà un code-barre unique et
     * valide n'est jamais remplacé. S'applique aussi bien à la création
     * (cas limite : rattrapage/import ayant déjà positionné un code) qu'à
     * la modification, qui est le cas visé par le brief.
     */
    private function attribuerCodeBarreSiNecessaire(Produit $produit): void
    {
        if ($this->codeBarreEstValide($produit->getCodeBarreProduit())) {
            return;
        }

        $produit->setCodeBarreProduit($this->genererCodeBarreUnique());
    }

    /**
     * Valide format ET clé de contrôle en réutilisant l'unique méthode
     * PUBLIQUE de `GenerateurCodeBarreEan13` : on régénère le code depuis sa
     * partie séquentielle et on compare — pas de réflexion sur la clé privée
     * `calculerCle()` (contrairement au test unitaire de la Tâche 1, qui a
     * un besoin différent : vérifier l'algorithme lui-même).
     */
    private function codeBarreEstValide(?string $codeBarre): bool
    {
        if (null === $codeBarre || 1 !== preg_match('/^2\d{12}$/', $codeBarre)) {
            return false;
        }

        $sequentiel = (int) substr($codeBarre, 1, 11);

        return $this->generateurCodeBarre->genererDepuisSequentiel($sequentiel) === $codeBarre;
    }

    private function genererCodeBarreUnique(): string
    {
        $sequentiel = $this->prochainNumeroSequentiel();

        for ($tentative = 1; $tentative <= self::TENTATIVES_MAX_CODE_BARRE; ++$tentative) {
            $code = $this->generateurCodeBarre->genererDepuisSequentiel($sequentiel);

            if (null === $this->produitRepository->rechercherParCodeBarre($code)) {
                return $code;
            }

            // RG-REF-13 : collision malgré la vérification préalable — cas
            // limite improbable mais prévu (matrice des règles, E1 de
            // UC-M2-06) : on régénère avec le numéro suivant, dans la même
            // transaction.
            ++$sequentiel;
        }

        throw new \RuntimeException(sprintf(
            'Échec de génération d\'un code-barre unique après %d tentatives (RG-REF-13) — vérifier l\'état de la table Produit.',
            self::TENTATIVES_MAX_CODE_BARRE,
        ));
    }

    private function prochainNumeroSequentiel(): int
    {
        $dernierCode = $this->produitRepository->trouverPlusGrandCodeBarreInterne();

        if (null === $dernierCode) {
            return 1;
        }

        return ((int) substr($dernierCode, 1, 11)) + 1;
    }

    /**
     * Décision #2 : le magasin n'est journalisé qu'à la création — le
     * formulaire de modification ne l'expose jamais, le journaliser en
     * modification laisserait croire à un changement qui n'a pas eu lieu.
     */
    private function journaliser(Produit $produit, bool $estCreation, string $utilisateur): void
    {
        $nouvellesValeurs = [
            'reference' => $produit->getReference(),
            'libelle' => $produit->getLibelle(),
            'description' => $produit->getDescription(),
            'codeBarreProduit' => $produit->getCodeBarreProduit(),
        ];

        if ($estCreation) {
            $nouvellesValeurs['idMagasin'] = $produit->getMagasin()?->getIdMagasin();
        }

        $entree = $this->auditTrail->construire(
            action: $estCreation ? Action::CREATION : Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Produit',
            idEntite: $produit->getIdProduit(),
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: $nouvellesValeurs,
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
