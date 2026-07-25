<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\LoginRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LoginRepository::class)]
#[ORM\Table(name: 'Login')]
class Login
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDLogin', type: 'bigint')]
    private ?string $idLogin = null;

    // Stocké en clair en base (dette D7 — legacy). Ne jamais afficher ni logger cette valeur.
    #[ORM\Column(name: 'MotDePasse', type: 'string', length: 40, nullable: true)]
    private ?string $motDePasse = null;

    #[ORM\Column(name: 'Utilisateur', type: 'string', length: 40, nullable: true)]
    private ?string $utilisateur = null;

    #[ORM\Column(name: 'Administrateur', type: 'boolean', nullable: true)]
    private ?bool $administrateur = null;

    #[ORM\Column(name: 'CompteActif', type: 'boolean', nullable: true)]
    private ?bool $compteActif = null;

    #[ORM\Column(name: 'NumAgent', type: 'string', length: 50, nullable: true)]
    private ?string $numAgent = null;

    #[ORM\Column(name: 'CodeAgent', type: 'string', length: 50, unique: true, nullable: true)]
    private ?string $codeAgent = null;

    #[ORM\Column(name: 'DerniereConnexioon', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $derniereConnexion = null;

    #[ORM\Column(name: 'Role', type: 'string', length: 50, nullable: true)]
    private ?string $role = null;

    public function getIdLogin(): ?string
    {
        return $this->idLogin;
    }

    public function getMotDePasse(): ?string
    {
        return $this->motDePasse;
    }

    public function setMotDePasse(?string $motDePasse): void
    {
        $this->motDePasse = $motDePasse;
    }

    public function getUtilisateur(): ?string
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(?string $utilisateur): void
    {
        $this->utilisateur = $utilisateur;
    }

    public function isAdministrateur(): ?bool
    {
        return $this->administrateur;
    }

    public function setAdministrateur(?bool $administrateur): void
    {
        $this->administrateur = $administrateur;
    }

    public function isCompteActif(): ?bool
    {
        return $this->compteActif;
    }

    public function setCompteActif(?bool $compteActif): void
    {
        $this->compteActif = $compteActif;
    }

    public function getNumAgent(): ?string
    {
        return $this->numAgent;
    }

    public function setNumAgent(?string $numAgent): void
    {
        $this->numAgent = $numAgent;
    }

    public function getCodeAgent(): ?string
    {
        return $this->codeAgent;
    }

    public function setCodeAgent(?string $codeAgent): void
    {
        $this->codeAgent = $codeAgent;
    }

    public function getDerniereConnexion(): ?\DateTimeImmutable
    {
        return $this->derniereConnexion;
    }

    public function setDerniereConnexion(?\DateTimeImmutable $derniereConnexion): void
    {
        $this->derniereConnexion = $derniereConnexion;
    }

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function setRole(?string $role): void
    {
        $this->role = $role;
    }
}
