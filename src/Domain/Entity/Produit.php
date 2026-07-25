<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProduitRepository::class)]
#[ORM\Table(name: 'Produit')]
class Produit
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDProduit', type: 'bigint')]
    private ?string $idProduit = null;

    #[ORM\Column(name: 'Référence', type: 'string', length: 20, unique: true, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'Libellé', type: 'string', length: 40, nullable: true)]
    private ?string $libelle = null;

    #[ORM\Column(name: 'Description', type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\Column(name: 'ModifiéPar', type: 'string', length: 40, nullable: true)]
    private ?string $modifiePar = null;

    #[ORM\ManyToOne(targetEntity: Magasin::class)]
    #[ORM\JoinColumn(name: 'IDMagasin', referencedColumnName: 'IDMagasin', nullable: true)]
    private ?Magasin $magasin = null;

    #[ORM\Column(name: 'code_barre_produit', type: 'string', length: 50, nullable: true)]
    private ?string $codeBarreProduit = null;

    #[ORM\Column(name: 'prix', type: 'integer', nullable: true)]
    private ?int $prix = null;

    public function getIdProduit(): ?string
    {
        return $this->idProduit;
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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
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

    public function getMagasin(): ?Magasin
    {
        return $this->magasin;
    }

    public function setMagasin(?Magasin $magasin): void
    {
        $this->magasin = $magasin;
    }

    public function getCodeBarreProduit(): ?string
    {
        return $this->codeBarreProduit;
    }

    public function setCodeBarreProduit(?string $codeBarreProduit): void
    {
        $this->codeBarreProduit = $codeBarreProduit;
    }

    public function getPrix(): ?int
    {
        return $this->prix;
    }

    public function setPrix(?int $prix): void
    {
        $this->prix = $prix;
    }
}
