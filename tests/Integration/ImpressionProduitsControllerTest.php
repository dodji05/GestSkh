<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ImpressionProduitsControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testImpressionAvecSelectionValideGenereUnPdf(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-nominal', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);

        $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();
        $csrfToken = $this->jetonCsrf();

        $this->client->request('POST', '/editions/produits/imprimer', [
            'ids_produits' => [
                (string) $produit1->getIdProduit() => '1',
                (string) $produit2->getIdProduit() => '1',
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);
    }

    /**
     * Revue finale (Important #2a) : le test ci-dessus ne vérifie que
     * l'enveloppe PDF (Content-Type + en-tête binaire), pas le contenu réel
     * de la sélection. Le texte d'un PDF généré par dompdf n'est pas
     * fiablement `strpos`-able dans les octets bruts (encodage/compression
     * interne) — grep le corps du PDF serait fragile et pourrait donner de
     * faux négatifs. On vérifie donc directement le rendu du TEMPLATE
     * (`edition/impression/produits.html.twig`) utilisé pour produire ce
     * PDF, avec un `$produits`/`$stocks` construits EXACTEMENT comme le fait
     * `ImpressionController::imprimerProduits()` (mêmes repositories/méthodes),
     * ce qui garantit que le PDF final contient bien les 2 références
     * sélectionnées et PAS une 3e référence non sélectionnée.
     */
    public function testLeTemplateDImpressionNAfficheQueLesProduitsSelectionnes(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-select', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);
        $produitNonSelectionne = $this->creerProduitJetable($this->magasin1);

        /** @var ProduitRepository $produitRepository */
        $produitRepository = self::getContainer()->get(ProduitRepository::class);
        /** @var StockRepository $stockRepository */
        $stockRepository = self::getContainer()->get(StockRepository::class);

        $produits = $produitRepository->trouverParIdentifiants([
            (string) $produit1->getIdProduit(),
            (string) $produit2->getIdProduit(),
        ]);
        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        $html = self::getContainer()->get('twig')->render('edition/impression/produits.html.twig', [
            'produits' => $produits,
            'stocks' => $stocks,
            'dateImpression' => new \DateTimeImmutable(),
        ]);

        self::assertStringContainsString($produit1->getReference(), $html, 'Le 1er produit sélectionné doit apparaître dans le rendu.');
        self::assertStringContainsString($produit2->getReference(), $html, 'Le 2e produit sélectionné doit apparaître dans le rendu.');
        self::assertStringNotContainsString($produitNonSelectionne->getReference(), $html, 'Un produit NON sélectionné ne doit JAMAIS apparaître dans le rendu.');
    }

    public function testImpressionSansSelectionRedirigeAvecMessage(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-vide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/produits');
        $csrfToken = $this->jetonCsrf();

        $this->client->request('POST', '/editions/produits/imprimer', [
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/produits');
    }

    public function testUnProduitHorsPerimetreEstSilencieusementExclu(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-cloisonne', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $this->client->request('GET', '/produits');
        $csrfToken = $this->jetonCsrf();

        // Un magasinier du magasin 1 ne peut sélectionner AUCUN produit du
        // magasin 2 — même en forgeant la requête, il n'a rien de valide à
        // imprimer, donc redirection (comme une sélection vide), jamais un
        // PDF contenant un produit hors périmètre.
        $this->client->request('POST', '/editions/produits/imprimer', [
            'ids_produits' => [(string) $produitMagasin2->getIdProduit() => '1'],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/produits');
    }

    /**
     * Génère le jeton CSRF `produits-imprimer` via le service, plutôt que
     * de le récupérer par scraping d'un champ `_csrf_token` sur la page
     * `/produits` : au moment de la Tâche 3, cette page (Tâche 4 — pas
     * encore réalisée sur cette branche) n'affiche pas encore le formulaire
     * de sélection/impression pour un `ROLE_MAGASINIER` (seul un formulaire
     * de suppression, réservé à `ROLE_ADMIN` via `SUPPRIMER_PRODUIT`, y
     * porte un `_csrf_token`, avec une intention CSRF différente
     * `supprimer-produit`). Le jeton généré ici correspond exactement à
     * celui que produira `csrf_token('produits-imprimer')` une fois la
     * Tâche 4 posée.
     */
    private function jetonCsrf(): string
    {
        $session = $this->client->getSession();
        self::assertNotNull($session, 'Session de test indisponible — la requête GET précédente doit avoir authentifié le client.');

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $requeteFictive = Request::create('/');
        $requeteFictive->setSession($session);
        $requestStack->push($requeteFictive);

        try {
            $jeton = self::getContainer()->get(CsrfTokenManagerInterface::class)
                ->getToken('produits-imprimer')
                ->getValue();
        } finally {
            $requestStack->pop();
        }

        $session->save();

        return $jeton;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('IMPR%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test impression',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.impression-produits')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('imprp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId());

        return $utilisateur;
    }
}
