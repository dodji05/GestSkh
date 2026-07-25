<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\AuditLogRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AuditLogRepository::class)]
#[ORM\Table(name: 'AuditLog', options: ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])]
#[ORM\Index(columns: ['DateAction'], name: 'idx_auditlog_dateaction')]
#[ORM\Index(columns: ['Entite', 'IDEntite'], name: 'idx_auditlog_entite_identite')]
#[ORM\Index(columns: ['Utilisateur'], name: 'idx_auditlog_utilisateur')]
#[ORM\Index(columns: ['Action'], name: 'idx_auditlog_action')]
#[ORM\Index(columns: ['NumDocument'], name: 'idx_auditlog_numdocument')]
class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDAudit', type: 'bigint')]
    private ?string $idAudit = null;

    #[ORM\Column(name: 'DateAction', type: 'datetime_immutable')]
    private \DateTimeImmutable $dateAction;

    #[ORM\Column(name: 'Utilisateur', type: 'string', length: 180)]
    private string $utilisateur;

    #[ORM\Column(name: 'SessionId', type: 'string', length: 64, nullable: true)]
    private ?string $sessionId = null;

    #[ORM\Column(name: 'Action', type: 'string', length: 40)]
    private string $action;

    #[ORM\Column(name: 'Entite', type: 'string', length: 50, nullable: true)]
    private ?string $entite = null;

    #[ORM\Column(name: 'IDEntite', type: 'bigint', nullable: true)]
    private ?string $idEntite = null;

    #[ORM\Column(name: 'NumDocument', type: 'string', length: 50, nullable: true)]
    private ?string $numDocument = null;

    #[ORM\Column(name: 'IDMagasin', type: 'bigint', nullable: true)]
    private ?string $idMagasin = null;

    #[ORM\Column(name: 'Motif', type: 'string', length: 255, nullable: true)]
    private ?string $motif = null;

    #[ORM\Column(name: 'AnciennesValeurs', type: 'json', nullable: true)]
    private ?array $anciennesValeurs = null;

    #[ORM\Column(name: 'NouvellesValeurs', type: 'json', nullable: true)]
    private ?array $nouvellesValeurs = null;

    #[ORM\Column(name: 'Application', type: 'string', length: 10)]
    private string $application;

    public function __construct(
        \DateTimeImmutable $dateAction,
        string $utilisateur,
        string $action,
        string $application,
        ?string $sessionId = null,
        ?string $entite = null,
        ?string $idEntite = null,
        ?string $numDocument = null,
        ?string $idMagasin = null,
        ?string $motif = null,
        ?array $anciennesValeurs = null,
        ?array $nouvellesValeurs = null,
    ) {
        $this->dateAction = $dateAction;
        $this->utilisateur = $utilisateur;
        $this->action = $action;
        $this->application = $application;
        $this->sessionId = $sessionId;
        $this->entite = $entite;
        $this->idEntite = $idEntite;
        $this->numDocument = $numDocument;
        $this->idMagasin = $idMagasin;
        $this->motif = $motif;
        $this->anciennesValeurs = $anciennesValeurs;
        $this->nouvellesValeurs = $nouvellesValeurs;
    }

    public function getIdAudit(): ?string
    {
        return $this->idAudit;
    }

    public function getDateAction(): \DateTimeImmutable
    {
        return $this->dateAction;
    }

    public function getUtilisateur(): string
    {
        return $this->utilisateur;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getEntite(): ?string
    {
        return $this->entite;
    }

    public function getIdEntite(): ?string
    {
        return $this->idEntite;
    }

    public function getNumDocument(): ?string
    {
        return $this->numDocument;
    }

    public function getIdMagasin(): ?string
    {
        return $this->idMagasin;
    }

    public function getMotif(): ?string
    {
        return $this->motif;
    }

    public function getAnciennesValeurs(): ?array
    {
        return $this->anciennesValeurs;
    }

    public function getNouvellesValeurs(): ?array
    {
        return $this->nouvellesValeurs;
    }

    public function getApplication(): string
    {
        return $this->application;
    }
}
