<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\ModifierCommandeCommande;
use App\Application\Result\ModifierCommandeResultat;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\CommandeDejaLivreeException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Modification d'un bon de commande (Cas 1, `ALC`) tant qu'aucun BL n'y est
 * associé — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3. Miroir de `CreerCommandeUseCase` pour les règles RG-VTE (client,
 * lignes, quantité, cohérence produit/magasin), mais SANS le mécanisme
 * snapshot/annulation/recréation d'un BL validé : une commande seule ne
 * touche jamais le stock (CLAUDE.md, invariants du stock), une mise à jour
 * en place de `Commande` et le remplacement intégral de ses `LigneCde`
 * suffisent.
 *
 * Contrôle de permission (`Permission::CREER_COMMANDE`) fait par le
 * contrôleur, jamais ici — même philosophie que `CreerCommandeUseCase`. Le
 * garde-fou d'ÉTAT (commande déjà livrée) est en revanche une règle
 * MÉTIER : il vit ici, levé via `CommandeDejaLivreeException`, AVANT toute
 * écriture — même patron que `AnnulationEntreeImpossibleException`
 * (`ModifierAnnulerEntreeStockUseCase`, M3).
 *
 * Transaction gérée MANUELLEMENT (`beginTransaction()`/`commit()`/
 * `rollBack()`), PAS via `EntityManagerInterface::wrapInTransaction()` —
 * même patron et même justification que `CreerCommandeUseCase` : les
 * exceptions métier attendues (`CommandeDejaLivreeException`, etc.) doivent
 * être RELANCÉES après rollback pour que le contrôleur les affiche comme
 * une erreur de formulaire, ce que `wrapInTransaction()` ne permet pas
 * (il encapsule aussi le rollback et masquerait cette distinction).
 */
