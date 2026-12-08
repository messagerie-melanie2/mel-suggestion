<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * E1 — Lie l'identité stockée dans la session Laravel à la session Bnum.
 * Remplace DetectAuthContext et CheckUserAuthenticated.
 */
class AuthenticateSuggestionUser
{
    // Nom du cookie de session posé par le Bnum (Roundcube)
    public const COOKIE = 'roundcube_sessid';

    // Clé de session Laravel qui contient l'agent connecté 
    private const SESSION_USER = 'suggestion_user';
    
    // Nouvelle clé : empreinte de la session Bnum qui a produit l'identité ci-dessus
    private const SESSION_FINGERPRINT = 'rc_fingerprint';
    // E2 : forme d'un identifiant de session PHP (lettres, chiffres, « , » et « - », 22 à 256 caractères)
    private const SID_PATTERN = '/^[A-Za-z0-9,-]{22,256}$/';
    
    // E2 : préfixe de la clé memcache où le plugin mel_suggestion_box publie l'identité en JSON 
    public const IDENTITY_PREFIX = 'suggestion_identity:';
    
    public function handle(Request $request, Closure $next)
    {
        // Mode externe (OIDC) : l'identité est posée par LoginController, pas par le Bnum
        if (!config('suggestion.use_roundcube_session')) {
            // On garde l'ancien contrôle de CheckUserAuthenticated : présence de l'identité
            return session()->has(self::SESSION_USER)
            ? $next($request)            // identité présente : on laisse passer
            : $this->unauthorized();     // sinon : 401
        }
            
         // Lecture du cookie Bnum 
        $sid = (string) $request->cookie(self::COOKIE, '');
            
        // E1 + E2 : pas de cookie (agent déconnecté) ou cookie qui n'a pas la forme d'un
        // identifiant de session (valeur forgée) : on oublie l'identité et on refuse
        if (!preg_match(self::SID_PATTERN, $sid)) {   // une chaîne vide échoue aussi : le cas E1 reste couvert
            return $this->unauthorized();
        }
            
        // Empreinte du cookie : on ne stocke jamais l'identifiant de session Bnum en clair
        $fingerprint = hash('sha256', $sid);
            
        // Cœur de E1 : l'identité en cache n'est réutilisée que si elle vient de CETTE session Bnum
        if (
            session()->has(self::SESSION_USER)                                        // une identité est en cache
            && hash_equals((string) session(self::SESSION_FINGERPRINT), $fingerprint) // et elle vient du même cookie
            ) {
                return $next($request);  // même session Bnum : pas besoin de relire
        }
                    
        // Sinon (première visite, autre agent, reconnexion) : on relit l'identité dans le Bnum
        $identity = $this->readBnumIdentity($sid);
                    
        // Session Bnum vide ou expirée : pas d'email, donc pas d'identité
        if (empty($identity['email'])) {
             return $this->unauthorized();
        }
                        
        // Nouvelle identité : on vide la session Laravel et on change son identifiant
        session()->invalidate();
        // invalidate() efface aussi le jeton CSRF (C3) sans en recréer : on en génère un neuf
        session()->regenerateToken();

        // On mémorise de quelle session Bnum vient l'identité...
        session()->put(self::SESSION_FINGERPRINT, $fingerprint);

        // ...et l'identité elle-même, au même format qu'avant (objet User)
        session()->put(self::SESSION_USER, $this->makeUser($identity));

        // Journal sans donnée personnelle
        Log::info('Identité Bnum chargée dans la session suggestions');

        // La requête continue vers le contrôleur
        return $next($request);
    }

