<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\BonLivraison;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mise à jour du numéro de facture d'un bon de livraison déjà validé (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.2) — EXCEPTION
 * CIBLÉE ET DOCUMENTÉE au mécanisme CLAUDE.md « Modification d'un BL validé »
 * (snapshot/restockage/suppression/recréation), du même type que les
 * exceptions déjà actées pour `user.IDMagasin`/`BonLivraison.NumProforma` :
 * `NumFacture` est un champ purement administratif, sans lien avec le stock
 * ni les quantités livrées — contrairement aux champs déjà couverts par le
 * mécanisme lourd. `UPDATE` direct, transaction unique (CLAUDE.md règle 5).
 *
 * `BonLivraison` N'IMPLÉMENTE PAS `Audited` : l'entité a déjà des écritures
 * étage-1 explicites ailleurs (`ModifierAnnulerBonLivraisonUseCase::supprimerAvecAudit()`,
 * `Action::SUPPRESSION`). L'implémenter en plus doublerait l'audit sur CE
 * mécanisme existant à chaque suppression/recréation — précédent inverse
 * documenté dans `ModifierMagasinierUseCase` (`Magasinier implements Audited`,
 * donc PAS d'appel manuel à `AuditTrail` — même règle appliquée dans l'autre
 * sens ici : `BonLivraison` n'implémente pas `Audited`, donc appel manuel
 * obligatoire).
 *
 * Garde métier (refus si `NumFacture` déjà renseigné) : vit ICI, jamais dans
 * le contrôleur (CLAUDE.md règle 3). `null` ET chaîne vide/blanche traités
 * identiquement comme « absent » (spec §6).
 *
 * Aucun verrou pessimiste : TOCTOU accepté, conséquence limitée à un
 * écrasement d'un numéro de facture par un autre acteur, pas un problème de
 * stock/cohérence (spec §6).
 */
final class MettreAJourFactureBonLivraisonUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * `BonLivraison.ModifiePar` : VARCHAR(50), SEULE exception de longueur
     * parmi les colonnes legacy `ModifiéPar`/`ModifiePar` — voir le docblock
     * de `IdentifiantLegacyTronque` (toutes ses sœurs sont VARCHAR(40)).
     */
    private const MODIFIE_PAR_LONGUEUR_MAX = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    public function execute(BonLivraison $bonLivraison, string $numFacture, string $utilisateur): BonLivraison
    {
        return $this->entityManager->wrapInTransaction(function () use ($bonLivraison, $numFacture, $utilisateur): BonLivraison {
            $numFactureActuel = $bonLivraison->getNumFacture();

            if ($bonLivraison->aUnNumeroFacture()) {
                throw NumeroFactureDejaRenseigneException::pourBonLivraison((string) $bonLivraison->getNumBonLivraison());
            }

            $bonLivraison->setNumFacture($numFacture);
            $bonLivraison->setModifiePar(IdentifiantLegacyTronque::pour($utilisateur, self::MODIFIE_PAR_LONGUEUR_MAX));
            $bonLivraison->setModifieLe(new \DateTimeImmutable());

            $entree = $this->auditTrail->construire(
                action: Action::MODIFICATION,
                utilisateur: $utilisateur,
                application: self::APPLICATION,
                entite: 'BonLivraison',
                idEntite: $bonLivraison->getIdBonLivraison(),
                numDocument: $bonLivraison->getNumBonLivraison(),
                idMagasin: $bonLivraison->getIdMagasin(),
                motif: 'Mise à jour du numéro de facture',
                anciennesValeurs: ['numFacture' => $numFactureActuel],
                nouvellesValeurs: ['numFacture' => $numFacture],
            );

            $this->entityManager->persist($bonLivraison);
            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            return $bonLivraison;
        });
    }
}
