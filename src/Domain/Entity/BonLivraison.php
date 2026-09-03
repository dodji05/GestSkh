<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\BonLivraisonRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BonLivraisonRepository::class)]
#[ORM\Table(name: 'BonLivraison')]
class BonLivraison
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDBonLivraison', type: 'bigint')]
    private ?string $idBonLivraison = null;

    // Dictionnaire A.3 : BIGINT ∅ (FK logique vers Client, sans FK réelle en base).
    #[ORM\Column(name: 'IDClient', type: 'bigint', nullable: true)]
    private ?string $idClient = null;

    #[ORM\Column(name: 'DateLivraison', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateLivraison = null;

    #[ORM\Column(name: 'Observations', type: 'text', nullable: true)]
    private ?string $observations = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\ManyToOne(targetEntity: Commande::class)]
    #[ORM\JoinColumn(name: 'IDCommande', referencedColumnName: 'IDCommande', nullable: false)]
    private ?Commande $commande = null;

    #[ORM\Column(name: 'NumBonLivraison', type: 'string', length: 50, unique: true, nullable: false)]
    private ?string $numBonLivraison = null;

    #[ORM\Column(name: 'NumFacture', type: 'string', length: 50, nullable: true)]
    private ?string $numFacture = null;

    /**
     * CORRECTIF (03/09/2026) : la colonne réelle en base de production
     * s'appelle `NumFactureProfomat` — elle existe DÉJÀ côté legacy WinDev
     * (faute figée dans l'orthographe, même patron que `NomFourniseur`/
     * `DerniereConnexioon`), ce que la décision initiale du
     * 2026-08-23 (docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md)
     * n'avait pas identifié — elle affirmait à tort qu'aucune colonne
     * équivalente n'existait, et une colonne `NumProforma` séparée avait été
     * ajoutée par erreur (migrations/Version20260823210028.php). Corrigé
     * avant tout déploiement en production (la migration erronée n'a jamais
     * tourné hors environnement de développement) — voir la section
     * "Correctif" du document cité pour le détail. La propriété PHP
     * `$numProforma` / `getNumProforma()` / `setNumProforma()` est
     * inchangée, seul le nom de colonne réel change.
     */
    #[ORM\Column(name: 'NumFactureProfomat', type: 'string', length: 50, nullable: true)]
    private ?string $numProforma = null;

    // Dictionnaire A.3 : BIGINT déf. 0 (FK logique vers Magasin, sans FK réelle).
    #[ORM\Column(name: 'IDMagasin', type: 'bigint', nullable: false, options: ['default' => 0])]
    private ?string $idMagasin = '0';

    #[ORM\Column(name: 'commun', type: 'boolean', nullable: true)]
    private ?bool $commun = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\Column(name: 'ModifiePar', type: 'string', length: 50, nullable: true)]
    private ?string $modifiePar = null;

    public function getIdBonLivraison(): ?string
    {
        return $this->idBonLivraison;
    }

    public function getIdClient(): ?string
    {
        return $this->idClient;
    }

    public function setIdClient(?string $idClient): void
    {
        $this->idClient = $idClient;
    }

    public function getDateLivraison(): ?\DateTimeImmutable
    {
        return $this->dateLivraison;
    }

    public function setDateLivraison(?\DateTimeImmutable $dateLivraison): void
    {
        $this->dateLivraison = $dateLivraison;
    }

    public function getObservations(): ?string
    {
        return $this->observations;
    }

    public function setObservations(?string $observations): void
    {
        $this->observations = $observations;
    }

    public function getSaisiPar(): ?string
    {
        return $this->saisiPar;
    }

    public function setSaisiPar(?string $saisiPar): void
    {
        $this->saisiPar = $saisiPar;
    }

    public function getSaisiLe(): ?\DateTimeImmutable
    {
        return $this->saisiLe;
    }

    public function setSaisiLe(?\DateTimeImmutable $saisiLe): void
    {
        $this->saisiLe = $saisiLe;
    }

    public function getCommande(): ?Commande
    {
        return $this->commande;
    }

    public function setCommande(?Commande $commande): void
    {
        $this->commande = $commande;
    }

    public function getNumBonLivraison(): ?string
    {
        return $this->numBonLivraison;
    }

    public function setNumBonLivraison(?string $numBonLivraison): void
    {
        $this->numBonLivraison = $numBonLivraison;
    }

    public function getNumFacture(): ?string
    {
        return $this->numFacture;
    }

    public function setNumFacture(?string $numFacture): void
    {
        $this->numFacture = $numFacture;
    }

    /**
     * Vérification canonique « numéro de facture absent » : `null` ET
     * chaîne vide/blanche après `trim()` traités identiquement comme
     * « absent » (spec 2026-08-29-ecran-gestion-bons-livraison-design.md
     * §6). Unique définition de cette règle dans tout le module — utilisée
     * par la garde serveur de `MettreAJourFactureBonLivraisonUseCase` et par
     * l'affichage du bouton dans `BonLivraisonController::majFacture()`/
     * `liste()`.
     */
    public function aUnNumeroFacture(): bool
    {
        return null !== $this->numFacture && '' !== trim($this->numFacture);
    }

    public function getNumProforma(): ?string
    {
        return $this->numProforma;
    }

    public function setNumProforma(?string $numProforma): void
    {
        $this->numProforma = $numProforma;
    }

    public function getIdMagasin(): ?string
    {
        return $this->idMagasin;
    }

    public function setIdMagasin(?string $idMagasin): void
    {
        $this->idMagasin = $idMagasin;
    }

    public function isCommun(): ?bool
    {
        return $this->commun;
    }

    public function setCommun(?bool $commun): void
    {
        $this->commun = $commun;
    }

    public function getModifieLe(): ?\DateTimeImmutable
    {
        return $this->modifieLe;
    }

    public function setModifieLe(?\DateTimeImmutable $modifieLe): void
    {
        $this->modifieLe = $modifieLe;
    }

    public function getModifiePar(): ?string
    {
        return $this->modifiePar;
    }

    public function setModifiePar(?string $modifiePar): void
    {
        $this->modifiePar = $modifiePar;
    }
}
