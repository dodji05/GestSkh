<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CommandeRepository::class)]
#[ORM\Table(name: 'Commande')]
class Commande
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDCommande', type: 'bigint')]
    private ?string $idCommande = null;

    #[ORM\Column(name: 'DateCommande', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateCommande = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'IDClient', referencedColumnName: 'IDClient', nullable: false)]
    private ?Client $client = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: false)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ModifiéPar', type: 'string', length: 40, nullable: false)]
    private ?string $modifiePar = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\Column(name: 'NuméroBonCommande', type: 'string', length: 50, nullable: true)]
    private ?string $numeroBonCommande = null;

    #[ORM\Column(name: 'Esttraite', type: 'boolean', nullable: false, options: ['default' => 0])]
    private ?bool $estTraitee = false;

    #[ORM\Column(name: 'EstCompleted', type: 'boolean', nullable: false, options: ['default' => 0])]
    private ?bool $estCompleted = false;

    #[ORM\Column(name: 'type', type: 'string', length: 50, nullable: false)]
    private ?string $type = null;

    #[ORM\Column(name: 'EstRegularise', type: 'boolean', nullable: false, options: ['default' => 0])]
    private ?bool $estRegularise = false;

    #[ORM\Column(name: 'RefBonLivraison', type: 'string', length: 50, nullable: true)]
    private ?string $refBonLivraison = null;

    #[ORM\Column(name: 'DateDeRegularisation', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateDeRegularisation = null;

    // Dictionnaire A.1 : BIGINT déf. 0 (FK logique vers Magasin, sans FK réelle).
    #[ORM\Column(name: 'IDMagasin', type: 'bigint', nullable: false, options: ['default' => 0])]
    private ?string $idMagasin = '0';

    #[ORM\Column(name: 'commun', type: 'boolean', nullable: true)]
    private ?bool $commun = null;

    public function getIdCommande(): ?string
    {
        return $this->idCommande;
    }

    public function getDateCommande(): ?\DateTimeImmutable
    {
        return $this->dateCommande;
    }

    public function setDateCommande(?\DateTimeImmutable $dateCommande): void
    {
        $this->dateCommande = $dateCommande;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(?Client $client): void
    {
        $this->client = $client;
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

    public function getModifiePar(): ?string
    {
        return $this->modifiePar;
    }

    public function setModifiePar(?string $modifiePar): void
    {
        $this->modifiePar = $modifiePar;
    }

    public function getModifieLe(): ?\DateTimeImmutable
    {
        return $this->modifieLe;
    }

    public function setModifieLe(?\DateTimeImmutable $modifieLe): void
    {
        $this->modifieLe = $modifieLe;
    }

    public function getNumeroBonCommande(): ?string
    {
        return $this->numeroBonCommande;
    }

    public function setNumeroBonCommande(?string $numeroBonCommande): void
    {
        $this->numeroBonCommande = $numeroBonCommande;
    }

    public function isEstTraitee(): ?bool
    {
        return $this->estTraitee;
    }

    public function setEstTraitee(?bool $estTraitee): void
    {
        $this->estTraitee = $estTraitee;
    }

    public function isEstCompleted(): ?bool
    {
        return $this->estCompleted;
    }

    public function setEstCompleted(?bool $estCompleted): void
    {
        $this->estCompleted = $estCompleted;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    public function isEstRegularise(): ?bool
    {
        return $this->estRegularise;
    }

    public function setEstRegularise(?bool $estRegularise): void
    {
        $this->estRegularise = $estRegularise;
    }

    /**
     * UC-M4-04 — précondition « BC en attente de régularisation » (SFD,
     * RG-VTE-08 : colonne Condition « BC en attente »). Méthode CALCULÉE
     * (patron `isCommun()`/`isEstRegularise()` ci-dessous, CLAUDE.md règle 8 —
     * « statuts encodés par flags → méthodes calculées, aucune colonne
     * ajoutée »), pas une nouvelle colonne.
     *
     * Triplet EXACT de flags déjà normatif dans
     * `CommandeRepository::listerEnAttenteDeRegularisationVisiblesPar()`
     * (`Esttraite=1 AND EstCompleted=0 AND EstRegularise=0`) + `type='SBC'`
     * en défense en profondeur — les deux DOIVENT rester synchronisés, ils
     * portent la même règle à deux endroits (filtre SQL du listing vs
     * vérification en mémoire sur une commande déjà chargée par ID).
     *
     * Fix Critical (revue whole-branch, sous-lot ③, finding C-1) : une
     * commande Cas 1 (`ALC`, `CreerCommandeUseCase`) a AUSSI
     * `EstRegularise=false` par défaut — ne teste JAMAIS `EstRegularise`
     * seul pour décider qu'un BC est éligible à la régularisation.
     */
    public function estEnAttenteDeRegularisation(): bool
    {
        return true === $this->estTraitee
            && false === $this->estCompleted
            && false === $this->estRegularise
            && 'SBC' === $this->type;
    }

    /**
     * Vrai quand cette Commande a été auto-générée EN MÊME TEMPS que son
     * BonLivraison (Cas 2 SBC non régularisé, ou Cas 3 VD) — elle reste
     * alors liée au cycle de vie du BL : le supprimer/le modifier doit
     * supprimer/resynchroniser cette Commande en cascade (spec
     * 2026-08-27-ecran-resume-bl-design.md §3). Méthode CALCULÉE (CLAUDE.md
     * règle 8), aucune colonne ajoutée.
     *
     * Faux pour Cas 1 (`ALC`, Commande indépendante du cycle de vie du BL)
     * ET pour un SBC déjà régularisé (`EstRegularise=true`) : une fois
     * régularisée, la Commande porte le vrai numéro de BC du client et n'a
     * plus de raison d'être liée au BL qui l'a fait naître — traitée comme
     * le Cas 1 (décision explicite, spec §1).
     */
    public function estAutoGenereeModifiable(): bool
    {
        if ('VD' === $this->type) {
            return true;
        }

        return 'SBC' === $this->type && false === $this->estRegularise;
    }

    public function getRefBonLivraison(): ?string
    {
        return $this->refBonLivraison;
    }

    public function setRefBonLivraison(?string $refBonLivraison): void
    {
        $this->refBonLivraison = $refBonLivraison;
    }

    public function getDateDeRegularisation(): ?\DateTimeImmutable
    {
        return $this->dateDeRegularisation;
    }

    public function setDateDeRegularisation(?\DateTimeImmutable $dateDeRegularisation): void
    {
        $this->dateDeRegularisation = $dateDeRegularisation;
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
}
