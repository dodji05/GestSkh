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
