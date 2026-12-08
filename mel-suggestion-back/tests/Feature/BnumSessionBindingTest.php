<?php

namespace Tests\Feature;                                   // tests « Feature » : on passe par de vraies requêtes HTTP

use App\Http\Middleware\AuthenticateSuggestionUser;        // le middleware testé (E1)
use Tests\TestCase;                                        // classe de base des tests Laravel

/**
 * E1 — l'identité en session Laravel doit suivre la session Bnum (cookie roundcube_sessid).
 */
class BnumSessionBindingTest extends TestCase
{
    // Deux identifiants de session Bnum valides (forme acceptée par SID_PATTERN de E2)
    private const SID_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaa';     // session Bnum de l'agent A (modérateur)
    private const SID_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbb';     // session Bnum de l'agent B (simple agent)

    protected function setUp(): void
    {
        parent::setUp();                                   // démarre l'application Laravel de test

        config([
            'suggestion.use_roundcube_session' => true,      // mode intégré Bnum, comme en prod
            'moderator.moderator' => ['moderateur.a@example.org'], // A est modérateur, B ne l'est pas
        ]);

        // Sessions Bnum simulées : on ne touche ni redis ni memcache
        FakeBnumSession::$sessions = [
            self::SID_A => ['email' => 'Moderateur.A@example.org', 'firstname' => 'Agent', 'lastname' => 'A'],
            self::SID_B => ['email' => 'agent.b@example.org', 'firstname' => 'Agent', 'lastname' => 'B'],
        ];
        FakeBnumSession::$reads = 0;                       // compteur de lectures du Bnum remis à zéro

        // Laravel utilisera la version simulée du middleware à la place de la vraie
        $this->app->bind(AuthenticateSuggestionUser::class, FakeBnumSession::class);
    }

    // Appelle GET /api/user comme le ferait le navigateur, avec ou sans cookie Bnum
    private function getUser(?string $sid)
    {
        // null = pas de cookie (agent déconnecté du Bnum) ; sinon on envoie roundcube_sessid
        $this->unencryptedCookies = $sid === null ? [] : [AuthenticateSuggestionUser::COOKIE => $sid];

        return $this->get('/api/user');                    // la route protégée par le middleware
    }

    public function test_sans_cookie_bnum_la_requete_est_refusee(): void
    {
        $this->getUser(null)->assertStatus(401);           // pas de cookie : refus
    }

    public function test_une_session_bnum_vide_ou_expiree_est_refusee(): void
    {
        // Cookie bien formé, mais aucune session Bnum derrière (expirée) : refus
        $this->getUser('cccccccccccccccccccccccccc')->assertStatus(401);
    }

    public function test_l_identite_est_chargee_puis_reutilisee_pour_la_meme_session_bnum(): void
    {
        $this->getUser(self::SID_A)->assertOk()            // 1re requête : identité lue dans le Bnum
            ->assertJson(['email' => 'Moderateur.A@example.org', 'name' => 'Agent A', 'moderator' => true]);
        $this->getUser(self::SID_A)->assertOk();           // 2e requête, même cookie : identité en cache

        $this->assertSame(1, FakeBnumSession::$reads);     // le Bnum n'a été lu qu'une seule fois
    }

    public function test_un_jeton_csrf_existe_apres_chargement_de_l_identite(): void
    {
        $this->getUser(self::SID_A)->assertOk();           // chargement de l'identité (invalidate() a eu lieu)

        $this->assertNotEmpty(session()->token());         // C3 : un jeton CSRF existe quand même
    }

    public function test_changement_de_compte_bnum_dans_le_meme_navigateur(): void
    {
        $this->getUser(self::SID_A)->assertOk()->assertJson(['moderator' => true]); // A connecté, modérateur

        // A se déconnecte, B se connecte : même session Laravel, autre cookie Bnum
        $this->getUser(self::SID_B)->assertOk()
            ->assertJson(['email' => 'agent.b@example.org', 'moderator' => false]); // B est bien B, sans droits
    }

    public function test_apres_deconnexion_du_bnum_l_identite_n_est_plus_utilisable(): void
    {
        $this->getUser(self::SID_A)->assertOk();           // A connecté

        $this->getUser(null)->assertStatus(401);           // A se déconnecte : le cookie disparaît, refus
        $this->assertFalse(session()->has('suggestion_user')); // et l'identité a été effacée
    }

    public function test_les_routes_metier_sont_protegees_par_le_meme_controle(): void
    {
        $this->getUser(self::SID_A)->assertOk();           // A connecté
        $this->get('/api/text')->assertOk();               // une autre route protégée répond

        $this->unencryptedCookies = [];                    // A se déconnecte du Bnum
        $this->get('/api/text')->assertStatus(401);        // la même route refuse aussitôt
    }

    public function test_mode_externe_exige_seulement_une_identite_en_session(): void
    {
        config(['suggestion.use_roundcube_session' => false]); // mode OIDC

        $this->get('/api/user')->assertStatus(401);        // personne en session : refus
        $this->withSession(['suggestion_user' => json_encode(['email' => 'x@example.org'])])
            ->get('/api/user')->assertOk();                // identité posée par LoginController : accepté
    }
}

/**
 * Middleware dont seule la lecture du Bnum est simulée.
 */
class FakeBnumSession extends AuthenticateSuggestionUser
{
    /** @var array<string, array> sessions Bnum simulées, par identifiant */
    public static array $sessions = [];
    public static int $reads = 0;                          // nombre de lectures du Bnum

    protected function readBnumIdentity(string $sid): ?array
    {
        self::$reads++;                                    // on compte chaque lecture

        return self::$sessions[$sid] ?? null;              // identité de la session, ou null si inconnue
    }
}