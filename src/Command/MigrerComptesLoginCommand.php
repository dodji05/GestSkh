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
 * le N-ième compte échoue, les comptes précédents doivent rester migrés.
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

        $enErreur = 0;

        foreach ($idsActifs as $idLogin) {
            if (!$this->migrerUnCompte($io, $input, $output, $idLogin, $magasinsParId)) {
                ++$enErreur;
            }
        }

        if ($enErreur > 0) {
            $io->error(sprintf('%d compte(s) non migré(s) — voir le détail ci-dessus.', $enErreur));

            return Command::FAILURE;
        }

        $io->success('Migration terminée.');

        return Command::SUCCESS;
    }

    /**
     * @param array<string, string> $magasinsParId IDMagasin => libellé lisible
     */
    private function migrerUnCompte(
        SymfonyStyle $io,
        InputInterface $input,
        OutputInterface $output,
        string $idLogin,
        array $magasinsParId,
    ): bool {
        $manager = $this->entityManager();
        $login = $manager->getRepository(Login::class)->find($idLogin);

        if (!$login instanceof Login) {
            // Ne peut arriver qu'en cas de suppression concurrente entre la
            // lecture initiale de la liste et ce tour — signalé, pas une
            // exception qui interromprait le traitement des autres comptes.
            $io->warning(sprintf('Compte IDLogin %s introuvable — non migré.', $idLogin));

            return false;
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

            return false;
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

                    // utilisateur = l'email du compte migré lui-même, comme
                    // les autres audits CREATION du projet identifient
                    // l'entité créée par son propre identifiant (cf.
                    // GestionnaireStock::journaliser()) plutôt que
                    // l'opérateur exécutant la commande.
                    $entree = $this->auditTrail->construire(
                        action: Action::CREATION,
                        utilisateur: $user->getUserIdentifier(),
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
            $io->warning(sprintf(
                'Email « %s » déjà attribué à un compte user existant — compte non migré (idempotence : probablement déjà migré).',
                $email,
            ));

            // wrapInTransaction() a fermé l'EntityManager sur cette exception
            // (cf. docblock de classe) — indispensable avant le compte
            // suivant, qui redemandera un manager frais via entityManager().
            $this->doctrine->resetManager();

            return false;
        }

        // Le mot de passe provisoire n'est écrit NULLE PART ailleurs
        // (aucun log, aucun audit) — cette ligne est sa seule sortie.
        $io->note(sprintf('Mot de passe provisoire (affiché une seule fois) : %s', $motDePasseProvisoire));
        $io->success(sprintf('Compte migré → user #%s (%s)', $idUserCree, $email));

        return true;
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
