<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\LigneInventaireRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LigneInventaireRepository::class)]
#[ORM\Table(name: 'LigneInventaire', options: ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])]
#[ORM\Index(columns: ['IDInventaire'], name: 'idx_ligneinventaire_inventaire')]
#[ORM\Index(columns: ['IDProduit'], name: 'idx_ligneinventaire_produit')]
class LigneInventaire
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDLigneInventaire', type: 'bigint', options: ['unsigned' => true])]
    private ?string $idLigneInventaire = null;

    #[ORM\ManyToOne(targetEntity: Inventaire::class)]
    #[ORM\JoinColumn(name: 'IDInventaire', referencedColumnName: 'IDInventaire', nullable: false, onDelete: 'RESTRICT')]
    private ?Inventaire $inventaire = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: false, onDelete: 'RESTRICT')]
    private ?Produit $produit = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'Libellé', type: 'string', length: 100, nullable: true)]
    private ?string $libelle = null;

    #[ORM\Column(name: 'QtéThéorique', type: 'bigint', nullable: false)]
    private ?string $qteTheorique = null;

    #[ORM\Column(name: 'QtéComptée', type: 'bigint', nullable: true)]
    private ?string $qteComptee = null;

    #[ORM\Column(name: 'Écart', type: 'bigint', nullable: true)]
    private ?string $ecart = null;

    #[ORM\Column(name: 'Commentaire', type: 'text', nullable: true)]
    private ?string $commentaire = null;

    public function getIdLigneInventaire(): ?string
    {
        return $this->idLigneInventaire;
    }

    public function getInventaire(): ?Inventaire
    {
        return $this->inventaire;
    }

    public function setInventaire(?Inventaire $inventaire): void
    {
        $this->inventaire = $inventaire;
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

    public function getQteTheorique(): ?string
    {
        return $this->qteTheorique;
    }

    public function setQteTheorique(?string $qteTheorique): void
    {
        $this->qteTheorique = $qteTheorique;
    }

    public function getQteComptee(): ?string
    {
        return $this->qteComptee;
    }

    public function setQteComptee(?string $qteComptee): void
    {
        $this->qteComptee = $qteComptee;
    }

    public function getEcart(): ?string
    {
        return $this->ecart;
    }

    public function setEcart(?string $ecart): void
    {
        $this->ecart = $ecart;
    }

    public function getCommentaire(): ?string
    {
        return $this->commentaire;
    }

    public function setCommentaire(?string $commentaire): void
    {
        $this->commentaire = $commentaire;
    }
}
