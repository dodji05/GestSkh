<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\BonLivraison;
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
 * UC-M4-06/07 (Tâche 7 du sous-lot ④ du module M4) — test HTTP réel de
 * `BonLivraisonController::modifier()`/`annuler()`.
 *
 * `ModifierAnnulerBonLivraisonUseCaseTest` (Tâche 5) et
 * `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest` (Tâche 6) appellent
 * les use cases directement et ne peuvent donc pas prouver le cloisonnement
 * en écriture posé dans le CONTRÔLEUR (404 sur accès hors périmètre), le
 * routage document-entier/ligne-à-ligne décidé par le contrôleur lui-même,
 * ni les permissions réelles (`PermissionVoter::voteModifierOuAnnulerBl()`)
 * — même complémentarité que `VenteDirecteControllerTest` vis-à-vis de
 * `ValiderVenteDirecteUseCaseTest`.
 *
 * `controle_role_bl_actif` (`config/services.yaml`) vaut `false` par défaut
 * dans cet environnement de test : tout magasinier/secrétaire authentifié
 * est autorisé sur `MODIFIER_BL`/`ANNULER_BL`, pas seulement le créateur du
 * BL — comportement WinDev reconduit, testé explicitement ici (positif). Le
 * mode resserré (`controle_role_bl_actif = true`, refus au non-créateur) est
 * déjà couvert par `tests/Unit/Security/PermissionVoterTest.php`
 * (`testModifierBlControleActifRefuseAUnNonCreateurNonAdmin()` et
 * l'équivalent pour `ANNULER_BL`) : pas de patron connu dans ce projet pour
 * surcharger un paramètre de container en test HTTP `WebTestCase` sans
 * modifier un fichier de configuration — non re-testé ici en HTTP, signalé
 * comme couvert uniquement au niveau unitaire, conformément au brief.
 *
 * Patrons suivis à l'identique : `VenteDirecteControllerTest` (structure
 * HTTP générale, `disableReboot()`, cloisonnement) et
 * `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest` (Tâche 6, fixture
 * BL `commun` à deux magasins — `creerCommandeJetableMultiLignes()` /
 * `validerBLJetable()` repris tels quels).
 *
 * ISOLATION — même patron que les deux précédents : `disableReboot()` pour
 * garder une seule connexion DBAL sur toute la séquence de requêtes, et un
 * rollback en tearDown().
 */
