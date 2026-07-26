<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\MagasinierRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MagasinierRepository::class)]
#[ORM\Table(name: 'Magasinier')]
class Magasinier implements Audited
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDMagasinier', type: 'bigint')]
    private ?string $idMagasinier = null;

    #[ORM\Column(name: 'Nom', type: 'string', length: 200, nullable: true)]
    private ?string $nom = null;

    #[ORM\Column(name: 'Prenom', type: 'string', length: 200, nullable: true)]
    private ?string $prenom = null;

    #[ORM\Column(name: 'Téléphone', type: 'string', length: 200, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(name: 'type', type: 'string', length: 50, nullable: true)]
    private ?string $type = null;

    #[ORM\Column(name: 'EstActive', type: 'boolean', nullable: true)]
    private ?bool $estActive = null;

    // Colonne "bbb" volontairement non mappée (résiduelle, sans signification connue — Dictionnaire A.12).

    public function getIdMagasinier(): ?string
    {
        return $this->idMagasinier;
    }

    public function getNom(): ?string
    {
        return $this->nom;
    }

    public function setNom(?string $nom): void
    {
        $this->nom = $nom;
    }

    public function getPrenom(): ?string
    {
        return $this->prenom;
    }

    public function setPrenom(?string $prenom): void
    {
        $this->prenom = $prenom;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    public function isEstActive(): ?bool
    {
        return $this->estActive;
    }

    public function setEstActive(?bool $estActive): void
    {
        $this->estActive = $estActive;
    }
}
