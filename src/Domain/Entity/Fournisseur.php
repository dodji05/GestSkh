<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\FournisseurRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: FournisseurRepository::class)]
#[ORM\Table(name: 'Fournisseur')]
class Fournisseur
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDFournisseur', type: 'bigint')]
    private ?string $idFournisseur = null;

    #[ORM\Column(name: 'NomFourniseur', type: 'string', length: 200, nullable: true)]
    private ?string $nomFournisseur = null;

    #[ORM\Column(name: 'Téléphone', type: 'string', length: 20, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(name: 'Observations', type: 'text', nullable: true)]
    private ?string $observations = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\Column(name: 'ModifiéPar', type: 'string', length: 40, nullable: true)]
    private ?string $modifiePar = null;

    #[ORM\Column(name: 'NuméroIFU', type: 'string', length: 50, nullable: true, options: ['default' => '0'])]
    private ?string $numeroIfu = '0';

    public function getIdFournisseur(): ?string
    {
        return $this->idFournisseur;
    }

    public function getNomFournisseur(): ?string
    {
        return $this->nomFournisseur;
    }

    public function setNomFournisseur(?string $nomFournisseur): void
    {
        $this->nomFournisseur = $nomFournisseur;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getObservations(): ?string
    {
        return $this->observations;
    }

    public function setObservations(?string $observations): void
    {
        $this->observations = $observations;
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

    public function getNumeroIfu(): ?string
    {
        return $this->numeroIfu;
    }

    public function setNumeroIfu(?string $numeroIfu): void
    {
        $this->numeroIfu = $numeroIfu;
    }
}
