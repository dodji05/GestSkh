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
    #[ORM\Column(name: 'IDAudit', type: 'bigint', options: ['unsigned' => true])]
    private ?string $idAudit = null;

    #[ORM\Column(name: 'DateAction', type: 'datetime_immutable_ms')]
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

    // Dictionnaire B.4 : LONGTEXT JSON (et non JSON natif MySQL). Le stockage
    // reste du texte libre : la sémantique JSON est garantie applicativement, pas
    // par le SGBD. Raison : cohabitation (CLAUDE.md règle 7) — l'application
    // WinDev écrit aussi dans AuditLog, et une colonne JSON native REJETTERAIT
    // en dur toute écriture WinDev non strictement valide. L'encodage/décodage
    // est donc fait à la main ci-dessous ; l'API publique reste `?array`.
    #[ORM\Column(name: 'AnciennesValeurs', type: 'text', nullable: true)]
    private ?string $anciennesValeurs = null;

    #[ORM\Column(name: 'NouvellesValeurs', type: 'text', nullable: true)]
    private ?string $nouvellesValeurs = null;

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
        $this->anciennesValeurs = self::encoderJson($anciennesValeurs);
        $this->nouvellesValeurs = self::encoderJson($nouvellesValeurs);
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

    /**
     * @throws \JsonException si la colonne contient du texte non-JSON (écriture
     *                        WinDev malformée) — échec bruyant plutôt que perte
     *                        silencieuse de la piste d'audit.
     */
    public function getAnciennesValeurs(): ?array
    {
        return self::decoderJson($this->anciennesValeurs);
    }

    /**
     * @throws \JsonException si la colonne contient du texte non-JSON.
     */
    public function getNouvellesValeurs(): ?array
    {
        return self::decoderJson($this->nouvellesValeurs);
    }

    public function getApplication(): string
    {
        return $this->application;
    }

    /**
     * @param array<array-key, mixed>|null $valeurs
     */
    private static function encoderJson(?array $valeurs): ?string
    {
        if ($valeurs === null) {
            return null;
        }

        return json_encode($valeurs, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function decoderJson(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        /** @var array<array-key, mixed> $decode */
        $decode = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return $decode;
    }
}
