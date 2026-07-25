<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\LigneEntreStockRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LigneEntreStockRepository::class)]
#[ORM\Table(name: 'LigneEntreStock')]
class LigneEntreStock
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDLigneEntreStock', type: 'bigint')]
    private ?string $idLigneEntreStock = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: false)]
    private ?Produit $produit = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'Libellé', type: 'string', length: 50, nullable: true)]
    private ?string $libelle = null;

    #[ORM\Column(name: 'Quantité', type: 'integer', nullable: false, options: ['default' => 0])]
    private ?int $quantite = 0;

    #[ORM\ManyToOne(targetEntity: EntreeStock::class)]
    #[ORM\JoinColumn(name: 'IDEntréeStock', referencedColumnName: 'IDEntréeStock', nullable: true)]
    private ?EntreeStock $entreeStock = null;

    public function getIdLigneEntreStock(): ?string
    {
        return $this->idLigneEntreStock;
    }

    public function getProduit(): ?Produit
    {
        return $this->produit;
    }

    public function setProduit(?Produit $produit): void
    {
        $this->produit = $produit;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    public function getLibelle(): ?string
    {
        return $this->libelle;
    }

    public function setLibelle(?string $libelle): void
    {
        $this->libelle = $libelle;
    }

    public function getQuantite(): ?int
    {
        return $this->quantite;
    }

    public function setQuantite(?int $quantite): void
    {
        $this->quantite = $quantite;
    }

    public function getEntreeStock(): ?EntreeStock
    {
        return $this->entreeStock;
    }

    public function setEntreeStock(?EntreeStock $entreeStock): void
    {
        $this->entreeStock = $entreeStock;
    }
}