final class BonLivraisonModificationControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client_;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client HTTP UC-M4-06/07 T7 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP UC-M4-06/07 T7 '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $this->fournisseur = $fournisseur;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // 1. Authentification / permission MODIFIER_BL / ANNULER_BL.
    // -----------------------------------------------------------------

    public function testUnUtilisateurNonAuthentifieEstRefuseSurModifierEtAnnuler(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseRedirects();

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseRedirects();
    }

    /**
     * Le créateur du BL (peu importe le rôle exact) est autorisé sur les
     * deux actions, en GET (accès à l'écran) comme preuve positive de
     * `voteModifierOuAnnulerBl()`.
     */
    public function testLeCreateurDuBlEstAutoriseSurModifierEtAnnuler(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-createur', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetableParUtilisateur($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5'], $magasinier->getUserIdentifier());
        self::assertSame($magasinier->getUserIdentifier(), $bonLivraison->getSaisiPar(), 'Précondition : le magasinier doit être le créateur.');

        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Le créateur du BL doit pouvoir accéder à modifier() (pas de 403).');

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Le créateur du BL doit pouvoir accéder à annuler() (pas de 403).');
    }

    public function testLAdministrateurEstToujoursAutoriseMemeSurUnBlDUnAutreCreateur(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-createur-admin', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetableParUtilisateur($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5'], $magasinier->getUserIdentifier());

        $admin = $this->creerUtilisateurJetable('t7-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('L\'administrateur doit toujours pouvoir accéder à modifier(), même sur un BL créé par un autre utilisateur.');

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('L\'administrateur doit toujours pouvoir accéder à annuler(), même sur un BL créé par un autre utilisateur.');
    }

    /**
     * Comportement PAR DÉFAUT (`controle_role_bl_actif` désactivé, vérifié
     * dans `config/services.yaml`) : un AUTRE magasinier/secrétaire — PAS le
     * créateur du BL — est AUSSI autorisé. Comportement WinDev reconduit,
     * pas une lacune (docblock de `PermissionVoter::voteModifierOuAnnulerBl()`).
     */
    public function testUnAutreMagasinierNonCreateurEstAussiAutoriseParDefaut(): void
    {
        $createur = $this->creerUtilisateurJetable('t7-non-createur-1', ['ROLE_MAGASINIER']);
        $createur->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetableParUtilisateur($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5'], $createur->getUserIdentifier());

        $autreMagasinier = $this->creerUtilisateurJetable('t7-non-createur-2', ['ROLE_MAGASINIER']);
        $autreMagasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        self::assertNotSame($createur->getUserIdentifier(), $autreMagasinier->getUserIdentifier());

        $this->client->loginUser($autreMagasinier);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('controle_role_bl_actif=false : un magasinier non-créateur doit pouvoir accéder à modifier() (comportement WinDev par défaut).');

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('controle_role_bl_actif=false : un magasinier non-créateur doit pouvoir accéder à annuler() (comportement WinDev par défaut).');
    }

    public function testUneSecretaireNonCreatriceEstAussiAutoriseeParDefaut(): void
    {
        $createur = $this->creerUtilisateurJetable('t7-non-createur-secr-1', ['ROLE_MAGASINIER']);
        $createur->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetableParUtilisateur($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5'], $createur->getUserIdentifier());

        $secretaire = $this->creerUtilisateurJetable('t7-non-createur-secr-2', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('controle_role_bl_actif=false : une secrétaire non-créatrice doit pouvoir accéder à modifier().');

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('controle_role_bl_actif=false : une secrétaire non-créatrice doit pouvoir accéder à annuler().');
    }

    // -----------------------------------------------------------------
    // 2. Cloisonnement — utilisateur hors périmètre d'un BL non-commun.
    // -----------------------------------------------------------------

    public function testUnUtilisateurHorsPerimetreRecoit404SurModifierEnGet(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('t7-hors-perim-mod', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'Un utilisateur hors périmètre ne doit voir aucun formulaire (404, pas 403).');
    }

    public function testUnUtilisateurHorsPerimetreRecoit404SurAnnulerEnGet(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('t7-hors-perim-ann', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'Un utilisateur hors périmètre ne doit voir aucun récapitulatif (404, pas 403).');
    }

    public function testUnUtilisateurHorsPerimetreRecoit404SurModifierEnPostEtRienNEstModifie(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('t7-hors-perim-post', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        // Jeton CSRF forgé (le formulaire n'a jamais été affiché à cet
        // utilisateur) : peu importe sa validité, le 404 doit être renvoyé
        // AVANT toute vérification CSRF (résolution + cloisonnement en tête
        // de méthode).
        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $idBonLivraison), [
            'num_bon_livraison' => $bonLivraison->getNumBonLivraison(),
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '3']],
            '_csrf_token' => 'jeton-invalide',
        ]);
        self::assertResponseStatusCodeSame(404);

        $ligneInchangee = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($ligneInchangee);
        self::assertSame('5', (string) $ligneInchangee['Quantité'], 'Rien ne doit avoir été modifié.');
    }

    public function testUnUtilisateurHorsPerimetreRecoit404SurAnnulerEnPostEtRienNEstAnnule(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('t7-hors-perim-ann-post', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $idBonLivraison), [
            '_csrf_token' => 'jeton-invalide',
        ]);
        self::assertResponseStatusCodeSame(404);

        $bonLivraisonEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($bonLivraisonEncore, 'Le BL ne doit pas avoir été annulé.');
    }

    // -----------------------------------------------------------------
    // 3. Routage document-entier vs ligne-à-ligne (BL commun, via HTTP).
    // -----------------------------------------------------------------

    /**
     * Sur un BL `commun`, un non-admin qui soumet, via une vraie requête
     * HTTP POST avec CSRF réel, une modification de SES lignes uniquement :
     * les lignes de l'AUTRE magasin doivent rester physiquement intactes en
     * base après la requête — preuve du routage vers
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase` déclenchée par le
     * contrôleur, pas par un appel direct au use case (complète la Tâche 6).
     */
    public function testSurUnBlCommunUnNonAdminQuiModifieSesLignesLaisseLesLignesDeLAutreMagasinIntactes(): void
    {
        $magasinier1 = $this->creerUtilisateurJetable('t7-routage-m1', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        self::assertTrue($bonLivraison->isCommun());
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $ligneMagasin2Avant = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit2->getIdProduit()],
        );
        self::assertNotFalse($ligneMagasin2Avant);
        $idLigneMagasin2Avant = $ligneMagasin2Avant['IDLigneBonLivraison'];

        $this->client->loginUser($magasinier1);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $idBonLivraison));
        self::assertResponseIsSuccessful();
        self::assertTrue($crawler->filter('.alert-info')->count() > 0, 'Le formulaire doit signaler le mode ligne à ligne pour un non-admin sur un BL commun.');

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $idBonLivraison), [
            'lignes' => [0 => ['id_produit' => (string) $produit1->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        // Fix Important #2 (revue finale whole-branch) : mécanisme ligne à
        // ligne, l'en-tête n'est jamais recréé — redirige vers l'écran de
        // résumé avec le MÊME id, plus vers `commande_livrables` (cul-de-sac
        // pour un BL commun/Cas 2-3).
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $idBonLivraison));

        // Lignes du magasin 2 : identiques (même identifiant), pas touchées.
        $ligneMagasin2Apres = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit2->getIdProduit()],
        );
        self::assertNotFalse($ligneMagasin2Apres, 'La ligne du magasin 2 doit toujours exister.');
        self::assertSame($idLigneMagasin2Avant, $ligneMagasin2Apres['IDLigneBonLivraison'], 'Même identifiant : pas supprimée/recréée par la requête HTTP.');
        self::assertSame('10', (string) $ligneMagasin2Apres['Quantité'], 'Quantité du magasin 2 inchangée par la requête HTTP.');

        // Lignes du magasin 1 : modifiées.
        $lignesMagasin1Apres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit1->getIdProduit()],
        );
        self::assertCount(1, $lignesMagasin1Apres);
        self::assertSame('6', (string) $lignesMagasin1Apres[0]['Quantité'], 'Nouvelle quantité appliquée via la requête HTTP.');

        // En-tête : ni supprimé, ni recréé (mécanisme ligne à ligne).
        $enTeteEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($enTeteEncore, 'L\'en-tête doit rester en base, même IDBonLivraison.');
    }

    // -----------------------------------------------------------------
    // 4. Parcours nominal bout en bout.
    // -----------------------------------------------------------------

    /**
     * Document entier (BL non-commun) : modification via HTTP -> ancien BL
     * (même IDBonLivraison recherché) absent tel quel, nouveau présent avec
     * le même NumBonLivraison (numéro réutilisé, RG-VTE-30).
     */
    public function testParcoursNominalDocumentEntierViaHttp(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-nominal-doc', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, false);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $ancienId));
        self::assertResponseIsSuccessful();
        self::assertFalse($crawler->filter('.alert-info')->count() > 0, 'Un BL non-commun doit passer par le mécanisme document entier (pas de bandeau ligne à ligne).');

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $ancienId), [
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '15']],
            '_csrf_token' => $csrfToken,
        ]);

        $ancienBl = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertFalse($ancienBl, 'L\'ancien enregistrement (même IDBonLivraison) doit avoir été supprimé (suppression physique + recréation).');

        $nouveauBl = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertNotFalse($nouveauBl, 'Un nouveau BonLivraison avec le MÊME NumBonLivraison doit exister.');
        self::assertNotSame($ancienId, $nouveauBl['IDBonLivraison'], 'Nouvel enregistrement (nouvel identifiant technique), numéro fonctionnel réutilisé.');

        // Fix Important #2 (revue finale whole-branch) : document entier,
        // redirige vers l'écran de résumé du NOUVEAU BL recréé, plus vers
        // `commande_livrables`.
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $nouveauBl['IDBonLivraison']));

        $lignesNouvelles = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$nouveauBl['IDBonLivraison']]);
        self::assertCount(1, $lignesNouvelles);
        self::assertSame('15', (string) $lignesNouvelles[0]['Quantité']);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('15', (string) $stockApres, '30 - 15 (nouvelle quantité livrée, après restockage des 10 initiaux) = 15.');
    }

    /**
     * Ligne à ligne (BL commun, non-admin) : modification via HTTP -> lignes
     * du périmètre modifiées, lignes de l'autre magasin intactes. Reprend le
     * même scénario que le test de routage ci-dessus, en insistant sur le
     * bout-en-bout SQL (stock, en-tête) plutôt que seulement les lignes.
     */
    public function testParcoursNominalLigneALigneViaHttp(): void
    {
        $magasinier1 = $this->creerUtilisateurJetable('t7-nominal-lal', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier1);

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $idBonLivraison));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $idBonLivraison), [
            'lignes' => [0 => ['id_produit' => (string) $produit1->getIdProduit(), 'quantite' => '4']],
            '_csrf_token' => $csrfToken,
        ]);
        // Fix Important #2 (revue finale whole-branch) : mécanisme ligne à
        // ligne, l'en-tête n'est jamais recréé — redirige vers l'écran de
        // résumé avec le MÊME id.
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $idBonLivraison));

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('16', (string) $stockMagasin1, '20 - 4 = 16 (restockage des 10 initiaux puis nouvelle livraison de 4).');

        $stockMagasin2 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit2->getIdProduit()]);
        self::assertSame('10', (string) $stockMagasin2, 'Stock du magasin 2 inchangé (20 - 10 = 10), jamais touché par la requête HTTP du magasinier 1.');

        $lignesMagasin2 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertCount(1, $lignesMagasin2);
        self::assertSame('10', (string) $lignesMagasin2[0]['Quantité']);

        $enTeteEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($enTeteEncore, 'L\'en-tête doit rester en base (mécanisme ligne à ligne, pas de suppression du document).');
    }

    // -----------------------------------------------------------------
    // 5. Écran d'annulation : GET ne déclenche rien, POST annule réellement.
    // -----------------------------------------------------------------

    public function testGetSurAnnulerAfficheLeRecapitulatifSansDeclencherLAnnulation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-annuler-get', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $idBonLivraison));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form button[type="submit"]'), 'Le récapitulatif doit présenter un bouton de confirmation explicite, pas déjà déclenché.');

        $bonLivraisonEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($bonLivraisonEncore, 'Un simple GET ne doit jamais déclencher l\'annulation : le BL doit toujours exister en base.');

        $stockInchange = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('5', (string) $stockInchange, 'Stock inchangé après un simple GET (10 - 5 livrés = 5).');
    }

    public function testPostSurAnnulerAvecCsrfValideDeclencheLAnnulationReelle(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-annuler-post', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $idBonLivraison));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $idBonLivraison), [
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects('/commandes/livrables');

        $bonLivraisonApres = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertFalse($bonLivraisonApres, 'Le POST avec CSRF valide doit avoir réellement supprimé le BL (annulation document entier).');

        $stockRestocke = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stockRestocke, 'Restockage intégral (10 - 5 + 5 = 10).');
    }

    public function testPostSurAnnulerAvecCsrfInvalideEstRefuseEtNAnnuleRien(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-annuler-csrf-invalide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $idBonLivraison), [
            '_csrf_token' => 'jeton-invalide',
        ]);
        self::assertResponseStatusCodeSame(403);

        $bonLivraisonEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($bonLivraisonEncore, 'Un CSRF invalide ne doit rien annuler.');
    }

    // -----------------------------------------------------------------
    // 6. Cascade Commande — Cas 2/3 désormais autorisés sur modifier()/
    // annuler() (spec 2026-08-27-ecran-resume-bl-design.md §3/§4).
    // -----------------------------------------------------------------

    public function testAnnulerUnBlVenteDirecteViaHttpSupprimeAussiLaCommandeAutoGeneree(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-vd-ann', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL VD doit désormais accéder à l\'écran d\'annulation (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()), [
            '_csrf_token' => $csrfToken,
        ]);
        // Fix Important #2 (revue finale whole-branch) : annulation document
        // entier d'un BL VD — le BL n'existe plus, `bon_livraison_resume` est
        // inutilisable ; redirige vers la route d'entrée du type (VD).
        self::assertResponseRedirects('/vente-directe/nouveau');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande VD auto-générée doit avoir été supprimée en cascade via la requête HTTP.');
    }

    public function testAnnulerUnBlSbcNonRegulariseViaHttpSupprimeAussiLaCommandeAutoGeneree(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-sbc-ann', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL SBC non régularisé doit désormais accéder à l\'écran d\'annulation (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()), [
            '_csrf_token' => $csrfToken,
        ]);
        // Fix Important #2 (revue finale whole-branch) : annulation document
        // entier d'un BL SBC non régularisé — le BL n'existe plus,
        // `bon_livraison_resume` est inutilisable ; redirige vers la route
        // d'entrée du type (SBC).
        self::assertResponseRedirects('/livraison-sans-bc/nouveau');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande SBC non régularisée doit avoir été supprimée en cascade via la requête HTTP.');
    }

    public function testModifierUnBlVenteDirecteViaHttpEstAccepteEtResynchroniseLesLigneCde(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-vd-mod', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $numBonLivraison = $bonLivraison->getNumBonLivraison();
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL VD doit désormais accéder au formulaire de modification (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()), [
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '9']],
            '_csrf_token' => $csrfToken,
        ]);

        $nouveauBl = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertNotFalse($nouveauBl, 'Un nouveau BonLivraison avec le MÊME NumBonLivraison doit exister.');

        // Fix Important #2 (revue finale whole-branch) : modification
        // document entier — redirige vers l'écran de résumé du NOUVEAU BL
        // recréé.
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $nouveauBl['IDBonLivraison']));

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('9', (string) $ligneCdeApres[0]['Quantité'], 'La LigneCde doit avoir été resynchronisée via la requête HTTP.');
    }

    public function testModifierUnBlSbcRegulariseViaHttpEstAccepteMaisNeTouchePasLesLigneCde(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-sbc-reg-mod', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $regulariserCommandeUseCase = self::getContainer()->get(\App\Application\UseCase\RegulariserCommandeUseCase::class);
        $regulariserCommandeUseCase->execute(
            $commande,
            new \App\Application\Command\RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.t8-sbc-reg-mod',
        );

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL SBC régularisé doit accéder au formulaire de modification, traité comme le Cas 1.');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $numBonLivraisonOrigine = $bonLivraison->getNumBonLivraison();

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()), [
            'num_bon_livraison' => $numBonLivraisonOrigine,
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '2']],
            '_csrf_token' => $csrfToken,
        ]);

        $nouveauBl = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraisonOrigine]);
        self::assertNotFalse($nouveauBl, 'Un nouveau BonLivraison avec le MÊME NumBonLivraison doit exister.');

        // Fix Important #2 (revue finale whole-branch) : modification
        // document entier (SBC régularisé traité comme le Cas 1) — redirige
        // vers l'écran de résumé du NOUVEAU BL recréé.
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $nouveauBl['IDBonLivraison']));

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('5', (string) $ligneCdeApres[0]['Quantité'], 'Une Commande régularisée garde sa LigneCde d\'origine : jamais resynchronisée, même via HTTP.');
    }

    // -----------------------------------------------------------------
    // 7. Finding Important I-1 — soumission vide sur modifier() (ligne à
    // ligne) refusée, jamais interprétée comme une annulation silencieuse.
    // -----------------------------------------------------------------

    public function testSurUnBlCommunUneSoumissionAToutesLesQuantitesEffaceesEstRefuseeEtNeSupprimeRien(): void
    {
        $magasinier1 = $this->creerUtilisateurJetable('t7-i1-vide', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier1);

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $idBonLivraison));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // Toutes les quantités effacées (aucune ligne id_produit/quantite
        // renseignée) : `extraireLignes()` produit une liste VIDE.
        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $idBonLivraison), [
            'lignes' => [0 => ['id_produit' => '', 'quantite' => '']],
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseIsSuccessful('Une soumission vide doit être refusée et réafficher le formulaire (pas de redirection de succès).');
        self::assertStringContainsString(
            'Un bon de livraison doit comporter au moins une ligne.',
            (string) $this->client->getResponse()->getContent(),
            'Le message doit être celui de RG-VTE-25/LigneRequiseException::pourBonLivraison().',
        );

        // Rien n'a été touché : ni les lignes du magasinier 1, ni celles de
        // l'autre magasinier, ni le stock.
        $lignesMagasin1 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertCount(1, $lignesMagasin1);
        self::assertSame('10', (string) $lignesMagasin1[0]['Quantité'], 'La soumission vide ne doit RIEN avoir annulé silencieusement.');

        $lignesMagasin2 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertCount(1, $lignesMagasin2);
        self::assertSame('10', (string) $lignesMagasin2[0]['Quantité']);

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('10', (string) $stockMagasin1, 'Stock inchangé (20 - 10 = 10) : aucun restockage ne doit avoir eu lieu.');
    }

    // -----------------------------------------------------------------
    // 8. Finding Important I-3 — num_bon_livraison posté est ignoré, le
    // numéro RÉEL du BL est toujours réutilisé (RG-VTE-30, défense en
    // profondeur même si le champ HTML est en lecture seule).
    // -----------------------------------------------------------------

    public function testUnNumeroDeBlForgeDansLePostEstIgnoreLeNouveauBlGardeLeNumeroDOrigine(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-i3-num-forge', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, false);

        $numBonLivraisonOrigine = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraisonOrigine, [$produit->getIdProduit() => '10']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $ancienId));
        self::assertResponseIsSuccessful();
        self::assertSame(
            0,
            $crawler->filter('input[name="num_bon_livraison"]')->count(),
            'Le champ N° de BL ne doit plus être soumis (pas d\'attribut name) : lecture seule côté template.',
        );

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numeroForge = $this->numeroJetable('BL-FORGE');

        // Requête POST FORGÉE (le formulaire réel ne soumet plus ce champ) :
        // même si un attaquant réinjecte `num_bon_livraison`, le contrôleur
        // doit l'ignorer et utiliser la valeur RÉELLE de l'entité.
        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $ancienId), [
            'num_bon_livraison' => $numeroForge,
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '15']],
            '_csrf_token' => $csrfToken,
        ]);

        $blAvecNumeroForge = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numeroForge]);
        self::assertFalse($blAvecNumeroForge, 'Aucun BonLivraison ne doit porter le numéro forgé.');

        $blAvecNumeroOrigine = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraisonOrigine]);
        self::assertNotFalse($blAvecNumeroOrigine, 'Le nouveau BonLivraison doit avoir gardé le numéro D\'ORIGINE (RG-VTE-30), pas le numéro forgé posté.');
        self::assertNotSame($ancienId, $blAvecNumeroOrigine['IDBonLivraison'], 'Nouvel enregistrement technique, même numéro fonctionnel.');

        // Fix Important #2 (revue finale whole-branch) : modification
        // document entier — redirige vers l'écran de résumé du NOUVEAU BL
        // recréé (numéro d'origine réutilisé, pas le numéro forgé).
        self::assertResponseRedirects(sprintf('/bons-livraison/%s/resume', $blAvecNumeroOrigine['IDBonLivraison']));
    }

    // -----------------------------------------------------------------
    // Fixtures.
    // -----------------------------------------------------------------

    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): BonLivraison
    {
        return $this->validerBLJetableParUtilisateur($commande, $numBonLivraison, $quantitesParIdProduit, 'testeur.uc-m4-06-07-t7');
    }

    private function validerBLJetableParUtilisateur(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit, string $identifiantUtilisateur): BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, $identifiantUtilisateur)->bonLivraison;
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, bool $commun): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: $commun,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t7')->commande;
    }

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function creerCommandeJetableMultiLignes(array $lignes, bool $commun): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: $commun,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: array_map(
                static fn (array $ligne): LigneCommandeCommande => new LigneCommandeCommande(
                    idProduit: (string) $ligne['produit']->getIdProduit(),
                    quantite: (string) $ligne['quantite'],
                ),
                $lignes,
            ),
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t7')->commande;
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ④) — un BL issu du Cas 3
     * (vente directe, `Commande.type === 'VD'`) : `ValiderVenteDirecteUseCase`
     * crée le BC auto-généré ET le BL en une seule opération, jamais présenté
     * à la régularisation.
     */
    private function validerVenteDirecteJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client_->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLVD'),
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.uc-m4-06-07-t7')->bonLivraison;
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ④) — un BL issu du Cas 2
     * (livraison sans bon de commande, `Commande.type === 'SBC'`) : le BC
     * auto-généré porte un numéro PROVISOIRE, `EstRegularise=0`.
     */
    private function validerLivraisonSansBonCommandeJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client_->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLSBC'),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.uc-m4-06-07-t7')->bonLivraison;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-06-07-t7');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('T7MP'),
            libelle: 'Produit HTTP UC-M4-06/07 T7',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-06-07-t7')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t7bl.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-T7%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