final class ModifierCommandeUseCase
{
    private const APPLICATION = 'SYMFONY';

    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly AuditTrail $auditTrail,
        private readonly EtatCommandeCalculateur $etatCommandeCalculateur,
        private readonly GenerateurNumeroBonCommandeCas1 $generateurNumero,
    ) {
    }

    /**
     * @throws CommandeDejaLivreeException          au moins un BL déjà associé, ou type non-ALC
     * @throws ClientObligatoireException           RG-VTE-01, client manquant
     * @throws LigneRequiseException                 RG-VTE-01, aucune ligne
     * @throws QuantiteInvalideException             RG-VTE-02, quantité ≤ 0
     * @throws ProduitMagasinIncompatibleException   RG-VTE-04
     */
    public function execute(Commande $commande, ModifierCommandeCommande $donnees, string $utilisateur): ModifierCommandeResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $donnees, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
            CommandeDejaLivreeException|
            ClientObligatoireException|
            LigneRequiseException|
            QuantiteInvalideException|
            ProduitMagasinIncompatibleException $exception
        ) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->clear();

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->close();

            throw $exception;
        }
    }

    private function executeCoeur(Commande $commande, ModifierCommandeCommande $donnees, string $utilisateur): ModifierCommandeResultat
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('ModifierCommandeUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }

        // Garde-fou AVANT toute écriture : une commande déjà livrée (même
        // partiellement) ne peut plus être modifiée.
        if ('ENREGISTREE' !== $this->etatCommandeCalculateur->etatLivraison($commande)) {
            throw CommandeDejaLivreeException::pourModification();
        }

        // Garde-fou de TYPE (I-2, revue finale sous-lot ①) : seul un BC du
        // Cas 1 (`ALC`) passe par ce use case. Un BC de Cas 2 (`SBC`) ou
        // Cas 3 (`VD`) ne doit jamais être modifiable ici — sa régularisation
        // (numéro de BC définitif) est une opération distincte, réservée à
        // `REGULARISER_COMMANDE` (secrétaire/admin) ; le laisser passer ici
        // permettrait à un magasinier d'écraser le numéro provisoire en
        // contournant ce contrôle.
        if ('ALC' !== $commande->getType()) {
            throw CommandeDejaLivreeException::pourTypeNonModifiable();
        }

        // Capture de l'état AVANT modification (I-1, revue finale sous-lot
        // ①) : l'audit MODIFICATION doit journaliser l'ancien état, pas
        // seulement le nouveau — sinon impossible de reconstituer ce qui a
        // changé (CLAUDE.md, traçabilité). Capturé ICI, avant tout setter sur
        // `$commande` ou toute résolution de client/produit.
        $lignesAvant = [];
        foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligneAvant) {
            $lignesAvant[(string) $ligneAvant->getProduit()?->getIdProduit()] = $ligneAvant->getQuantite();
        }
        $etatAvant = [
            'idClient' => $commande->getClient()?->getIdClient(),
            'commun' => $commande->isCommun(),
            'dateCommande' => $commande->getDateCommande()?->format('Y-m-d'),
            'numeroBonCommande' => $commande->getNumeroBonCommande(),
            'lignes' => $lignesAvant,
        ];

        $client = $this->resoudreClientObligatoire($donnees->idClient);

        if ([] === $donnees->lignes) {
            throw LigneRequiseException::pourCommande();
        }

        foreach ($donnees->lignes as $ligne) {
            if ((int) $ligne->quantite <= 0) {
                throw QuantiteInvalideException::pourCommande();
            }
        }

        $commun = $donnees->commun ?? false;

        $premiereLigne = $donnees->lignes[0];
        $premierProduit = $this->resoudreProduit($premiereLigne->idProduit);
        $magasin = $premierProduit->getMagasin();

        if (!$magasin instanceof Magasin) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        $identifiantLegacy = IdentifiantLegacyTronque::pour($utilisateur, self::IDENTIFIANT_LEGACY_LONGUEUR_MAX);
        $maintenant = new \DateTimeImmutable();

        $numeroBonCommande = $donnees->numeroBonCommande;
        if (null === $numeroBonCommande || '' === $numeroBonCommande) {
            $numeroBonCommande = $this->generateurNumero->generer($magasin->getIdMagasin() ?? '0', $maintenant);
        }

        $commande->setClient($client);
        $commande->setIdMagasin($magasin->getIdMagasin());
        $commande->setCommun($commun);
        $commande->setDateCommande($donnees->dateCommande);
        $commande->setNumeroBonCommande($numeroBonCommande);
        $commande->setModifiePar($identifiantLegacy);
        $commande->setModifieLe($maintenant);

        // Remplacement intégral des lignes — pas de diff ligne-à-ligne,
        // même simplicité que la recréation d'un BL modifié (CLAUDE.md,
        // « Modification d'un BL validé ») mais sans mouvement de stock à
        // compenser puisqu'aucun BL n'existe encore (garde-fou ci-dessus).
        foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligneExistante) {
            $this->entityManager->remove($ligneExistante);
        }
        $this->entityManager->flush();

        $lignesAudit = [];

        foreach ($donnees->lignes as $index => $ligneDonnee) {
            $produit = 0 === $index ? $premierProduit : $this->resoudreProduit($ligneDonnee->idProduit);

            if ($index > 0 && !$commun) {
                $magasinProduit = $produit->getMagasin();
                if (!$magasinProduit instanceof Magasin || $magasinProduit->getIdMagasin() !== $magasin->getIdMagasin()) {
                    throw ProduitMagasinIncompatibleException::pourVente($magasin);
                }
            }

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($produit);
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite((int) $ligneDonnee->quantite);

            $this->entityManager->persist($ligneCde);

            $lignesAudit[(string) $produit->getIdProduit()] = (int) $ligneDonnee->quantite;
        }

        $this->entityManager->flush();

        $this->journaliserModification($commande, $utilisateur, $lignesAudit, $etatAvant);

        return new ModifierCommandeResultat($commande);
    }

    private function resoudreClientObligatoire(?string $idClient): Client
    {
        if (null === $idClient || '' === $idClient) {
            throw ClientObligatoireException::pourCommande();
        }

        $client = $this->clientRepository->find($idClient);

        if (!$client instanceof Client) {
            throw ClientObligatoireException::pourCommande();
        }

        return $client;
    }

    private function resoudreProduit(string $idProduit): Produit
    {
        $produit = $this->produitRepository->find($idProduit);

        if (!$produit instanceof Produit) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        return $produit;
    }

    /**
     * @param array<string, int>   $lignesAudit
     * @param array<string, mixed> $etatAvant
     */
    private function journaliserModification(Commande $commande, string $utilisateur, array $lignesAudit, array $etatAvant): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            anciennesValeurs: $etatAvant,
            nouvellesValeurs: [
                'idClient' => $commande->getClient()?->getIdClient(),
                'commun' => $commande->isCommun(),
                'dateCommande' => $commande->getDateCommande()?->format('Y-m-d'),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
