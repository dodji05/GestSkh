<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Result\ModifierAnnulerLignesBonLivraisonCommunesResultat;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Produit;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-06/07 — variante LIGNE À LIGNE de `ModifierAnnulerBonLivraisonUseCase`
 * (Tâche 2 de ce sous-lot), applicable UNIQUEMENT à un `BonLivraison.commun
 * === true` traité par un utilisateur NON-administrateur.
 *
 * RAISON D'ÊTRE (docs/Lot3/10_Securite.md §2, cité dans le brief) : « Chaque
 * magasinier ne peut modifier que les lignes de ses propres produits
 * (contrôle ligne à ligne, pas document à document) » et « chaque
 * magasinier ne supprime que sa partie — traitée techniquement comme une
 * modification de lignes, sans toucher aux lignes de l'autre magasin ni
 * générer de mouvements neutres dans son historique ». Le mécanisme
 * document-entier de la Tâche 2 supprimerait/recréerait aussi les lignes de
 * l'AUTRE magasinier sur un BL `commun` — inacceptable pour un acteur
 * non-administrateur. Le routage entre les deux use cases (document entier
 * vs lignes) est une décision du CONTRÔLEUR (Tâche 4, pas encore écrite),
 * jamais de ce use case.
 *
 * DIFFÉRENCE DE FOND avec la Tâche 2 : l'en-tête `BonLivraison` n'est
 * JAMAIS supprimé ici, seulement recréé/annulé les LIGNES du périmètre de
 * l'utilisateur. Impossible, par conséquent, de réutiliser
 * `ValiderBonLivraisonUseCase::executeCoeur()` (Tâche 2 le fait) : cette
 * méthode crée un NOUVEAU `BonLivraison`, ce qui n'est pas le besoin ici —
 * ce use case recrée des `LigneBL` rattachées au MÊME `BonLivraison` déjà
 * chargé. RG-VTE-20/21/25 sont donc réimplémentées ici, à l'identique dans
 * l'esprit (mêmes repositories, même piège suppression-avant-recomptage),
 * mais limitées aux seuls produits du périmètre de l'utilisateur.
 * RG-VTE-22 (unicité `NumBonLivraison`) et RG-VTE-27/28 (RefBonLivraison,
 * NumFacture) NE S'APPLIQUENT PAS : aucun nouveau document n'est créé,
 * `NumBonLivraison`/`NumFacture` de l'en-tête existant restent inchangés.
 *
 * `PerimetreMagasin` : résolu par le CONTRÔLEUR, jamais par ce use case
 * (CLAUDE.md règle 3 ; aucun use case du projet n'injecte
 * `PerimetreMagasinResolver`, patron du brief).
 *
 * `$nouvellesLignesDuPerimetre` vide (ou toutes ses lignes filtrées à zéro
 * par RG-VTE-25 puis rien ne survit) = annulation PURE de la portion de
 * l'utilisateur (T14 ligne à ligne) : le use case s'arrête après l'étape ③.
 * Non vide = modification (T13 ligne à ligne) : recrée les lignes avec les
 * nouvelles quantités (étapes ④/⑤).
 *
 * POINT OUVERT, tranché ici par décision du plan (signalé, pas inventé
 * silencieusement, CLAUDE.md règle 8 — voir aussi le rapport de tâche) : si
 * après cette opération le `BonLivraison` n'a plus AUCUNE ligne (les deux
 * magasiniers ont, au fil du temps, annulé toute leur portion), l'en-tête
 * N'EST PAS supprimé — il reste en base, dégénéré (zéro ligne), plutôt que
 * de déclencher une suppression en cascade non documentée par la matrice
 * des règles.
 *
 * Défense en profondeur : si AUCUNE ligne du BL n'est dans le périmètre de
 * l'utilisateur, une \LogicException est levée plutôt que de ne rien faire
 * silencieusement — ce cas est anormal (le contrôleur/cloisonnement en
 * amont devrait empêcher un magasinier sans aucune ligne sur ce BL
 * d'atteindre ce use case) et est donc traité comme une anomalie de
 * programmation, PAS comme un refus métier attendu : elle emprunte la
 * branche `\Throwable` (transaction fermée par `close()`), pas la branche
 * des exceptions métier RG-VTE (`clear()`).
 *
 * Transaction MANUELLE (pas `wrapInTransaction()`), même patron et même
 * justification que la Tâche 2 (`ModifierAnnulerBonLivraisonUseCase`) : ce
 * dernier ferait `clear()`/`close()` sur un refus métier ATTENDU
 * (RG-VTE-20/21/25) alors que le contrôleur doit pouvoir réafficher le
 * formulaire dans la MÊME requête après un tel refus — `clear()` sur un
 * refus métier ATTENDU (RG-VTE-20/21/25), `close()` sur toute autre
 * exception (y compris la \LogicException de défense en profondeur
 * ci-dessus).
 *
 * **Fix I-2** (revue finale whole-branch, sous-lot ④) : le `BonLivraison`
 * reçu en paramètre est relu sous verrou pessimiste (`LockMode::PESSIMISTIC_WRITE`)
 * dès l'entrée de `execute()`, DANS la transaction — voir le commentaire
 * inline pour le détail. Protège contre deux modifications concurrentes des
 * lignes du MÊME BL commun (le contrôleur le résout avant l'ouverture de
 * cette transaction, sans verrou).
 */
final class ModifierAnnulerLignesBonLivraisonCommunesUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** Même raisonnement que la Tâche 2 (finding I-1, M3) : saisie MANUELLE. */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** BonLivraison.SaisiPar : VARCHAR(40) — Dictionnaire A.3. */
    private const SAISI_PAR_LONGUEUR_MAX = 40;

    /** BonLivraison.ModifiePar : VARCHAR(50), SEULE exception de longueur (Dictionnaire A.3). */
    private const MODIFIE_PAR_LONGUEUR_MAX = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneBLRepository $ligneBLRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param list<LigneBonLivraisonCommande> $nouvellesLignesDuPerimetre vide = annulation pure de la
     *                                                                    portion de l'utilisateur
     *
     * @throws LigneRequiseException               modification demandée (liste non vide) mais toutes
     *                                              les lignes filtrées à zéro par RG-VTE-25
     * @throws QuantiteLivreeExcedentaireException  RG-VTE-20, sur les produits du périmètre uniquement
     * @throws ProduitMagasinIncompatibleException  défense en profondeur : identifiant de produit
     *                                              inconnu, ou produit hors périmètre de l'utilisateur
     * @throws StockInsuffisantException            RG-VTE-21, levée nativement par `GestionnaireStock`
     * @throws \LogicException                      aucune ligne du BL n'est dans le périmètre de
     *                                              l'utilisateur (anomalie, défense en profondeur)
     */
    public function execute(
        BonLivraison $bonLivraison,
        PerimetreMagasin $perimetre,
        array $nouvellesLignesDuPerimetre,
        string $utilisateur,
    ): ModifierAnnulerLignesBonLivraisonCommunesResultat {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            // Fix I-2 (revue finale whole-branch, sous-lot ④) — même
            // raisonnement et même patron que `ModifierAnnulerBonLivraisonUseCase::execute()` :
            // le contrôleur résout le BonLivraison AVANT l'ouverture de
            // cette transaction, sans verrou. Relecture sous verrou
            // pessimiste, DANS la transaction, dès l'entrée — même si ici
            // l'en-tête n'est jamais supprimé (seulement ses LIGNES), deux
            // modifications concurrentes des lignes du MÊME BL commun
            // pourraient sinon produire un double restockage/une double
            // recréation sur les lignes du périmètre.
            $bonLivraisonVerrouille = $this->entityManager->find(
                BonLivraison::class,
                $bonLivraison->getIdBonLivraison(),
                LockMode::PESSIMISTIC_WRITE,
            );

            if (!$bonLivraisonVerrouille instanceof BonLivraison) {
                throw new \LogicException(sprintf(
                    'Le bon de livraison %s a disparu avant l\'acquisition du verrou : modification concurrente.',
                    $bonLivraison->getIdBonLivraison() ?? '?',
                ));
            }

            $bonLivraison = $bonLivraisonVerrouille;

            $toutesLesLignes = $this->ligneBLRepository->trouverParBonLivraison($bonLivraison);

            $lignesDuPerimetre = array_values(array_filter(
                $toutesLesLignes,
                fn (LigneBL $ligne): bool => $perimetre->peutVoirMagasin($this->idMagasinDeLaLigne($ligne)),
            ));

            if ([] === $lignesDuPerimetre) {
                // Anomalie, pas un refus métier attendu — voir le docblock
                // de la classe : emprunte volontairement la branche
                // \Throwable ci-dessous (close(), pas clear()).
                throw new \LogicException(sprintf(
                    'Aucune ligne du bon de livraison %s n\'appartient au périmètre magasin de l\'utilisateur : opération refusée.',
                    $bonLivraison->getNumBonLivraison() ?? (string) $bonLivraison->getIdBonLivraison(),
                ));
            }

            $identifiantLegacySaisiPar = IdentifiantLegacyTronque::pour($utilisateur, self::SAISI_PAR_LONGUEUR_MAX);
            $identifiantLegacyModifiePar = IdentifiantLegacyTronque::pour($utilisateur, self::MODIFIE_PAR_LONGUEUR_MAX);

            // NumDocumentSource/IdDocumentSource DOIVENT être capturés
            // maintenant : la valeur ne change pas ici (l'en-tête n'est
            // jamais supprimé), mais on suit le même patron défensif que la
            // Tâche 2 pour ne dépendre d'aucun état muté plus bas.
            $idBonLivraison = $bonLivraison->getIdBonLivraison();
            $numBonLivraison = $bonLivraison->getNumBonLivraison();

            $commande = $this->commandeDuBonLivraison($bonLivraison);

            // Fix Important #1 (revue finale whole-branch, ce sous-lot) —
            // même patron et même raisonnement que le fix I-2/TOCTOU de
            // `ModifierAnnulerBonLivraisonUseCase::execute()` (voir son
            // commentaire inline, lignes ~250-267) : `commandeDuBonLivraison()`
            // ne fait que lire l'association déjà chargée, sans verrou —
            // potentiellement périmée si un autre utilisateur a régularisé
            // cette Commande (EstRegularise: false → true) entre l'ouverture
            // du formulaire et la soumission de ce use case. Sans cette
            // relecture sous verrou pessimiste, `estAutoGenereeModifiable()`
            // (testé plus bas, avant le pré-resync et la resync finale)
            // pourrait retourner `true` à tort sur une Commande venant
            // d'être régularisée, et `resynchroniserLigneCde()`
            // supprimerait/réécrirait les LigneCde d'une commande qui doit
            // désormais être traitée comme le Cas 1 — jamais touchée.
            $commandeVerrouillee = $this->entityManager->find(
                Commande::class,
                $commande->getIdCommande(),
                LockMode::PESSIMISTIC_WRITE,
            );

            if ($commandeVerrouillee instanceof Commande) {
                $commande = $commandeVerrouillee;
            }

            $client = $commande->getClient();
            $idClient = $client?->getIdClient();
            $nomClient = $client?->getNom();

            // Un utilisateur non-administrateur n'a qu'UN SEUL magasin
            // (CLAUDE.md § Cloisonnement : « tout utilisateur
            // non-administrateur est rattaché à un magasin ») : toutes les
            // lignes du périmètre partagent donc le même IDMagasin produit —
            // on le lit sur la première ligne du périmètre pour l'audit et
            // le motif, plutôt que sur l'en-tête du BL (qui peut porter un
            // IDMagasin différent sur un document `commun`, brief §2).
            $idMagasinConcerne = $this->idMagasinDeLaLigne($lignesDuPerimetre[0]);

            $avecRecreation = [] !== $nouvellesLignesDuPerimetre;

            // Étape ① — snapshot des SEULES lignes du périmètre, AVANT toute
            // suppression.
            $this->journaliserSuppression($bonLivraison, $lignesDuPerimetre, $utilisateur, $idMagasinConcerne, $avecRecreation);

            // Étape ② — un ANNULATION_LIVRAISON (sens E, restockage) par
            // ligne du périmètre SEULEMENT.
            $demandesAnnulation = [];
            foreach ($lignesDuPerimetre as $ligne) {
                $demandesAnnulation[] = new DemandeMouvement(
                    produit: $this->produitDeLaLigne($ligne),
                    sens: 'E',
                    quantite: (string) $ligne->getQuantite(),
                    typeMouvement: 'ANNULATION_LIVRAISON',
                    origine: self::ORIGINE_MOUVEMENT,
                    application: self::APPLICATION,
                    typeDocumentSource: 'BON_LIVRAISON',
                    idDocumentSource: $idBonLivraison,
                    idLigneDocumentSource: $ligne->getIdLigneBonLivraison(),
                    numDocumentSource: $numBonLivraison,
                    typeTiers: null !== $client ? 'CLIENT' : null,
                    idTiers: $idClient,
                    nomTiers: $nomClient,
                    saisiPar: $identifiantLegacySaisiPar,
                );
            }
            $this->gestionnaireStock->enregistrerMouvements($demandesAnnulation);

            // Étape ③ — suppression physique des SEULES lignes du
            // périmètre. Le BonLivraison (en-tête) et les lignes de l'AUTRE
            // magasinier restent intacts : jamais de remove() sur
            // $bonLivraison ici, contrairement à la Tâche 2.
            foreach ($lignesDuPerimetre as $ligne) {
                $this->entityManager->remove($ligne);
            }
            $this->entityManager->flush();

            // Étapes ④/⑤ — modification (T13 ligne à ligne) seulement.
            // Annulation pure (T14 ligne à ligne) s'arrête ici.
            if ($avecRecreation) {
                // RG-VTE-25 : filtrage silencieux des lignes à quantité
                // nulle/négative, même patron que
                // ValiderBonLivraisonUseCase::executeCoeur().
                $lignesUtiles = array_values(array_filter(
                    $nouvellesLignesDuPerimetre,
                    static fn (LigneBonLivraisonCommande $ligne): bool => (int) $ligne->quantite > 0,
                ));

                if ([] === $lignesUtiles) {
                    throw LigneRequiseException::pourBonLivraison();
                }

                // Fix pré-empté (même piège que le fix Critical du round de
                // correction 1 sur `ModifierAnnulerBonLivraisonUseCase`,
                // Tâche 3 — voir le docblock de
                // `preResynchroniserLigneCdeDuPerimetre()`) : `recreerLignes()`
                // fait son propre contrôle RG-VTE-20 via
                // `LigneCdeRepository::quantiteCommandeeParProduit()` AVANT
                // de persister les nouvelles LigneBL du périmètre. Si les
                // LigneCde n'étaient resynchronisées qu'APRÈS cet appel
                // (comme le fait la resync complète du brief, plus bas),
                // toute augmentation de quantité sur un BL commun Cas 2/3
                // non régularisé serait rejetée à tort (RG-VTE-20 comparant
                // à d'ANCIENNES LigneCde pas encore resynchronisées).
                if ($commande->estAutoGenereeModifiable()) {
                    $this->preResynchroniserLigneCdeDuPerimetre($commande, $lignesUtiles, $perimetre);
                }

                $lignesRecreees = $this->recreerLignes(
                    $bonLivraison,
                    $lignesUtiles,
                    $perimetre,
                    $commande,
                    $identifiantLegacySaisiPar,
                    $idBonLivraison,
                    $numBonLivraison,
                    $idClient,
                    $nomClient,
                    $client,
                );

                $this->journaliserCreation($bonLivraison, $utilisateur, $idMagasinConcerne, $lignesRecreees);
            }

            // « Touch » de l'en-tête : ses LIGNES viennent de changer, même
            // si l'en-tête lui-même n'est jamais recréé ici (décision
            // documentée dans le rapport de tâche — aucune règle ne
            // l'impose explicitement pour ce mécanisme ligne à ligne, mais
            // laisser ModifiePar/ModifiéLe périmés serait trompeur).
            $bonLivraison->setModifiePar($identifiantLegacyModifiePar);
            $bonLivraison->setModifieLe(new \DateTimeImmutable());
            $this->entityManager->flush();

            // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md
            // §4b) : Cas 2 SBC non régularisé/Cas 3 VD uniquement, sur un BL
            // `commun` — même après un edit PARTIEL (un seul magasinier), le
            // BC auto-généré doit refléter l'INTÉGRALITÉ des LigneBL
            // actuelles (les deux magasins), pas seulement le périmètre de
            // l'acteur courant. Décision explicite (spec §1) : jamais de
            // suppression de la Commande dans ce mode — l'en-tête BL n'est
            // jamais supprimé ici.
            if ($commande->estAutoGenereeModifiable()) {
                $this->resynchroniserLigneCde($commande, $bonLivraison, $utilisateur);
            }

            $connexion->commit();

            return new ModifierAnnulerLignesBonLivraisonCommunesResultat($bonLivraison);
        } catch (
            LigneRequiseException|
            QuantiteLivreeExcedentaireException|
            ProduitMagasinIncompatibleException|
            StockInsuffisantException $exception
        ) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->clear();

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->close();

            throw $exception;
        }
    }

    /**
     * @param list<LigneBonLivraisonCommande> $lignesUtiles
     * @return list<array{produit: Produit, quantite: int}>
     */
    private function recreerLignes(
        BonLivraison $bonLivraison,
        array $lignesUtiles,
        PerimetreMagasin $perimetre,
        Commande $commande,
        string $identifiantLegacySaisiPar,
        ?string $idBonLivraison,
        ?string $numBonLivraison,
        ?string $idClient,
        ?string $nomClient,
        ?Client $client,
    ): array {
        // RG-VTE-20, limitée aux produits du périmètre : mêmes repositories
        // et même piège que la Tâche 2/ValiderBonLivraisonUseCase — le
        // recomptage a lieu APRÈS la suppression physique des anciennes
        // lignes du périmètre (étape ③, déjà faite), donc sans double
        // comptage.
        $quantiteEnCoursParProduit = [];
        $lignesResolues = [];

        foreach ($lignesUtiles as $ligne) {
            $produit = $this->resoudreProduitDuPerimetre($ligne->idProduit, $perimetre);
            $quantiteDemandee = (int) $ligne->quantite;

            $idProduit = (string) $produit->getIdProduit();
            $quantiteEnCoursParProduit[$idProduit] = ($quantiteEnCoursParProduit[$idProduit] ?? 0) + $quantiteDemandee;

            $dejaLivre = $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit);
            $commandee = $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $totalApresCetteSoumission = $dejaLivre + $quantiteEnCoursParProduit[$idProduit];

            if ($totalApresCetteSoumission > $commandee) {
                throw QuantiteLivreeExcedentaireException::pour(
                    $produit,
                    $dejaLivre,
                    $commandee,
                    max(0, $commandee - $dejaLivre),
                );
            }

            $lignesResolues[] = ['produit' => $produit, 'quantite' => $quantiteDemandee];
        }

        $lignesPersistees = [];
        foreach ($lignesResolues as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            /** @var int $quantite */
            $quantite = $donneesLigne['quantite'];

            $ligneBL = new LigneBL();
            $ligneBL->setBonLivraison($bonLivraison);
            $ligneBL->setProduit($produit);
            $ligneBL->setReference($produit->getReference());
            $ligneBL->setLibProd($produit->getLibelle());
            $ligneBL->setQuantite((string) $quantite);

            $this->entityManager->persist($ligneBL);

            $lignesPersistees[] = ['produit' => $produit, 'quantite' => $quantite, 'ligne' => $ligneBL];
        }

        $this->entityManager->flush();

        // Étape ⑤ — un LIVRAISON (sens S) par nouvelle ligne du périmètre.
        $demandesLivraison = [];
        foreach ($lignesPersistees as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            /** @var int $quantite */
            $quantite = $donneesLigne['quantite'];
            /** @var LigneBL $ligneBL */
            $ligneBL = $donneesLigne['ligne'];

            $demandesLivraison[] = new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: (string) $quantite,
                typeMouvement: 'LIVRAISON',
                origine: self::ORIGINE_MOUVEMENT,
                application: self::APPLICATION,
                typeDocumentSource: 'BON_LIVRAISON',
                idDocumentSource: $idBonLivraison,
                idLigneDocumentSource: $ligneBL->getIdLigneBonLivraison(),
                numDocumentSource: $numBonLivraison,
                typeTiers: null !== $client ? 'CLIENT' : null,
                idTiers: $idClient,
                nomTiers: $nomClient,
                saisiPar: $identifiantLegacySaisiPar,
            );
        }

        $this->gestionnaireStock->enregistrerMouvements($demandesLivraison);

        return $lignesResolues;
    }

    /**
     * `BonLivraison.commande` est une FK réelle `nullable: false` : un BL
     * persisté en base a TOUJOURS une commande (même patron défensif que
     * `produitDeLaLigne()`).
     */
    private function commandeDuBonLivraison(BonLivraison $bonLivraison): Commande
    {
        $commande = $bonLivraison->getCommande();

        if (!$commande instanceof Commande) {
            throw new \LogicException(sprintf(
                'Le bon de livraison %s n\'a pas de commande associée : anomalie de données.',
                $bonLivraison->getIdBonLivraison() ?? '?',
            ));
        }

        return $commande;
    }

    /**
     * `LigneBL.produit` est une FK réelle `nullable: false` : une ligne
     * persistée en base a TOUJOURS un produit. Même style défensif que
     * `ModifierAnnulerBonLivraisonUseCase::produitDeLaLigne()`.
     */
    private function produitDeLaLigne(LigneBL $ligne): Produit
    {
        $produit = $ligne->getProduit();

        if (!$produit instanceof Produit) {
            throw new \LogicException(sprintf(
                'La ligne %s n\'a pas de produit associé : anomalie de données.',
                $ligne->getIdLigneBonLivraison() ?? '?',
            ));
        }

        return $produit;
    }

    /**
     * `Produit.magasin` est nullable (Dictionnaire A.10, FK logique) :
     * une ligne dont le produit n'a pas de magasin ne peut appartenir au
     * périmètre d'AUCUN utilisateur non-administrateur — chaîne vide, qui
     * ne matchera jamais un IDMagasin réel dans
     * `PerimetreMagasin::peutVoirMagasin()` pour un non-administrateur
     * (les administrateurs, eux, voient tout indépendamment de cette
     * valeur : `estAdministrateur` court-circuite le test).
     */
    private function idMagasinDeLaLigne(LigneBL $ligne): string
    {
        return (string) ($this->produitDeLaLigne($ligne)->getMagasin()?->getIdMagasin() ?? '');
    }

    /**
     * Défense en profondeur SPÉCIFIQUE à ce use case (absente de
     * `ValiderBonLivraisonUseCase::resoudreProduit()`, Tâche 2) : un
     * `idProduit` forgé appartenant à l'AUTRE magasinier ne doit jamais
     * pouvoir être recréé par ce use case, même si le produit existe et
     * même si le BL est bien `commun` — sinon un magasinier non-admin
     * pourrait, via un formulaire trafiqué, écrire des lignes/mouvements
     * pour l'autre magasin en usurpant son périmètre (contradiction directe
     * avec docs/Lot3/10_Securite.md §2, cité dans le brief).
     */
    private function resoudreProduitDuPerimetre(string $idProduit, PerimetreMagasin $perimetre): Produit
    {
        $produit = $this->produitRepository->find($idProduit);

        if (!$produit instanceof Produit) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        $magasin = $produit->getMagasin();
        $idMagasinProduit = (string) ($magasin?->getIdMagasin() ?? '');

        if (!$perimetre->peutVoirMagasin($idMagasinProduit)) {
            if (null !== $magasin) {
                throw ProduitMagasinIncompatibleException::pourVente($magasin);
            }

            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        return $produit;
    }

    /**
     * @param list<LigneBL> $lignes
     */
    private function journaliserSuppression(
        BonLivraison $bonLivraison,
        array $lignes,
        string $utilisateur,
        string $idMagasinConcerne,
        bool $avecRecreation,
    ): void {
        $anciennesValeurs = [
            'idCommande' => $bonLivraison->getCommande()?->getIdCommande(),
            'idClient' => $bonLivraison->getIdClient(),
            'numBonLivraison' => $bonLivraison->getNumBonLivraison(),
            'idMagasinLignes' => $idMagasinConcerne,
            'commun' => $bonLivraison->isCommun(),
            'lignes' => array_map(
                static fn (LigneBL $ligne): array => [
                    'idProduit' => $ligne->getProduit()?->getIdProduit(),
                    'reference' => $ligne->getReference(),
                    'libProd' => $ligne->getLibProd(),
                    'quantite' => $ligne->getQuantite(),
                ],
                $lignes,
            ),
        ];

        // Motif explicite (brief) : « Modification/annulation des lignes du
        // magasin {X} sur BL commun {NumBonLivraison} » — libellé dérivé,
        // aucune règle de la matrice ne fixe mot pour mot un texte pour ce
        // mécanisme ligne à ligne (CLAUDE.md règle 8 : ne s'applique qu'aux
        // MESSAGES D'ERREUR, pas au motif libre de l'audit — même lecture
        // que la Tâche 2). Le verbe distingue modification/annulation, même
        // esprit que la Tâche 2 (`$avecRecreation`).
        $motif = sprintf(
            '%s des lignes du magasin %s sur BL commun %s',
            $avecRecreation ? 'Modification' : 'Annulation',
            $idMagasinConcerne,
            $bonLivraison->getNumBonLivraison() ?? '?',
        );

        $entree = $this->auditTrail->construire(
            action: Action::SUPPRESSION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'BonLivraison',
            idEntite: $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $idMagasinConcerne,
            motif: $motif,
            anciennesValeurs: $anciennesValeurs,
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function journaliserCreation(BonLivraison $bonLivraison, string $utilisateur, string $idMagasinConcerne, array $lignes): void
    {
        $lignesAudit = [];
        foreach ($lignes as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            $lignesAudit[(string) $produit->getIdProduit()] = $donneesLigne['quantite'];
        }

        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'BonLivraison',
            idEntite: $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $idMagasinConcerne,
            motif: sprintf('Modification des lignes du magasin %s sur BL commun %s — recréation', $idMagasinConcerne, $bonLivraison->getNumBonLivraison() ?? '?'),
            nouvellesValeurs: [
                'idCommande' => $bonLivraison->getCommande()?->getIdCommande(),
                'idClient' => $bonLivraison->getIdClient(),
                'numBonLivraison' => $bonLivraison->getNumBonLivraison(),
                'idMagasinLignes' => $idMagasinConcerne,
                'commun' => $bonLivraison->isCommun(),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * Cascade Commande — pré-resync CIBLÉE, fix reproduit du fix Critical
     * (round de correction 1, revue Task 3) de
     * `ModifierAnnulerBonLivraisonUseCase::resynchroniserLigneCdeDepuisNouvellesLignes()`,
     * adapté au mécanisme ligne à ligne.
     *
     * `recreerLignes()` réimplémente RG-VTE-20 en comparant la quantité
     * demandée à `LigneCdeRepository::quantiteCommandeeParProduit()`, lu
     * AVANT toute persistance des nouvelles LigneBL du périmètre. Si les
     * LigneCde n'étaient resynchronisées qu'APRÈS l'appel à
     * `recreerLignes()` — ce que ferait la resync complète ci-dessous
     * (`resynchroniserLigneCde()`, brief §4b) si elle était seule — ce
     * contrôle lirait encore les ANCIENNES quantités commandées et
     * rejetterait à tort toute augmentation de quantité sur un BL commun
     * Cas 2/3 non régularisé (exactement le bug corrigé sur la Tâche 3).
     *
     * Contrairement à la resync complète (document entier, TOUTES les
     * LigneCde de la commande supprimées/recréées), cette méthode ne touche
     * QUE les LigneCde des produits du PÉRIMÈTRE soumis : les lignes de
     * l'AUTRE magasinier restent intactes ici (elles seront de toute façon
     * régénérées par la resync complète qui suit `recreerLignes()`, mais il
     * n'y a aucune raison de les faire disparaître, même temporairement,
     * dans cette même transaction).
     *
     * Aucun audit dédié ici (contrairement à
     * `resynchroniserLigneCdeDepuisNouvellesLignes()` de la Tâche 3) : cette
     * pré-resync ne reflète qu'un état INTERMÉDIAIRE et incomplet (le seul
     * périmètre de l'acteur courant), immédiatement remplacé par la resync
     * complète qui suit `recreerLignes()` — c'est cette dernière qui porte
     * l'entrée d'audit `MODIFICATION` sur `Commande` reflétant l'état final
     * réellement significatif.
     *
     * @param list<LigneBonLivraisonCommande> $lignesUtiles Déjà filtrées
     *                                                       (RG-VTE-25,
     *                                                       quantité > 0) —
     *                                                       même liste que
     *                                                       celle passée à
     *                                                       `recreerLignes()`.
     */
    private function preResynchroniserLigneCdeDuPerimetre(Commande $commande, array $lignesUtiles, PerimetreMagasin $perimetre): void
    {
        $idsProduitsDuPerimetre = array_map(
            static fn (LigneBonLivraisonCommande $ligne): string => $ligne->idProduit,
            $lignesUtiles,
        );

        $anciennesLignes = $this->ligneCdeRepository->trouverParCommande($commande);
        foreach ($anciennesLignes as $ancienneLigne) {
            $idProduitLigne = (string) $ancienneLigne->getProduit()?->getIdProduit();
            if (in_array($idProduitLigne, $idsProduitsDuPerimetre, true)) {
                $this->entityManager->remove($ancienneLigne);
            }
        }
        $this->entityManager->flush();

        foreach ($lignesUtiles as $ligne) {
            // Même résolution que `recreerLignes()` (défense en profondeur
            // ligne à ligne : un idProduit hors périmètre lève
            // ProduitMagasinIncompatibleException ici comme là-bas, avant
            // toute persistance de LigneBL — rollback complet de la
            // transaction en cas d'exception, aucune LigneCde orpheline).
            $produit = $this->resoudreProduitDuPerimetre($ligne->idProduit, $perimetre);

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($produit);
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite((int) $ligne->quantite);

            $this->entityManager->persist($ligneCde);
        }
        $this->entityManager->flush();
    }

    /**
     * Cascade Commande — resync ligne-à-ligne (spec
     * 2026-08-27-ecran-resume-bl-design.md §4b). Contrairement à
     * `ModifierAnnulerBonLivraisonUseCase::resynchroniserLigneCde()`
     * (document entier), part de TOUTES les `LigneBL` actuelles du BL — pas
     * seulement celles du périmètre de l'acteur courant — puisqu'un seul
     * magasinier peut avoir agi mais le BC doit refléter le document
     * entier.
     */
    private function resynchroniserLigneCde(Commande $commande, BonLivraison $bonLivraison, string $utilisateur): void
    {
        $anciennesLignes = $this->ligneCdeRepository->trouverParCommande($commande);
        foreach ($anciennesLignes as $ancienneLigne) {
            $this->entityManager->remove($ancienneLigne);
        }
        $this->entityManager->flush();

        $toutesLesLignesBL = $this->ligneBLRepository->trouverParBonLivraison($bonLivraison);
        foreach ($toutesLesLignesBL as $ligneBL) {
            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($this->produitDeLaLigne($ligneBL));
            $ligneCde->setReference($ligneBL->getReference());
            $ligneCde->setLibProd($ligneBL->getLibProd());
            $ligneCde->setQuantite((int) $ligneBL->getQuantite());

            $this->entityManager->persist($ligneCde);
        }
        $this->entityManager->flush();

        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Resynchronisation LigneCde après modification ligne à ligne du BL commun (Cas 2/3 non régularisé)',
            nouvellesValeurs: [
                'lignes' => array_map(
                    static fn (LigneBL $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $toutesLesLignesBL,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
