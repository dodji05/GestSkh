<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: StockRepository::class)]
#[ORM\Table(name: 'Stock')]
class Stock
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDStock', type: 'bigint')]
    private ?string $idStock = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, unique: true, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'QtéEnStock', type: 'bigint', nullable: true)]
    private ?string $quantiteEnStock = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ModifiéPar', type: 'string', length: 40, nullable: true)]
    private ?string $modifiePar = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: true)]
    private ?Produit $produit = null;

    public function getIdStock(): ?string
    {
        return $this->idStock;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    // Type bigint : Doctrine hydrate en string pour préserver la précision sur 32 bits.
    public function getQuantiteEnStock(): ?string
    {
        return $this->quantiteEnStock;
    }

    public function setQuantiteEnStock(?string $quantiteEnStock): void
    {
        $this->quantiteEnStock = $quantiteEnStock;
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

    public function getProduit(): ?Produit
    {
        return $this->produit;
    }

    public function setProduit(?Produit $produit): void
    {
        $this->produit = $produit;
    }
}
