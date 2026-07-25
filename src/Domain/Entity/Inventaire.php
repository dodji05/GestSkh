<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\InventaireRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: InventaireRepository::class)]
#[ORM\Table(name: 'Inventaire', options: ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])]
#[ORM\UniqueConstraint(name: 'uniq_inventaire_numinventaire', columns: ['NumInventaire'])]
#[ORM\Index(columns: ['IDMagasin'], name: 'idx_inventaire_magasin')]
class Inventaire
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDInventaire', type: 'bigint', options: ['unsigned' => true])]
    private ?string $idInventaire = null;

    // L'unicité est portée par #[ORM\UniqueConstraint] au niveau table, afin que la
    // contrainte reçoive un nom lisible (uniq_inventaire_numinventaire) plutôt qu'un hash.
    #[ORM\Column(name: 'NumInventaire', type: 'string', length: 50, nullable: false)]
    private ?string $numInventaire = null;

    #[ORM\ManyToOne(targetEntity: Magasin::class)]
    #[ORM\JoinColumn(name: 'IDMagasin', referencedColumnName: 'IDMagasin', nullable: false)]
    private ?Magasin $magasin = null;

    #[ORM\Column(name: 'Statut', type: 'string', length: 20, nullable: false)]
    private ?string $statut = null;

    #[ORM\Column(name: 'DateInventaire', type: 'date_immutable', nullable: false)]
    private ?\DateTimeImmutable $dateInventaire = null;

    #[ORM\Column(name: 'Commentaire', type: 'text', nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 180, nullable: false)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: false)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ValidePar', type: 'string', length: 180, nullable: true)]
    private ?string $validePar = null;

    #[ORM\Column(name: 'ValideLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $valideLe = null;

    public function getIdInventaire(): ?string
    {
        return $this->idInventaire;
    }

    public function getNumInventaire(): ?string
    {
        return $this->numInventaire;
    }

    public function setNumInventaire(?string $numInventaire): void
    {
        $this->numInventaire = $numInventaire;
    }

    public function getMagasin(): ?Magasin
    {
        return $this->magasin;
    }

    public function setMagasin(?Magasin $magasin): void
    {
        $this->magasin = $magasin;
    }

    public function getStatut(): ?string
    {
        return $this->statut;
    }

    public function setStatut(?string $statut): void
    {
        $this->statut = $statut;
    }

    public function getDateInventaire(): ?\DateTimeImmutable
    {
        return $this->dateInventaire;
    }

    public function setDateInventaire(?\DateTimeImmutable $dateInventaire): void
    {
        $this->dateInventaire = $dateInventaire;
    }

    public function getCommentaire(): ?string
    {
        return $this->commentaire;
    }

    public function setCommentaire(?string $commentaire): void
    {
        $this->commentaire = $commentaire;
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

    public function getValidePar(): ?string
    {
        return $this->validePar;
    }

    public function setValidePar(?string $validePar): void
    {
        $this->validePar = $validePar;
    }

    public function getValideLe(): ?\DateTimeImmutable
    {
        return $this->valideLe;
    }

    public function setValideLe(?\DateTimeImmutable $valideLe): void
    {
        $this->valideLe = $valideLe;
    }
}
