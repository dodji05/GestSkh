<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\LigneBLRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LigneBLRepository::class)]
#[ORM\Table(name: 'LigneBL')]
class LigneBL
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDLigneBonLivraison', type: 'bigint')]
    private ?string $idLigneBonLivraison = null;

    #[ORM\Column(name: 'Quantité', type: 'bigint', nullable: true)]
    private ?string $quantite = null;

    #[ORM\ManyToOne(targetEntity: BonLivraison::class)]
    #[ORM\JoinColumn(name: 'IDBonLivraison', referencedColumnName: 'IDBonLivraison', nullable: false)]
    private ?BonLivraison $bonLivraison = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'LibProd', type: 'string', length: 40, nullable: true)]
    private ?string $libProd = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: false)]
    private ?Produit $produit = null;

    public function getIdLigneBonLivraison(): ?string
    {
        return $this->idLigneBonLivraison;
    }

    // Type bigint : Doctrine hydrate en string pour préserver la précision sur 32 bits.
    public function getQuantite(): ?string
    {
        return $this->quantite;
    }

    public function setQuantite(?string $quantite): void
    {
        $this->quantite = $quantite;
    }

    public function getBonLivraison(): ?BonLivraison
    {
        return $this->bonLivraison;
    }

    public function setBonLivraison(?BonLivraison $bonLivraison): void
    {
        $this->bonLivraison = $bonLivraison;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    public function getLibProd(): ?string
    {
        return $this->libProd;
    }

    public function setLibProd(?string $libProd): void
    {
        $this->libProd = $libProd;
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
