<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Repository\MouvementStockRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MouvementStockRepository::class)]
#[ORM\Table(name: 'MouvementStock', options: ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])]
// Index simple sur la colonne de FK : Doctrine l'ajoute de toute façon (index
// implicite de clé étrangère) ; le déclarer ici lui donne un nom lisible plutôt
// qu'un hash (IDX_A1036E5C429B6720) et garde `migrations:diff` silencieux.
#[ORM\Index(columns: ['IDProduit'], name: 'idx_mouvementstock_produit')]
#[ORM\Index(columns: ['IDProduit', 'SaisiLe'], name: 'idx_mouvementstock_produit_saisile')]
#[ORM\Index(columns: ['IDMagasin', 'SaisiLe'], name: 'idx_mouvementstock_magasin_saisile')]
#[ORM\Index(columns: ['TypeDocumentSource', 'IDDocumentSource'], name: 'idx_mouvementstock_typedoc_iddoc')]
#[ORM\Index(columns: ['TypeMouvement'], name: 'idx_mouvementstock_typemouvement')]
#[ORM\Index(columns: ['SaisiLe'], name: 'idx_mouvementstock_saisile')]
#[ORM\Index(columns: ['Application'], name: 'idx_mouvementstock_application')]
// Index de la FK auto-référente : déclaré explicitement pour porter un nom lisible
// (sinon Doctrine génère un hash opaque du type IDX_A1036E5C21AF6C08).
#[ORM\Index(columns: ['IDMouvementCompense'], name: 'idx_mouvementstock_mouvementcompense')]
class MouvementStock
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'IDMouvement', type: 'bigint', options: ['unsigned' => true])]
    private ?string $idMouvement = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(name: 'IDProduit', referencedColumnName: 'IDProduit', nullable: false, onDelete: 'RESTRICT')]
    private Produit $produit;

    // Dictionnaire B.1 : BIGINT NOT NULL. Convention du projet pour les BIGINT :
    // propriété PHP `string` (Doctrine hydrate les bigint en chaîne — cf. stockAvant).
    #[ORM\Column(name: 'IDMagasin', type: 'bigint')]
    private string $idMagasin;

    #[ORM\Column(name: 'TypeMouvement', type: 'string', length: 30)]
    private string $typeMouvement;

    // Dictionnaire B.1 : CHAR(1) — `fixed` produit CHAR plutôt que VARCHAR.
    #[ORM\Column(name: 'Sens', type: 'string', length: 1, options: ['fixed' => true])]
    private string $sens;

    #[ORM\Column(name: 'Quantité', type: 'bigint')]
    private string $quantite;

    #[ORM\Column(name: 'Origine', type: 'string', length: 10)]
    private string $origine;

    #[ORM\Column(name: 'Application', type: 'string', length: 10)]
    private string $application;

    #[ORM\Column(name: 'TypeDocumentSource', type: 'string', length: 20)]
    private string $typeDocumentSource;

    #[ORM\Column(name: 'IDDocumentSource', type: 'bigint', nullable: true)]
    private ?string $idDocumentSource = null;

    #[ORM\Column(name: 'IDLigneDocumentSource', type: 'bigint', nullable: true)]
    private ?string $idLigneDocumentSource = null;

    #[ORM\Column(name: 'NumDocumentSource', type: 'string', length: 50, nullable: true)]
    private ?string $numDocumentSource = null;

    #[ORM\Column(name: 'TypeTiers', type: 'string', length: 15, nullable: true)]
    private ?string $typeTiers = null;

    #[ORM\Column(name: 'IDTiers', type: 'bigint', nullable: true)]
    private ?string $idTiers = null;

    #[ORM\Column(name: 'NomTiers', type: 'string', length: 200, nullable: true)]
    private ?string $nomTiers = null;

    #[ORM\Column(name: 'StockAvant', type: 'bigint')]
    private string $stockAvant;

    #[ORM\Column(name: 'StockAprès', type: 'bigint')]
    private string $stockApres;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'IDMouvementCompense', referencedColumnName: 'IDMouvement', nullable: true)]
    private ?self $mouvementCompense = null;

    #[ORM\Column(name: 'PrixUnitaire', type: 'decimal', precision: 15, scale: 2, nullable: true)]
    private ?string $prixUnitaire = null;

    #[ORM\Column(name: 'Commentaire', type: 'text', nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column(name: 'SaisiPar', type: 'string', length: 180)]
    private string $saisiPar;

    #[ORM\Column(name: 'SaisiLe', type: 'datetime_immutable_ms')]
    private \DateTimeImmutable $saisiLe;

    public function __construct(
        Produit $produit,
        string $idMagasin,
        string $typeMouvement,
        string $sens,
        string $quantite,
        string $origine,
        string $application,
        string $typeDocumentSource,
        string $stockAvant,
        string $stockApres,
        string $saisiPar,
        \DateTimeImmutable $saisiLe,
        ?string $idDocumentSource = null,
        ?string $idLigneDocumentSource = null,
        ?string $numDocumentSource = null,
        ?string $typeTiers = null,
        ?string $idTiers = null,
        ?string $nomTiers = null,
        ?self $mouvementCompense = null,
        ?string $commentaire = null,
    ) {
        $this->produit = $produit;
        $this->idMagasin = $idMagasin;
        $this->typeMouvement = $typeMouvement;
        $this->sens = $sens;
        $this->quantite = $quantite;
        $this->origine = $origine;
        $this->application = $application;
        $this->typeDocumentSource = $typeDocumentSource;
        $this->stockAvant = $stockAvant;
        $this->stockApres = $stockApres;
        $this->saisiPar = $saisiPar;
        $this->saisiLe = $saisiLe;
        $this->idDocumentSource = $idDocumentSource;
        $this->idLigneDocumentSource = $idLigneDocumentSource;
        $this->numDocumentSource = $numDocumentSource;
        $this->typeTiers = $typeTiers;
        $this->idTiers = $idTiers;
        $this->nomTiers = $nomTiers;
        $this->mouvementCompense = $mouvementCompense;
        $this->commentaire = $commentaire;
    }

    public function getIdMouvement(): ?string
    {
        return $this->idMouvement;
    }

    public function getProduit(): Produit
    {
        return $this->produit;
    }

    public function getIdMagasin(): string
    {
        return $this->idMagasin;
    }

    public function getTypeMouvement(): string
    {
        return $this->typeMouvement;
    }

    public function getSens(): string
    {
        return $this->sens;
    }

    public function getQuantite(): string
    {
        return $this->quantite;
    }

    public function getOrigine(): string
    {
        return $this->origine;
    }

    public function getApplication(): string
    {
        return $this->application;
    }

    public function getTypeDocumentSource(): string
    {
        return $this->typeDocumentSource;
    }

    public function getIdDocumentSource(): ?string
    {
        return $this->idDocumentSource;
    }

    public function getIdLigneDocumentSource(): ?string
    {
        return $this->idLigneDocumentSource;
    }

    public function getNumDocumentSource(): ?string
    {
        return $this->numDocumentSource;
    }

    public function getTypeTiers(): ?string
    {
        return $this->typeTiers;
    }

    public function getIdTiers(): ?string
    {
        return $this->idTiers;
    }

    public function getNomTiers(): ?string
    {
        return $this->nomTiers;
    }

    public function getStockAvant(): string
    {
        return $this->stockAvant;
    }

    public function getStockApres(): string
    {
        return $this->stockApres;
    }

    public function getMouvementCompense(): ?self
    {
        return $this->mouvementCompense;
    }

    public function getPrixUnitaire(): ?string
    {
        return $this->prixUnitaire;
    }

    public function getCommentaire(): ?string
    {
        return $this->commentaire;
    }

    public function getSaisiPar(): string
    {
        return $this->saisiPar;
    }

    public function getSaisiLe(): \DateTimeImmutable
    {
        return $this->saisiLe;
    }
}
