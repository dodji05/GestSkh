<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\EntreeStockRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EntreeStockRepository::class)]
#[ORM\Table(name: 'EntréeStock')]
class EntreeStock
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDEntréeStock', type: 'bigint')]
    private ?string $idEntreeStock = null;

    #[ORM\ManyToOne(targetEntity: Fournisseur::class)]
    #[ORM\JoinColumn(name: 'IDFournisseur', referencedColumnName: 'IDFournisseur', nullable: true)]
    private ?Fournisseur $fournisseur = null;

    #[ORM\Column(name: 'DateAppro', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateAppro = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'RefLivraison', type: 'string', length: 50, unique: true, nullable: false)]
    private ?string $refLivraison = null;

    // Dictionnaire A.5 : BIGINT déf. 0 (FK logique vers Magasin, sans FK réelle).
    #[ORM\Column(name: 'IDMagasin', type: 'bigint', nullable: false, options: ['default' => 0])]
    private ?string $idMagasin = '0';

    public function getIdEntreeStock(): ?string
    {
        return $this->idEntreeStock;
    }

    public function getFournisseur(): ?Fournisseur
    {
        return $this->fournisseur;
    }

    public function setFournisseur(?Fournisseur $fournisseur): void
    {
        $this->fournisseur = $fournisseur;
    }

    public function getDateAppro(): ?\DateTimeImmutable
    {
        return $this->dateAppro;
    }

    public function setDateAppro(?\DateTimeImmutable $dateAppro): void
    {
        $this->dateAppro = $dateAppro;
    }

    public function getSaisiPar(): ?string
    {
        return $this->saisiPar;
    }

    public function setSaisiPar(?string $saisiPar): void
    {
        $this->saisiPar = $saisiPar;
    }

    // Type date_immutable (et non datetime_immutable) : Dictionnaire A.5, "DATE, pas DATETIME".
    public function getSaisiLe(): ?\DateTimeImmutable
    {
        return $this->saisiLe;
    }

    public function setSaisiLe(?\DateTimeImmutable $saisiLe): void
    {
        $this->saisiLe = $saisiLe;
    }

    public function getRefLivraison(): ?string
    {
        return $this->refLivraison;
    }

    public function setRefLivraison(?string $refLivraison): void
    {
        $this->refLivraison = $refLivraison;
    }

    public function getIdMagasin(): ?string
    {
        return $this->idMagasin;
    }

    public function setIdMagasin(?string $idMagasin): void
    {
        $this->idMagasin = $idMagasin;
    }
}
