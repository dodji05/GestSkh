<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\MagasinRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MagasinRepository::class)]
#[ORM\Table(name: 'Magasin')]
class Magasin
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDMagasin', type: 'bigint')]
    private ?string $idMagasin = null;

    #[ORM\Column(name: 'NomMagasin', type: 'string', length: 50, nullable: true)]
    private ?string $nomMagasin = null;

    #[ORM\Column(name: 'EstActive', type: 'boolean', nullable: true)]
    private ?bool $estActive = null;

    #[ORM\ManyToOne(targetEntity: Magasinier::class)]
    #[ORM\JoinColumn(name: 'IDMagasinier', referencedColumnName: 'IDMagasinier', nullable: true)]
    private ?Magasinier $magasinier = null;

    public function getIdMagasin(): ?string
    {
        return $this->idMagasin;
    }

    public function getNomMagasin(): ?string
    {
        return $this->nomMagasin;
    }

    public function setNomMagasin(?string $nomMagasin): void
    {
        $this->nomMagasin = $nomMagasin;
    }

    public function isEstActive(): ?bool
    {
        return $this->estActive;
    }

    public function setEstActive(?bool $estActive): void
    {
        $this->estActive = $estActive;
    }

    public function getMagasinier(): ?Magasinier
    {
        return $this->magasinier;
    }

    public function setMagasinier(?Magasinier $magasinier): void
    {
        $this->magasinier = $magasinier;
    }
}
