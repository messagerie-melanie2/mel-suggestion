<?php

namespace Tests\Feature;                                   // tests « Feature » : l'application Laravel est démarrée

use App\Http\Middleware\AuthenticateSuggestionUser;        // le middleware testé (E2 + M1)
use Tests\TestCase;                                        // classe de base des tests Laravel

/**
 * E2 + M1 — lecture de la session Bnum dans memcache.
 * Le vrai code tourne (unserialize, session_decode) ; seul l'accès réseau à memcache est simulé.
 */
class BnumMemcacheSessionTest extends TestCase
{
    // Un identifiant de session Bnum valide (forme acceptée par SID_PATTERN)
    private const SID = 'aaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();                                   // démarre l'application Laravel de test

        FakeMemcacheSession::$store = [];                  // memcache simulé : vide au début de chaque test
        FakeMemcacheSession::$keysRead = [];               // aucune clé lue pour l'instant
        BnumEvilGadget::$woken = false;                    // la classe « piège » n'a pas encore été instanciée
    }

    // Ce que Roundcube écrit dans memcache pour une session (rcube_session_memcache::write)
    private function roundcubeValue(string $vars): string
    {
        return serialize(['changed' => time(), 'ip' => '127.0.0.1', 'vars' => $vars]);
    }

    // Appelle la vraie lecture memcache du middleware (readFromMemcache)
    private function read(): ?array
    {
        return (new FakeMemcacheSession())->callReadFromMemcache(self::SID);
    }

    public function test_une_session_roundcube_normale_donne_l_identite(): void
    {
        // Session Roundcube réaliste : les trois champs écrits par le plugin mel_suggestion_box
        FakeMemcacheSession::$store[self::SID] = $this->roundcubeValue(
            'email|s:17:"agent@example.org";firstname|s:5:"Agent";lastname|s:4:"Test";'
        );

        $this->assertSame(                                 // on récupère exactement ces trois champs
            ['email' => 'agent@example.org', 'firstname' => 'Agent', 'lastname' => 'Test'],
            $this->read()
        );
    }

    public function test_un_objet_au_premier_niveau_n_est_jamais_instancie(): void
    {
        // E2 : charge d'injection d'objet placée directement dans la valeur memcache
        FakeMemcacheSession::$store[self::SID] = serialize(new BnumEvilGadget());

        $this->assertNull($this->read());              // pas la forme attendue : refus
        $this->assertFalse(BnumEvilGadget::$woken);    // et l'objet n'a jamais été créé (allowed_classes)
    }

    public function test_une_valeur_qui_n_est_pas_une_session_roundcube_est_refusee(): void
    {
        FakeMemcacheSession::$store[self::SID] = serialize(['autre' => 'chose']); // tableau sans « vars »
        $this->assertNull($this->read());                                        // refus

        FakeMemcacheSession::$store[self::SID] = 'pas du tout sérialisé';         // valeur illisible
        $this->assertNull($this->read());                                        // refus, sans erreur 500 (@)
    }

    public function test_une_cle_absente_donne_null(): void
    {
        $this->assertNull($this->read());                  // rien dans memcache : pas d'identité
    }

    public function test_m1_prod_la_session_est_refermee_sans_ecriture(): void
    {
        FakeMemcacheSession::$store[self::SID] = $this->roundcubeValue('email|s:17:"agent@example.org";');
        $file = $this->sessionFile();                      // fichier de session PHP de cet identifiant
        @unlink($file);                                    // on part d'un état propre

        $identity = $this->read();                         // lecture prod : session_start + session_decode

        $this->assertSame('agent@example.org', $identity['email']); // la lecture a bien fonctionné
        $this->assertSame(PHP_SESSION_NONE, session_status());      // M1 : plus aucune session PHP ouverte
        $this->assertSame([], $_SESSION);                           // rien ne reste en mémoire
        // Le gestionnaire « files » crée un fichier vide à l'ouverture, mais rien n'y est écrit
        $this->assertTrue(!file_exists($file) || filesize($file) === 0);
    }

    public function test_m1_dev_read_and_close_ne_reecrit_pas_la_session_bnum(): void
    {
        if (env('ROUNDCUBE_SESSION_DRIVER') == 'memcached') {       // ce chemin n'existe qu'en dev
            $this->markTestSkipped('Chemin dev non utilisé avec ROUNDCUBE_SESSION_DRIVER=memcached');
        }
        // Session Bnum déjà présente, au format « php » (comme dans le redis du Bnum)
        $file = $this->sessionFile();
        $content = 'email|s:17:"agent@example.org";firstname|s:5:"Agent";lastname|s:4:"Test";';
        file_put_contents($file, $content);
        touch($file, 1000000000);                          // date de modification ancienne (2001), pour détecter toute écriture
        clearstatcache();

        $identity = (new FakeMemcacheSession())->callReadBnumIdentity(self::SID); // vrai chemin dev

        clearstatcache();
        $this->assertSame('agent@example.org', $identity['email']); // la lecture a bien fonctionné
        $this->assertSame($content, file_get_contents($file));      // contenu de la session Bnum intact
        $this->assertSame(1000000000, filemtime($file));            // M1 : fichier jamais réécrit (read_and_close)
        $this->assertSame(PHP_SESSION_NONE, session_status());      // session refermée aussitôt
    }

    // Chemin du fichier de session PHP pour SID (sessions en fichiers imposées par phpunit.xml)
    private function sessionFile(): string
    {
        return session_save_path() . '/sess_' . self::SID;
    }

    public function test_e2_un_cookie_qui_vise_une_cle_de_cache_roundcube_est_refuse(): void
    {
        config(['suggestion.use_roundcube_session' => true]); // mode intégré Bnum
        // Les clés de cache Roundcube ont la forme « userid:prefix:clé » : le « : » est refusé
        $this->unencryptedCookies = [AuthenticateSuggestionUser::COOKIE => '42:messages:aaaaaaaaaaaaaaaaaaaa'];
        $this->app->bind(AuthenticateSuggestionUser::class, FakeMemcacheSession::class); // memcache simulé

        $this->get('/api/user')->assertStatus(401);             // cookie refusé
        $this->assertSame([], FakeMemcacheSession::$keysRead);  // memcache n'a même pas été interrogé
    }
}

/**
 * Middleware dont seul l'accès réseau à memcache est remplacé.
 */
class FakeMemcacheSession extends AuthenticateSuggestionUser
{
    /** @var array<string, string> contenu simulé de memcache */
    public static array $store = [];
    /** @var string[] clés demandées à memcache */
    public static array $keysRead = [];

    // Remplace la lecture réseau : on note la clé et on renvoie la valeur simulée
    protected function memcacheGet(string $key)
    {
        self::$keysRead[] = $key;
        return self::$store[$key] ?? false;                // false = clé absente, comme le vrai memcache
    }

    // Rend la méthode protégée readFromMemcache() appelable depuis le test
    public function callReadFromMemcache(string $sid): ?array
    {
        return $this->readFromMemcache($sid);
    }

    // Rend la méthode protégée readBnumIdentity() appelable depuis le test
    public function callReadBnumIdentity(string $sid): ?array
    {
        return $this->readBnumIdentity($sid);
    }
}

/**
 * Classe « gadget » : si elle était instanciée par unserialize, __wakeup le signalerait.
 */
class BnumEvilGadget
{
    public static bool $woken = false;                     // passe à true si l'objet est recréé

    public function __wakeup()
    {
        self::$woken = true;                               // appelé automatiquement par unserialize
    }
}