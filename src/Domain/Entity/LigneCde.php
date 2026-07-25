<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LigneCdeRepository::class)]
#[ORM\Table(name: 'LigneCde')]
class LigneCde
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDLigneCommande', type: 'bigint')]
    private ?string $idLigneCommande = null;

    #[ORM\ManyToOne(targetEntity: Commande::class)]
    #[ORM\JoinColumn(name: 'IDCommande', referencedColumnName: 'IDCommande', nullable: false)]
    private ?Commande $commande = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'LibProd', type: 'string', length: 40, nullable: true)]
    private ?string $libProd = null;

    #[ORM\Column(name: 'Quantité', type: 'integer', nullable: false, options: ['default' => 0])]
    private ?int $quantite = 0;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: false)]
    private ?Produit $produit = null;

    public function getIdLigneCommande(): ?string
    {
        return $this->idLigneCommande;
    }

    public function getCommande(): ?Commande
    {
        return $this->commande;
    }

    public function setCommande(?Commande $commande): void
    {
        $this->commande = $commande;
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

    public function getQuantite(): ?int
    {
        return $this->quantite;
    }

    public function setQuantite(?int $quantite): void
    {
        $this->quantite = $quantite;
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
