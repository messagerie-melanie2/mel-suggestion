<?php

// Espace de noms des tests unitaires (sans démarrer Laravel)
namespace Tests\Unit;

// Classe de base PHPUnit
use PHPUnit\Framework\TestCase;

/**
 * E3, F2 et M4 (audit sécurité) : contenu des fichiers commités.
 *
 * Ces tests lisent les fichiers du dépôt ; ils empêchent qu'un secret,
 * une IP interne ou une adresse nominative y revienne par erreur.
 */
// Déclaration de la classe de test
class ConfigHygieneTest extends TestCase
{
    /**
     * Chemin absolu d'un fichier, relatif à la racine de mel-suggestion-back/.
     */
    // Méthode utilitaire : tests/Unit → deux niveaux au-dessus
    private function path(string $relative): string
    {
        // Racine du back + chemin demandé
        return dirname(__DIR__, 2) . '/' . $relative;
    }

    /**
     * Lit .env.example et renvoie ses variables (clé => valeur), commentaires ignorés.
     */
    // Méthode utilitaire : petit lecteur de .env
    private function envExample(): array
    {
        // Tableau résultat
        $vars = [];
        // Parcourt chaque ligne du fichier, sans les retours à la ligne
        foreach (file($this->path('.env.example'), FILE_IGNORE_NEW_LINES) as $line) {
            // Ne garde que les lignes de la forme CLE=valeur (ignore les commentaires et les lignes vides)
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m)) {
                // Mémorise la valeur, sans les guillemets éventuels
                $vars[$m[1]] = trim($m[2], "\"'");
            }
        }
        // Renvoie les variables lues
        return $vars;
    }

    /** E3 : aucune APP_KEY dans le fichier d'exemple commité. */
    // Test de la clé applicative
    public function test_env_example_ne_contient_pas_d_app_key(): void
    {
        // Variables de .env.example
        $vars = $this->envExample();
        // La variable existe (sinon on ne saurait pas qu'il faut la renseigner)
        $this->assertArrayHasKey('APP_KEY', $vars);
        // Mais elle est vide
        $this->assertSame('', $vars['APP_KEY'], 'E3 : ne jamais commiter d\'APP_KEY dans .env.example');
    }

    /** M4 : le fichier d'exemple ne doit pas activer le debug par défaut. */
    // Test de APP_DEBUG
    public function test_env_example_debug_desactive(): void
    {
        // APP_DEBUG doit valoir false
        $this->assertSame('false', $this->envExample()['APP_DEBUG']);
    }

    /** F2 : aucune liste de modérateurs nominative ni de serveurs memcache dans le fichier d'exemple. */
    // Test des variables à injecter au déploiement
    public function test_env_example_moderateurs_et_memcache_vides(): void
    {
        // Variables de .env.example
        $vars = $this->envExample();
        // Liste des modérateurs vide
        $this->assertSame('', $vars['MODERATOR'] ?? null, 'F2 : MODERATOR doit rester vide dans le dépôt');
        // Serveurs memcache des sessions du Bnum : variable présente et vide
        $this->assertSame('', $vars['MEMCACHED_HOSTS'] ?? null, 'F2 : MEMCACHED_HOSTS doit exister et rester vide dans le dépôt');
    }

    /** F2 : aucune adresse IP privée (10.x, 172.16-31.x, 192.168.x) dans le fichier d'exemple. */
    // Test des IP internes
    public function test_env_example_sans_ip_interne(): void
    {
        // Contenu brut du fichier
        $content = file_get_contents($this->path('.env.example'));
        // Expression des plages d'adresses privées
        $private = '/\b(10\.\d{1,3}|172\.(1[6-9]|2\d|3[01])|192\.168)\.\d{1,3}\.\d{1,3}\b/';
        // Aucune correspondance attendue
        $this->assertDoesNotMatchRegularExpression($private, $content, 'F2 : IP interne trouvée dans .env.example');
    }

    /** F2 : aucune adresse email réelle dans le fichier d'exemple (seuls les exemples en mail.com sont tolérés). */
    // Test des adresses nominatives
    public function test_env_example_sans_email_nominatif(): void
    {
        // Contenu brut du fichier
        $content = file_get_contents($this->path('.env.example'));
        // Toutes les adresses email présentes
        preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $content, $m);
        // On retire les adresses d'exemple du commentaire (moderator1@mail.com…)
        $real = array_filter($m[0], function ($email) {
            // Garde uniquement ce qui n'est pas sur le domaine d'exemple
            return !preg_match('/@(mail\.com|example\.(org|com))$/i', $email);
        });
        // Il ne doit rester aucune adresse
        $this->assertSame([], array_values($real), 'F2 : adresse email nominative trouvée dans .env.example');
    }

    /** F2 : la documentation interne OIDC n'est plus servie par Apache. */
    // Test de l'emplacement de ConfigOpenIDConnect.md
    public function test_doc_oidc_hors_de_public(): void
    {
        // Le fichier n'est plus dans public/ (seule racine publiée)
        $this->assertFileDoesNotExist($this->path('public/ConfigOpenIDConnect.md'));
        // Il est conservé dans docs/
        $this->assertFileExists($this->path('docs/ConfigOpenIDConnect.md'));
    }

    /** F2 : public/ ne contient que les fichiers nécessaires au service. */
    // Test de non-régression sur le contenu de public/ (fichiers suivis par git)
    public function test_public_ne_contient_pas_de_documentation(): void
    {
        // Fichiers Markdown présents dans public/
        $markdown = glob($this->path('public/*.md'));
        // Aucun n'est attendu
        $this->assertSame([], $markdown, 'F2 : documentation trouvée dans public/');
    }

    /** M4 : facade/ignition (outil de debug) n'est installé qu'en dev. */
    // Test de composer.json
    public function test_ignition_uniquement_en_dev(): void
    {
        // Lecture et décodage de composer.json
        $composer = json_decode(file_get_contents($this->path('composer.json')), true);
        // Absent des dépendances de production
        $this->assertArrayNotHasKey('facade/ignition', $composer['require']);
        // Présent dans les dépendances de développement
        $this->assertArrayHasKey('facade/ignition', $composer['require-dev']);
    }

    /** M4 : la route de debug /test-db n'est plus déclarée dans le code (les commentaires sont ignorés). */
    // Test statique de routes/web.php
    public function test_route_test_db_supprimee(): void
    {
        // Découpe routes/web.php en jetons PHP (le code, les chaînes, les commentaires…)
        $tokens = token_get_all(file_get_contents($this->path('routes/web.php')));
        // Chaînes de caractères présentes dans le code exécutable
        $strings = [];
        // Parcourt tous les jetons
        foreach ($tokens as $token) {
            // Les jetons simples (; { } …) sont des chaînes PHP brutes : on les ignore
            if (!is_array($token)) {
                // Passe au jeton suivant
                continue;
            }
            // Ne garde que les chaînes littérales ('…' ou "…"), jamais le contenu des commentaires
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                // Mémorise la chaîne sans ses guillemets
                $strings[] = trim($token[1], "'\"");
            }
        }
        // Aucune chaîne "/test-db" dans le code : la route n'est plus déclarée, même si l'ancien code reste en commentaire
        $this->assertNotContains('/test-db', $strings, 'M4 : la route /test-db est encore déclarée dans routes/web.php');
    }
}