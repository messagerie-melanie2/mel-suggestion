<?php

namespace Tests\Feature;

// Collection de routes vide, pour recharger routes/web.php en mode externe
use Illuminate\Routing\RouteCollection;
// Façade Log, remplacée par un espion pour ne rien écrire et contrôler le contenu des logs
use Illuminate\Support\Facades\Log;
// Façade Route
use Illuminate\Support\Facades\Route;
// Bibliothèque de doublures de test (déjà en require-dev)
use Mockery;
// Classe de base des tests
use Tests\TestCase;

/**
 * M4 (audit sécurité) : droits de modération en mode externe OIDC.
 *
 * LoginController fait "new OpenIDConnectClient(...)" : pour le remplacer,
 * on utilise une doublure Mockery "overload". Elle doit être créée avant le
 * premier chargement de la classe, d'où l'exécution de chaque test dans un
 * processus PHP séparé.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
// Déclaration de la classe de test
class OidcModeratorTest extends TestCase
{
    /**
     * Prépare le mode externe, un fournisseur Google factice et un faux client OIDC.
     *
     * @param array $claims Réponses du faux fournisseur (claim => valeur)
     */
    // Méthode utilitaire appelée au début de chaque test
    private function fakeProvider(array $claims): void
    {
        // Mode externe OIDC
        config(['suggestion.use_roundcube_session' => false]);
        // Liste blanche : Google uniquement
        config(['suggestion.list_operators_openidconnect' => 'google']);
        // Fournisseur Google avec des identifiants factices et les champs email et name
        config(['external_connector.google' => [
            // URL factice : aucun appel réseau n'est fait grâce à la doublure
            'client_url' => 'https://idp.example.org/',
            // Identifiant client factice
            'client_id' => 'id-test',
            // Secret client factice
            'client_secret' => 'secret-test',
            // Champs lus chez le fournisseur
            'client_fields' => ['email', 'name'],
        ]]);
        // Pas de proxy sortant
        config(['external_connector.external_proxy' => null]);
        // Un seul modérateur, en majuscules pour vérifier la comparaison insensible à la casse
        config(['moderator.moderator' => ['Moderateur@Example.org']]);
        // Adresse de retour après connexion
        config(['app.url' => 'https://bnum.test/suggestions']);
        // Les logs ne sont pas écrits : un espion enregistre les appels pour les vérifier ensuite
        Log::spy();

        // Vide les routes déclarées au démarrage (mode intégré éventuel)
        Route::setRoutes(new RouteCollection());
        // Recharge routes/web.php en mode externe
        Route::middleware('web')->group(base_path('routes/web.php'));
        // Recalcule les index de la collection de routes
        Route::getRoutes()->refreshNameLookups();

        // Remplace toutes les instances de OpenIDConnectClient créées par "new"
        $oidc = Mockery::mock('overload:Jumbojett\OpenIDConnectClient');
        // addScope est appelé une fois, sans effet
        $oidc->shouldReceive('addScope')->andReturnNull();
        // setCertPath est appelé une fois, sans effet
        $oidc->shouldReceive('setCertPath')->andReturnNull();
        // setHttpProxy ne doit jamais être appelé (pas de proxy configuré)
        $oidc->shouldReceive('setHttpProxy')->never();
        // authenticate simule une authentification réussie, sans redirection
        $oidc->shouldReceive('authenticate')->andReturnTrue();
        // requestUserInfo renvoie la valeur du claim demandé, ou null s'il est absent
        $oidc->shouldReceive('requestUserInfo')->andReturnUsing(function ($claim) use ($claims) {
            // Valeur du claim si le faux fournisseur la connaît, sinon null
            return $claims[$claim] ?? null;
        });
    }

    /**
     * Lance la connexion Google et renvoie l'utilisateur mis en session.
     */
    // Méthode utilitaire : appel de la route et lecture de la session
    private function connect(): object
    {
        // Appel de la route de connexion
        $response = $this->get('/connexion/google');
        // Après connexion, retour vers l'application
        $response->assertRedirect('https://bnum.test/suggestions');
        // Utilisateur enregistré en session par le contrôleur
        return session('suggestion_user');

    }

    /** Email vérifié et présent dans MODERATOR : modérateur. */
    // Cas nominal
    public function test_email_verifie_et_liste_donne_les_droits(): void
    {
        // Le fournisseur renvoie un email de modérateur, vérifié (booléen)
        $this->fakeProvider(['sub' => '1', 'email' => 'moderateur@example.org', 'email_verified' => true, 'name' => 'Modo']);
        // Connexion
        $user = $this->connect();
        // L'utilisateur est modérateur
        $this->assertTrue($user->moderator);
        // L'origine enregistrée est le fournisseur validé
        $this->assertSame('google', $user->origin);
        // M5 : la connexion est journalisée avec le nom et le fournisseur, sans l'email
        Log::shouldHaveReceived('info')->once()->withArgs(function ($message, $context) {
            // Le contexte du log ne contient que name et origin
            return array_keys($context) === ['name', 'origin'];
        });
    }

    /** Certains fournisseurs renvoient email_verified sous forme de chaîne "true". */
    // Variante chaîne de caractères
    public function test_email_verified_en_chaine_est_accepte(): void
    {
        // Même cas, avec "true" en chaîne
        $this->fakeProvider(['sub' => '1', 'email' => 'moderateur@example.org', 'email_verified' => 'true', 'name' => 'Modo']);
        // L'utilisateur est modérateur
        $this->assertTrue($this->connect()->moderator);
    }

    /** Email de modérateur NON vérifié : pas de droits (attaque sur les revendications non vérifiées). */
    // Cas d'attaque décrit dans l'audit
    public function test_email_non_verifie_ne_donne_pas_les_droits(): void
    {
        // Le fournisseur renvoie l'email d'un modérateur, mais ne le garantit pas
        $this->fakeProvider(['sub' => '2', 'email' => 'moderateur@example.org', 'email_verified' => false, 'name' => 'Imposteur']);
        // L'utilisateur n'est pas modérateur
        $this->assertFalse($this->connect()->moderator);
    }

    /** Claim email_verified absent (cas courant chez Microsoft) : pas de droits. */
    // Cas du fournisseur qui n'envoie pas email_verified
    public function test_email_verified_absent_ne_donne_pas_les_droits(): void
    {
        // Pas de claim email_verified dans la réponse
        $this->fakeProvider(['sub' => '3', 'email' => 'moderateur@example.org', 'name' => 'Modo']);
        // L'utilisateur n'est pas modérateur
        $this->assertFalse($this->connect()->moderator);
    }

    /** unique_name à la place d'email : jamais de droits, même s'il correspond à un modérateur. */
    // Cas Microsoft sans claim email
    public function test_unique_name_ne_donne_jamais_les_droits(): void
    {
        // Pas d'email, mais un unique_name égal à l'adresse d'un modérateur
        $this->fakeProvider(['sub' => '4', 'unique_name' => 'moderateur@example.org', 'name' => 'Modo']);
        // Connexion
        $user = $this->connect();
        // L'adresse affichée est bien unique_name
        $this->assertSame('moderateur@example.org', $user->email);
        // Mais l'utilisateur n'est pas modérateur
        $this->assertFalse($user->moderator);
    }

    /** Email vérifié mais absent de MODERATOR : agent ordinaire. */
    // Cas d'un agent normal
    public function test_email_verifie_hors_liste_ne_donne_pas_les_droits(): void
    {
        // Email vérifié qui n'est pas dans la liste des modérateurs
        $this->fakeProvider(['sub' => '5', 'email' => 'agent@example.org', 'email_verified' => true, 'name' => 'Agent']);
        // L'utilisateur n'est pas modérateur
        $this->assertFalse($this->connect()->moderator);
    }
}