    /**
     * Lit email, prénom et nom dans la session du Bnum, sans jamais la réécrire (M1).
     * « protected » pour pouvoir la remplacer dans les tests.
     */
    protected function readBnumIdentity(string $sid): ?array
    {
        // Prod : la session Bnum est dans memcache
        if (env('ROUNDCUBE_SESSION_DRIVER') == 'memcached') {
            return $this->readFromMemcache($sid);
        }

        // Dev : la session Bnum est lue par le gestionnaire de session PHP (redis du Bnum)
        session_id($sid);                               // on vise la session qui porte l'identifiant du Bnum
        session_start(['read_and_close' => true]);      // M1 : lecture seule, la session est refermée aussitôt,
                                                        // PHP ne la réécrira donc pas en fin de requête
        $identity = $this->extractIdentity($_SESSION);  // on ne garde que les trois champs utiles
        $_SESSION = [];                                 // on ne laisse pas traîner la session du Bnum en mémoire

        return $identity;
    }

    /**
     * Prod : lit la session Bnum dans memcache (E2 + M1).
     */
    protected function readFromMemcache(string $sid): ?array
    {
        $raw = $this->memcacheGet($sid);                              // valeur brute stockée par le Bnum
        $vars = is_string($raw)                                       // memcache renvoie false si la clé n'existe pas
            ? @unserialize($raw, ['allowed_classes' => false])        // E2 : aucun objet PHP ne peut être créé
                                                                      // (@ : une valeur illisible donne false, pas une erreur 500)
            : false;
        if (!is_array($vars) || !is_string($vars['vars'] ?? null)) {  // forme attendue : ['vars' => '…', …]
            return null;                                              // autre chose : pas d'identité -> 401
        }

        session_id($sid);                                             // session_decode() exige une session active :
        session_start();                                              // on en ouvre une, sans lecture utile
        $decoded = session_decode($vars['vars']);                     // remplit $_SESSION avec la session Bnum
        $identity = $decoded ? $this->extractIdentity($_SESSION) : null; // échec de décodage : pas d'identité
        session_abort();                                              // M1 : on ferme SANS écrire (rien n'est réécrit)
        $_SESSION = [];                                               // on vide la copie en mémoire

        return $identity;
    }

    /**
     * Lecture brute d'une clé memcache (« protected » pour pouvoir la simuler dans les tests).
     *
     * @return string|false
     */
    protected function memcacheGet(string $key)
    {
        $m = new \Memcache();                                              // client memcache
        foreach (explode(',', (string) env('MEMCACHED_HOSTS')) as $host) { // un ou plusieurs serveurs
            [$host, $port] = array_pad(explode(':', $host), 2, null);      // "hote:port" -> hote, port
            $m->addServer($host, $port ?: 11211);                          // port par défaut 11211
        }
        return $m->get($key);                                              // false si la clé n'existe pas
    }

    /**
     * Ne garde que les trois champs utiles, et seulement s'ils sont des chaînes.
     */
    private function extractIdentity(array $session): array
    {
        return [
            'email' => is_string($session['email'] ?? null) ? $session['email'] : null,             // email Bnum
            'firstname' => is_string($session['firstname'] ?? null) ? $session['firstname'] : null, // prénom
            'lastname' => is_string($session['lastname'] ?? null) ? $session['lastname'] : null,    // nom
        ];
    }

    /**
     * Construit l'utilisateur stocké en session (mêmes champs qu'avant).
     */
    private function makeUser(array $identity): User
    {
        // Liste des modérateurs en minuscules pour une comparaison insensible à la casse
        $moderators = array_map('strtolower', (array) config('moderator.moderator'));

        return new User([
            'origin' => 'mel',                                                                     // agent venu du Bnum
            'name' => trim(($identity['firstname'] ?? '') . ' ' . ($identity['lastname'] ?? '')),  // "Prénom Nom"
            'email' => $identity['email'],                                                         // email Bnum
            'moderator' => in_array(strtolower($identity['email']), $moderators, true),           // droits de modération
            'anonymised' => Config::get('app.suggestion_anonymize'),                               // mode anonyme
        ]);
    }

    /**
     * Refus : on efface toute identité en cache avant de répondre 401.
     */
    private function unauthorized()
    {
        session()->forget([self::SESSION_USER, self::SESSION_FINGERPRINT]); // plus aucune identité réutilisable
        return response('Unauthorized', 401);                               // même réponse qu'avant
    }
}