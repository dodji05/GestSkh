<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Validation\MotDePasseValide;
use App\Domain\Entity\Login;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M1-02 — migration des comptes `Login` (authentification legacy) vers
 * `user` (authentification Symfony). Opération UNIQUE, exécutée à la
 * bascule, réservée à l'administrateur (exécution console, hors périmètre
 * du pare-feu HTTP — pas de contrôle de rôle applicatif ici).
 *
 * Idempotence (rejouable sans contrainte technique, brief Tâche 6) :
 * l'email par défaut est déterministe (slug(Utilisateur) + '@skh.local').
 * Si l'opérateur le conserve tel quel sur un compte déjà migré, la
 * contrainte UNIQUE de `user.email` refuse la double création ; l'exception
 * DBAL est interceptée proprement (message opérateur, jamais un stacktrace
 * SQL brut) et le compte est signalé comme déjà migré, sans interrompre le
 * traitement des comptes suivants.
 *
 * Transaction : UNE par compte migré, jamais une transaction globale — si
 * le N-ième compte échoue, les comptes précédents doivent rester migrés,
 * ET le traitement continue avec les comptes suivants (une exception
 * imprévue sur un compte est contenue au niveau du lot, dans execute() ;
 * seule la violation de contrainte UNIQUE sur l'email est traitée ici, au
 * niveau du compte, car elle a une signification métier propre —
 * idempotence, pas une erreur).
 *
 * Contrainte technique associée à ce choix : EntityManager::wrapInTransaction()
 * FERME l'EntityManager sur toute exception non rattrapée en son sein
 * (Doctrine ORM 3.x — voir EntityManager::wrapInTransaction(), bloc
 * `finally` : `if (!$successful) { $this->close(); ... }`). Après le refus
 * d'un compte, une référence d'EntityManager mise en cache dans cette
 * commande serait donc fermée et inutilisable pour les comptes suivants.
 * La commande passe par ManagerRegistry et redemande l'EntityManager
 * courant à chaque compte (jamais de référence conservée au-delà d'un seul
 * compte) ; resetManager() est appelé juste après la capture, pour repartir
 * avec un manager frais au compte suivant.
 *
 * NEUTRALISATION — PÉRIMÈTRE DÉLIBÉRÉMENT LIMITÉ AU MOT DE PASSE :
 * `docs/Lot3/10_Securite.md` §3 parle de « comptes désactivés » ; cette
 * commande ne neutralise QUE `Login.MotDePasse` et laisse `CompteActif`
 * inchangé (décision explicite du porteur de projet, revue finale M1).
 * Raison : la cohabitation WinDev/Symfony est prolongée et actée (CLAUDE.md
 * règle #7, AVENANT §1) — WinDev continue de faire vivre ces comptes
 * pendant toute la période de transition ; désactiver `CompteActif`
 * couperait leur accès WinDev en même temps que leur mot de passe legacy.
 * Le mot de passe suffit à empêcher toute connexion via l'ancienne
 * authentification (`MotDePasse` neutralisé), qui est le seul vecteur que
 * cette commande a pour rôle de fermer.
 *
 * PREMIER ADMINISTRATEUR — AUCUN MÉCANISME AUTOMATIQUE :
 * si aucun compte `Login` source ne porte `Administrateur = 1`
 * (c'est le cas de la base de développement actuelle : ses 4 comptes sont
 * tous `Role` MAGASINIER/SECRETAIRE, aucun admin), cette commande ne crée
 * aucun compte `user` avec `ROLE_ADMIN` — comportement honnête, pas un bug
 * (UC-M1-02 ne définit aucun mapping à inventer). La désignation du tout
 * premier administrateur reste une opération manuelle, hors périmètre de
 * cette commande : après une migration, promouvoir un compte via
 * `UPDATE user SET roles = JSON_ARRAY('ROLE_ADMIN') WHERE email = '...'`
 * (ou une commande console dédiée, à construire si le besoin devient
 * récurrent — non fait ici pour ne pas élargir le périmètre de M1).
 */
#[AsCommand(
    name: 'app:auth:migrer-comptes-login',
    description: 'UC-M1-02 — migre les comptes Login actifs vers user (opération unique de bascule, réservée à l\'administrateur)',
)]
final class MigrerComptesLoginCommand extends Command
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const string APPLICATION = 'SYMFONY';

    private const string DOMAINE_EMAIL = '@skh.local';

    private const string OPTION_AUCUN_MAGASIN = 'Aucun (administrateur)';

    /**
     * Dictionnaire B.4 : « system » pour les actions automatiques, sans
     * acteur authentifié — exactement la situation ici (M1 n'existe pas
     * encore au moment d'une migration : le compte migré ne peut pas avoir
     * agi sur lui-même, et l'opérateur qui lance la commande n'est pas non
     * plus le sujet de l'action). Même valeur que
     * AuditableEntityListener::UTILISATEUR, qui documente le même principe
     * pour l'étage 2 de l'audit.
     */
    private const string UTILISATEUR_MIGRATION = 'system';

    private const string RESULTAT_MIGRE = 'migre';

    private const string RESULTAT_DEJA_MIGRE = 'deja_migre';

    private const string RESULTAT_IGNORE = 'ignore';

    private const int LONGUEUR_MOT_DE_PASSE = 20;

    /**
     * Ambiguïtés visuelles exclues (0/O, 1/l/I...) : le mot de passe n'est
     * affiché qu'une fois, une confusion de lecture serait bloquante pour
     * l'utilisateur migré. Les quatre familles de caractères sont réparties
     * pour donner à PasswordStrength (Tâche 3, MotDePasseValide) une entropie
     * confortablement au-dessus du seuil MEDIUM.
     */
    private const string ALPHABET_MOT_DE_PASSE = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%^&*-_=+';

    private const int TENTATIVES_MAX_MOT_DE_PASSE = 10;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
        private readonly AuditTrail $auditTrail,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $manager = $this->entityManager();

        /** @var list<Login> $logins */
        $logins = $manager->getRepository(Login::class)->findAll();

        /** @var list<string> $idsActifs */
        $idsActifs = [];

        foreach ($logins as $login) {
            if ($login->isCompteActif() === true) {
                $idsActifs[] = (string) $login->getIdLogin();

                continue;
            }

            // Comportement conforme (brief Tâche 6) : signalé, pas une erreur.
            $io->text(sprintf(
                'Compte « %s » (IDLogin %s) : CompteActif=0 — non migré (comportement conforme).',
                $login->getUtilisateur() ?? '(sans nom)',
                $login->getIdLogin(),
            ));
        }

        if ($idsActifs === []) {
            $io->success('Aucun compte actif à migrer.');

            return Command::SUCCESS;
        }

        /** @var array<string, string> $magasinsParId IDMagasin => libellé lisible */
        $magasinsParId = [];

        foreach ($manager->getRepository(Magasin::class)->findBy([], ['nomMagasin' => 'ASC']) as $magasin) {
            \assert($magasin instanceof Magasin);
            $magasinsParId[(string) $magasin->getIdMagasin()] = sprintf(
                '%s (IDMagasin %s)',
                $magasin->getNomMagasin(),
                $magasin->getIdMagasin(),
            );
        }

        $migres = 0;
        $dejaMigres = 0;
        $ignores = 0;

        foreach ($idsActifs as $idLogin) {
            try {
                $resultat = $this->migrerUnCompte($io, $input, $output, $idLogin, $magasinsParId);
            } catch (\Throwable $exception) {
                // Un compte en échec ne doit JAMAIS interrompre le traitement
                // des comptes suivants (brief Tâche 6) — seule
                // UniqueConstraintViolationException était rattrapée plus
                // bas ; toute autre exception (panne DB transitoire,
                // épuisement du générateur de mot de passe...) est
                // maintenant elle aussi contenue ici, au niveau du lot.
                $io->error(sprintf(
                    'Erreur inattendue sur le compte IDLogin %s : %s — compte ignoré, les comptes suivants sont traités normalement.',
                    $idLogin,
                    $exception->getMessage(),
                ));

                // wrapInTransaction() ferme l'EntityManager sur toute
                // exception (cf. docblock de classe) : un manager frais est
                // nécessaire avant le compte suivant.
                $this->doctrine->resetManager();
                ++$ignores;

                continue;
            }

            match ($resultat) {
                self::RESULTAT_MIGRE => ++$migres,
                self::RESULTAT_DEJA_MIGRE => ++$dejaMigres,
                self::RESULTAT_IGNORE => ++$ignores,
            };
        }

        $io->writeln(sprintf(
            '%d compte(s) migré(s), %d déjà migré(s) (idempotence), %d ignoré(s).',
            $migres,
            $dejaMigres,
            $ignores,
        ));

        if ($ignores > 0) {
            $io->error('Au moins un compte n\'a pas pu être migré — voir le détail ci-dessus.');

            return Command::FAILURE;
        }

        $io->success('Migration terminée.');

        return Command::SUCCESS;
    }

    /**
     * @param array<string, string> $magasinsParId IDMagasin => libellé lisible
     *
     * @return string self::RESULTAT_MIGRE|self::RESULTAT_DEJA_MIGRE|self::RESULTAT_IGNORE
     */
    private function migrerUnCompte(
        SymfonyStyle $io,
        InputInterface $input,
        OutputInterface $output,
        string $idLogin,
        array $magasinsParId,
    ): string {
        $manager = $this->entityManager();
        $login = $manager->getRepository(Login::class)->find($idLogin);

        if (!$login instanceof Login) {
            // Ne peut arriver qu'en cas de suppression concurrente entre la
            // lecture initiale de la liste et ce tour — signalé, pas une
            // exception qui interromprait le traitement des autres comptes.
            $io->warning(sprintf('Compte IDLogin %s introuvable — non migré.', $idLogin));

            return self::RESULTAT_IGNORE;
        }

        $io->section(sprintf('Compte « %s » (IDLogin %s)', $login->getUtilisateur() ?? '(sans nom)', $idLogin));

        $roles = $this->determinerRoles($login);

        if ($roles === null) {
            // CLAUDE.md : « en cas de doute sur une règle métier, demander,
            // ne pas inventer. » — un Role autre que MAGASINIER/SECRETAIRE,
            // ou ni rôle reconnu ni Administrateur=1, n'a pas de mapping
            // défini par UC-M1-02 : le compte est ignoré plutôt que deviné.
            $io->warning(sprintf(
                'Rôle non exploitable pour « %s » (Role=%s, Administrateur=%s) — compte ignoré.',
                $login->getUtilisateur() ?? '(sans nom)',
                $login->getRole() ?? '(vide)',
                $login->isAdministrateur() === true ? '1' : '0',
            ));

            return self::RESULTAT_IGNORE;
        }

        $emailParDefaut = $this->slugifierEmail($login->getUtilisateur() ?? ('login-'.$idLogin));

        $questionEmail = new Question('Email pour ce compte', $emailParDefaut);
        $email = (string) $this->getHelper('question')->ask($input, $output, $questionEmail);

        $choix = array_merge([self::OPTION_AUCUN_MAGASIN], array_values($magasinsParId));
        $questionMagasin = new ChoiceQuestion('Magasin de rattachement', $choix, 0);
        $reponseMagasin = (string) $this->getHelper('question')->ask($input, $output, $questionMagasin);

        $idMagasinChoisi = null;

        if ($reponseMagasin !== self::OPTION_AUCUN_MAGASIN) {
            $trouve = array_search($reponseMagasin, $magasinsParId, true);
            $idMagasinChoisi = $trouve === false ? null : $trouve;
        }

        $motDePasseProvisoire = $this->genererMotDePasseProvisoire();

        try {
            $idUserCree = $manager->wrapInTransaction(
                function () use ($manager, $login, $email, $roles, $idMagasinChoisi, $motDePasseProvisoire): string {
                    $magasin = $idMagasinChoisi !== null
                        ? $manager->getRepository(Magasin::class)->find($idMagasinChoisi)
                        : null;
                    $magasin = $magasin instanceof Magasin ? $magasin : null;

                    $user = new User();
                    $user->setEmail($email);
                    $user->setRoles($roles);
                    $user->setMagasin($magasin);
                    $user->setFirstConnexion(true);
                    $user->setPassword($this->passwordHasher->hashPassword($user, $motDePasseProvisoire));

                    $manager->persist($user);
                    // Nécessaire ici : l'IDENTITY de $user n'existe qu'après
                    // l'INSERT, et l'audit CREATION ci-dessous a besoin de
                    // son id. Un second flush() dans la même transaction
                    // suit le patron déjà établi (GestionnaireStock::journaliser()
                    // appelé plusieurs fois dans le wrapInTransaction() de
                    // l'appelant).
                    $manager->flush();

                    // Neutralisation par valeur NULL, PAS de suppression de
                    // ligne (contexte Tâche 6) : Login.CodeAgent/NumAgent
                    // restent la clé d'interprétation des SaisiPar
                    // historiques (Dictionnaire A.14). setMotDePasse() est
                    // le SEUL setter de Login touché par cette commande.
                    $login->setMotDePasse(null);

                    // utilisateur = 'system' (Dictionnaire B.4), pas l'email
                    // du compte créé : GestionnaireStock::journaliser() ne
                    // fait PAS ce que la version précédente de ce commentaire
                    // affirmait — il audite l'ACTEUR (SaisiPar du mouvement),
                    // pas le sujet créé, qui est déjà porté séparément par
                    // entite/idEntite ci-dessous. Ici, ni le compte migré
                    // (qui n'existe pas encore au moment de sa propre
                    // création) ni l'opérateur console (dont l'identité
                    // n'est pas capturée par cette commande) ne sont
                    // l'acteur au sens de l'audit — 'system' est le sentinel
                    // déjà établi pour cette situation (cf.
                    // AuditableEntityListener::UTILISATEUR).
                    $entree = $this->auditTrail->construire(
                        action: Action::CREATION,
                        utilisateur: self::UTILISATEUR_MIGRATION,
                        application: self::APPLICATION,
                        entite: 'User',
                        idEntite: (string) $user->getId(),
                        idMagasin: $magasin?->getIdMagasin(),
                        // RG-AUD-07 : jamais le mot de passe provisoire, ni en
                        // clair ni haché, dans les valeurs auditées.
                    );

                    $manager->persist($entree);
                    $manager->flush();

                    return (string) $user->getId();
                },
            );
        } catch (UniqueConstraintViolationException) {
            $io->note(sprintf(
                'Email « %s » déjà attribué à un compte user existant — déjà migré, aucune action (idempotence, pas une erreur).',
                $email,
            ));

            // wrapInTransaction() a fermé l'EntityManager sur cette exception
            // (cf. docblock de classe) — indispensable avant le compte
            // suivant, qui redemandera un manager frais via entityManager().
            $this->doctrine->resetManager();

            return self::RESULTAT_DEJA_MIGRE;
        }

        // Le mot de passe provisoire n'est écrit NULLE PART ailleurs
        // (aucun log, aucun audit) — cette ligne est sa seule sortie.
        $io->note(sprintf('Mot de passe provisoire (affiché une seule fois) : %s', $motDePasseProvisoire));
        $io->success(sprintf('Compte migré → user #%s (%s)', $idUserCree, $email));

        return self::RESULTAT_MIGRE;
    }

    /**
     * @return list<string>|null null si le rôle ne peut pas être déterminé
     *                            sans inventer une règle
     */
    private function determinerRoles(Login $login): ?array
    {
        $roles = match ($login->getRole()) {
            'MAGASINIER' => ['ROLE_MAGASINIER'],
            'SECRETAIRE' => ['ROLE_SECRETAIRE'],
            null => [],
            default => null,
        };

        if ($roles === null) {
            return null;
        }

        if ($login->isAdministrateur() === true) {
            $roles[] = 'ROLE_ADMIN';
        }

        return $roles === [] ? null : $roles;
    }

    private function slugifierEmail(string $utilisateur): string
    {
        $slug = strtolower($utilisateur);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;
        $slug = trim($slug, '-');

        return ($slug === '' ? 'compte' : $slug).self::DOMAINE_EMAIL;
    }

    /**
     * Génère un mot de passe provisoire et le valide avec EXACTEMENT la
     * même contrainte (MotDePasseValide, Tâche 3) qu'un mot de passe saisi
     * par un utilisateur — pas de règle dupliquée qui pourrait diverger.
     *
     * Le générateur contrôle sa propre forme (longueur, alphabet mixte) :
     * une boucle courte suffit, l'échec répété est le signe d'un bug du
     * générateur, pas un cas normal.
     */
    private function genererMotDePasseProvisoire(): string
    {
        $alphabetLongueur = \strlen(self::ALPHABET_MOT_DE_PASSE);

        for ($tentative = 1; $tentative <= self::TENTATIVES_MAX_MOT_DE_PASSE; ++$tentative) {
            $motDePasse = '';

            for ($i = 0; $i < self::LONGUEUR_MOT_DE_PASSE; ++$i) {
                $motDePasse .= self::ALPHABET_MOT_DE_PASSE[random_int(0, $alphabetLongueur - 1)];
            }

            $violations = $this->validator->validate($motDePasse, new MotDePasseValide());

            if (\count($violations) === 0) {
                return $motDePasse;
            }
        }

        throw new \RuntimeException(sprintf(
            'Échec de génération d\'un mot de passe provisoire valide après %d tentatives — vérifier ALPHABET_MOT_DE_PASSE/LONGUEUR_MOT_DE_PASSE.',
            self::TENTATIVES_MAX_MOT_DE_PASSE,
        ));
    }

    /**
     * Jamais mise en cache au-delà d'un seul compte (docblock de classe) :
     * rappelée à chaque fois qu'un EntityManager courant est nécessaire.
     */
    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManager();

        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('EntityManager Doctrine ORM attendu.');
        }

        return $manager;
    }
}
