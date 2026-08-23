<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M4-04 (Tâche 6 du sous-lot ③ du module M4) — test HTTP réel de
 * `RegularisationController::liste()`/`regulariser()`.
 * `RegulariserCommandeUseCaseTest` (Tâche 5) appelle le use case directement
 * et ne peut donc pas prouver les permissions réelles (`PermissionVoter`),
 * le cloisonnement du listing/de l'accès direct par ID, ni le flux HTTP à
 * double soumission RG-VTE-10 (patron RG-REF-07,
 * `TiersController::formulaireClient()`).
 *
 * Fixtures : une `Commande` SBC en attente de régularisation est obtenue en
 * appelant réellement `ValiderLivraisonSansBonCommandeUseCase::execute()`
 * (même patron imposé que Tâche 5), plutôt qu'en construisant l'entité à la
 * main.
 *
 * ISOLATION — même patron que `LivraisonSansBonCommandeControllerTest`/
 * `VenteDirecteControllerTest` : `disableReboot()` pour garder une seule
 * connexion DBAL sur toute la séquence de requêtes, et un rollback en
 * tearDown().
 */
final class RegularisationControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Fournisseur $fournisseur;

    private Client $clientJetable;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerLivraisonUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP T6 UC-M4-04 '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $this->fournisseur = $fournisseur;

        $client = new Client();
        $client->setNom('Client HTTP UC-M4-04 T6 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->clientJetable = $client;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Un utilisateur non authentifié est refusé (redirection vers le
     * login).
     */
    public function testUnUtilisateurNonAuthentifieEstRefuse(): void
    {
        $this->client->request('GET', '/regularisation');

        self::assertResponseRedirects();
    }

    /**
     * Permission `Permission::REGULARISER_COMMANDE` : secrétaire et admin
     * acceptés (preuve POSITIVE, pas de 403) sur le listing ET sur l'accès
     * direct par ID.
     */
    public function testUneSecretaireEtUnAdminPeuventAccederAuListingEtAuFormulaire(): void
    {
        foreach ([['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('reg-role-'.$label, [$role]);
            if ('ROLE_ADMIN' !== $role) {
                $magasin1 = $this->entityManager->find(Magasin::class, $this->magasin1->getIdMagasin());
                self::assertInstanceOf(Magasin::class, $magasin1);
                $utilisateur->setMagasin($magasin1);
                $this->entityManager->flush();
            }
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/regularisation');
            self::assertResponseIsSuccessful(sprintf('REGULARISER_COMMANDE doit être accessible en lecture (listing) pour %s (pas de 403).', $label));

            $produit = $this->creerProduitJetable($this->magasin1);
            $this->approvisionnerJetable($produit, 10);
            $commande = $this->creerCommandeSBCEnAttente($produit, 2);

            $this->client->request('GET', '/regularisation/'.$commande->getIdCommande());
            self::assertResponseIsSuccessful(sprintf('REGULARISER_COMMANDE doit être accessible en lecture (formulaire) pour %s (pas de 403).', $label));
        }
    }

    /**
     * REGULARISER_COMMANDE n'est PAS accordée au magasinier (contrairement
     * à LIVRAISON_SANS_BC qui accorde les 3 rôles) — refus explicite à
     * tester, pas à supposer.
     */
    public function testUnMagasinierEstRefuseAvec403SurLeListingEtLeFormulaire(): void
    {
        $magasinier = $this->creerUtilisateurJetable('reg-magasinier-refuse', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/regularisation');
        self::assertResponseStatusCodeSame(403, 'Un magasinier doit être refusé sur le listing de régularisation.');

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeSBCEnAttente($produit, 2);

        // Nouveau client HTTP indépendant : la précédente requête a déjà
        // levé une exception d'accès refusé sur ce kernel, un nouveau
        // GET sur la même instance reste néanmoins un test valide du même
        // contrôle (même patron que les autres tests de permission de ce
        // module).
        $this->client->request('GET', '/regularisation/'.$commande->getIdCommande());
        self::assertResponseStatusCodeSame(403, 'Un magasinier doit être refusé sur l\'accès direct par ID également.');
    }

    /**
     * Cloisonnement du listing (`liste()`) : un non-admin (secrétaire du
     * magasin 1) ne voit, dans le listing, que les commandes SBC en attente
     * de son périmètre — une commande du magasin 2 n'y apparaît pas.
     */
    public function testLeListingEstCloisonnePourUnNonAdmin(): void
    {
        $secretaire = $this->creerUtilisateurJetable('reg-listing-cloisonne', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $commandeMagasin1 = $this->creerCommandeSBCEnAttente($produitMagasin1, 2);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);
        $commandeMagasin2 = $this->creerCommandeSBCEnAttente($produitMagasin2, 3);

        $crawler = $this->client->request('GET', '/regularisation');
        self::assertResponseIsSuccessful();

        $texte = $crawler->filter('table')->text();
        self::assertStringContainsString((string) $commandeMagasin1->getNumeroBonCommande(), $texte, 'La commande du magasin de la secrétaire doit apparaître dans le listing.');
        self::assertStringNotContainsString((string) $commandeMagasin2->getNumeroBonCommande(), $texte, 'La commande hors périmètre ne doit PAS apparaître dans le listing.');
    }

    /**
     * Cloisonnement de l'accès direct par ID (`regulariser()`) : un non-admin
     * qui accède directement (via l'URL) à une commande hors de son
     * périmètre reçoit un 404 (pas un 403, qui confirmerait l'existence de
     * la commande — docblock du contrôleur).
     */
    public function testLAccesDirectParIdEstCloisonnePourUnNonAdmin(): void
    {
        $secretaire = $this->creerUtilisateurJetable('reg-acces-direct-cloisonne', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);
        $commandeMagasin2 = $this->creerCommandeSBCEnAttente($produitMagasin2, 3);

        $this->client->request('GET', '/regularisation/'.$commandeMagasin2->getIdCommande());

        self::assertResponseStatusCodeSame(404, 'Une commande hors périmètre doit renvoyer 404, pas 403.');
    }

    /**
     * Fix Critical (revue whole-branch, sous-lot ③, finding C-1) : un accès
     * direct par ID à une commande Cas 1 (`ALC`) DU PROPRE magasin de
     * l'utilisateur — `estVisiblePar()` passerait — doit renvoyer 404, le
     * formulaire ne doit JAMAIS être affiché (pas de 200 suivi d'un refus au
     * POST, la précondition « BC en attente » n'est pas satisfaite dès le
     * GET). Même vérification en POST direct : aucune écriture, la commande
     * garde son numéro de BC réel.
     */
    public function testUneCommandeCas1AlcRenvoie404SansJamaisAfficherLeFormulaire(): void
    {
        $secretaire = $this->creerUtilisateurJetable('reg-cas1-alc-404', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $numeroReelClient = 'BC-CLIENT-REEL-T6-ALC-'.substr(uniqid(), -8);
        $commandeAlc = $this->creerCommandeAlcJetable($produit, 4, $numeroReelClient);

        $this->client->request('GET', '/regularisation/'.$commandeAlc->getIdCommande());
        self::assertResponseStatusCodeSame(404, 'Une commande Cas 1 (ALC) doit renvoyer 404 — jamais le formulaire de régularisation.');

        $this->client->request('POST', '/regularisation/'.$commandeAlc->getIdCommande(), [
            'numero_bon_commande' => 'BC-USURPATEUR-T6-'.substr(uniqid(), -8),
            'date_regularisation' => (new \DateTimeImmutable())->format('Y-m-d'),
        ]);
        self::assertResponseStatusCodeSame(404, 'Un POST direct sur une commande Cas 1 (ALC) doit aussi renvoyer 404, sans écriture.');

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commandeAlc->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame($numeroReelClient, $ligneCommande['NuméroBonCommande'], 'Le numéro de BC réel du client ne doit pas avoir été touché.');
        self::assertSame(0, (int) $ligneCommande['EstRegularise']);
    }

    /**
     * RG-VTE-10, flux HTTP réel à double soumission (patron RG-REF-07) : un
     * premier POST avec un numéro déjà utilisé par le même client réaffiche
     * le formulaire (200, pas de redirection) avec l'alerte visible dans le
     * HTML, sans rien modifier ; un second POST avec
     * `confirmer_malgre_doublon=1` coché est accepté (redirection), et met
     * réellement à jour la commande.
     */
    public function testLeFluxDeConfirmationDuDoublonEstReproduitEnHttpReel(): void
    {
        $secretaire = $this->creerUtilisateurJetable('reg-doublon', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        // Une première commande, déjà régularisée avec un numéro donné —
        // sert de doublon pour la seconde.
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 10);
        $commande1 = $this->creerCommandeSBCEnAttente($produit1, 2);

        $crawler1 = $this->client->request('GET', '/regularisation/'.$commande1->getIdCommande());
        self::assertResponseIsSuccessful();
        $csrfToken1 = $crawler1->filter('input[name="_csrf_token"]')->attr('value');
        $numeroPartage = 'BC-REEL-DOUBLON-T6-'.substr(uniqid(), -8);

        $this->client->request('POST', '/regularisation/'.$commande1->getIdCommande(), [
            'numero_bon_commande' => $numeroPartage,
            'date_regularisation' => (new \DateTimeImmutable())->format('Y-m-d'),
            '_csrf_token' => $csrfToken1,
        ]);
        self::assertResponseRedirects('/regularisation', 302, 'La première régularisation (numéro inédit) doit réussir.');

        // La seconde commande soumet le MÊME numéro (même client) : premier
        // POST sans confirmation, doit être refusé (200, alerte visible).
        $produit2 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit2, 10);
        $commande2 = $this->creerCommandeSBCEnAttente($produit2, 3);

        $crawler2 = $this->client->request('GET', '/regularisation/'.$commande2->getIdCommande());
        self::assertResponseIsSuccessful();
        $csrfToken2 = $crawler2->filter('input[name="_csrf_token"]')->attr('value');

        $crawlerApresPremierPost = $this->client->request('POST', '/regularisation/'.$commande2->getIdCommande(), [
            'numero_bon_commande' => $numeroPartage,
            'date_regularisation' => (new \DateTimeImmutable())->format('Y-m-d'),
            '_csrf_token' => $csrfToken2,
        ]);

        self::assertResponseIsSuccessful('Le premier POST en doublon doit réafficher le formulaire (200, pas de redirection).');
        self::assertStringContainsString(
            'Ce numéro existe déjà pour ce client. Continuer ?',
            $crawlerApresPremierPost->text(),
            'L\'alerte de doublon (RG-VTE-10) doit être visible dans le HTML réaffiché.',
        );

        $ligneCommande2ApresRefus = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commande2->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande2ApresRefus);
        self::assertSame(0, (int) $ligneCommande2ApresRefus['EstRegularise'], 'Rien ne doit être modifié après le refus du doublon.');

        // Second POST, case `confirmer_malgre_doublon` cochée : accepté.
        $csrfTokenReaffiche = $crawlerApresPremierPost->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/regularisation/'.$commande2->getIdCommande(), [
            'numero_bon_commande' => $numeroPartage,
            'date_regularisation' => (new \DateTimeImmutable())->format('Y-m-d'),
            'confirmer_malgre_doublon' => '1',
            '_csrf_token' => $csrfTokenReaffiche,
        ]);

        self::assertResponseRedirects('/regularisation', 302, 'Le second POST avec confirmation doit être accepté (pas de 403, pas de réaffichage).');

        $ligneCommande2ApresConfirmation = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commande2->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande2ApresConfirmation);
        self::assertSame(1, (int) $ligneCommande2ApresConfirmation['EstRegularise'], 'La confirmation doit régulariser la commande malgré le doublon.');
        self::assertSame($numeroPartage, $ligneCommande2ApresConfirmation['NuméroBonCommande']);
    }

    /**
     * Parcours nominal bout en bout : POST du vrai numéro de BC →
     * redirection → vérification SQL directe (`NuméroBonCommande`/
     * `DateDeRegularisation`/`EstRegularise`/`EstCompleted` mis à jour) ET
     * vérification qu'AUCUN `MouvementStock` n'a été créé par cette action
     * (compte avant/après identique), stock inchangé.
     */
    public function testUneSoumissionHttpNominaleRegulariseLaCommandeSansToucherAuStock(): void
    {
        $secretaire = $this->creerUtilisateurJetable('reg-nominal', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeSBCEnAttente($produit, 6);

        $numeroProvisoire = $commande->getNumeroBonCommande();
        self::assertNotNull($numeroProvisoire);

        $mouvementsAvant = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        $stockAvant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);

        $crawler = $this->client->request('GET', '/regularisation/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $numeroProvisoire, $crawler->text(), 'Le formulaire doit afficher le numéro provisoire actuel.');

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numeroReel = 'BC-REEL-NOMINAL-T6-'.substr(uniqid(), -8);
        $dateRegularisation = new \DateTimeImmutable('2026-02-01');

        $this->client->request('POST', '/regularisation/'.$commande->getIdCommande(), [
            'numero_bon_commande' => $numeroReel,
            'date_regularisation' => $dateRegularisation->format('Y-m-d'),
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/regularisation');

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame($numeroReel, $ligneCommande['NuméroBonCommande'], 'Le numéro provisoire doit avoir été remplacé par le numéro réel.');
        self::assertSame(1, (int) $ligneCommande['EstRegularise']);
        self::assertSame(1, (int) $ligneCommande['EstCompleted']);
        self::assertNotNull($ligneCommande['DateDeRegularisation']);
        self::assertSame(
            '2026-02-01',
            (new \DateTimeImmutable((string) $ligneCommande['DateDeRegularisation']))->format('Y-m-d'),
            'La date de régularisation soumise doit avoir été persistée.',
        );

        $mouvementsApres = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertSame($mouvementsAvant, $mouvementsApres, 'Aucun MouvementStock ne doit avoir été créé par la régularisation, via le chemin HTTP complet.');

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame((string) $stockAvant, (string) $stockApres, 'Le stock ne doit pas avoir été modifié par la régularisation.');

        // La commande disparaît du listing "à régulariser" après régularisation.
        $crawlerListing = $this->client->request('GET', '/regularisation');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($numeroReel, $crawlerListing->filter('table')->text(), 'La commande régularisée ne doit plus apparaître dans le listing "en attente".');
    }

    private function creerCommandeSBCEnAttente(Produit $produit, int $quantite): Commande
    {
        $numBonLivraison = 'BL-T6-REG-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->clientJetable->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonUseCase->execute($donnees, 'testeur.uc-m4-04-t6')->commande;
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $donnees = new CreerCommandeCommande(
            idClient: $this->clientJetable->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($donnees, 'testeur.uc-m4-04-t6')->commande;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6REG%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-04 T6',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-04-t6')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T6-REG-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-04-t6');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t6reg.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
