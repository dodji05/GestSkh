<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\ClientRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ClientRepository::class)]
#[ORM\Table(name: 'Client')]
class Client
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDClient', type: 'bigint')]
    private ?string $idClient = null;

    #[ORM\Column(name: 'NuméroIFU', type: 'string', length: 50, nullable: true, options: ['default' => '0'])]
    private ?string $numeroIfu = '0';

    #[ORM\Column(name: 'Nom', type: 'string', length: 200, nullable: true)]
    private ?string $nom = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 40, nullable: true)]
    private ?string $saisiPar = null;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $saisiLe = null;

    #[ORM\Column(name: 'ModifiéPar', type: 'string', length: 40, nullable: true)]
    private ?string $modifiePar = null;

    #[ORM\Column(name: 'ModifiéLe', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $modifieLe = null;

    #[ORM\Column(name: 'Téléphone', type: 'string', length: 20, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(name: 'Email', type: 'string', length: 50, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(name: 'Codeclient', type: 'string', length: 50, nullable: true)]
    private ?string $codeClient = null;

    public function getIdClient(): ?string
    {
        return $this->idClient;
    }

    public function getNumeroIfu(): ?string
    {
        return $this->numeroIfu;
    }

    public function setNumeroIfu(?string $numeroIfu): void
    {
        $this->numeroIfu = $numeroIfu;
    }

    public function getNom(): ?string
    {
        return $this->nom;
    }

    public function setNom(?string $nom): void
    {
        $this->nom = $nom;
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

    public function getModifiePar(): ?string
    {
        return $this->modifiePar;
    }

    public function setModifiePar(?string $modifiePar): void
    {
        $this->modifiePar = $modifiePar;
    }

    public function getModifieLe(): ?\DateTimeImmutable
    {
        return $this->modifieLe;
    }

    public function setModifieLe(?\DateTimeImmutable $modifieLe): void
    {
        $this->modifieLe = $modifieLe;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
    }

    public function getCodeClient(): ?string
    {
        return $this->codeClient;
    }

    public function setCodeClient(?string $codeClient): void
    {
        $this->codeClient = $codeClient;
    }
}
