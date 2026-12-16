<?php

namespace Tests\Feature;

// Collection de routes vide, pour repartir de zéro avant chaque rechargement
use Illuminate\Routing\RouteCollection;
// Façade Route, pour recharger routes/web.php avec le bon mode
use Illuminate\Support\Facades\Route;
// Classe de base des tests : démarre l'application
use Tests\TestCase;

/**
 * M4: routes web selon le mode intégré ou externe.
 *
 * Les routes sont déclarées au démarrage de l'application, donc changer la
 * config dans un test ne suffit pas : chaque test recharge routes/web.php
 * après avoir fixé suggestion.use_roundcube_session.
 */

class WebRoutesTest extends TestCase
{
    /**
     * Recharge uniquement routes/web.php dans le mode demandé.
     */
    // Méthode utilitaire partagée par tous les tests de la classe
    private function loadWebRoutes(bool $integrated): void
    {
        // Fixe le mode : true = intégré Bnum, false = externe OIDC
        config(['suggestion.use_roundcube_session' => $integrated]);
        // Vide toutes les routes déclarées au démarrage
        Route::setRoutes(new RouteCollection());
        // Recharge routes/web.php comme le fait RouteServiceProvider (middleware "web")
        Route::middleware('web')->group(base_path('routes/web.php'));
        // Recalcule les index de noms et d'actions de la collection
        Route::getRoutes()->refreshNameLookups();
    }

    /** M4 : /test-db n'existe plus en mode intégré. */
    // Test de la suppression de la route de debug (mode intégré)
    public function test_test_db_n_existe_plus_en_mode_integre(): void
    {
        // Mode intégré Bnum
        $this->loadWebRoutes(true);
        // La route de debug doit répondre 404
        $this->get('/test-db')->assertNotFound();
    }

    /** M4 : /test-db n'existe plus non plus en mode externe. */
    // Test de la suppression de la route de debug (mode externe)
    public function test_test_db_n_existe_plus_en_mode_externe(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // La route de debug doit répondre 404 là aussi
        $this->get('/test-db')->assertNotFound();
    }

    /** M4 : en mode intégré, la page de choix OIDC n'est pas joignable. */
    // Test de GET / en mode intégré
    public function test_page_de_choix_oidc_absente_en_mode_integre(): void
    {
        // Mode intégré Bnum
        $this->loadWebRoutes(true);
        // La page de choix du fournisseur doit répondre 404
        $this->get('/')->assertNotFound();
    }

    /** M4 : en mode intégré, la connexion OIDC n'est pas joignable. */
    // Test de GET /connexion/{connector} en mode intégré
    public function test_connexion_oidc_absente_en_mode_integre(): void
    {
        // Mode intégré Bnum
        $this->loadWebRoutes(true);
        // Aucun fournisseur ne doit être joignable, même un fournisseur connu
        $this->get('/connexion/google')->assertNotFound();
    }

    /** M4 : en mode externe, les deux routes OIDC sont bien déclarées. */
    // Test de non-régression du mode externe
    public function test_routes_oidc_declarees_en_mode_externe(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // La route nommée "connection" (GET /) existe
        $this->assertTrue(Route::has('connection'));
        // La route nommée "connection.external" (GET /connexion/{connector}) existe
        $this->assertTrue(Route::has('connection.external'));
    }

    /** M4 : un fournisseur inconnu donne 404 et non plus une erreur 500. */
    // Test de la liste blanche sur un nom inventé
    public function test_fournisseur_inconnu_renvoie_404(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // Liste blanche limitée à Google
        config(['suggestion.list_operators_openidconnect' => 'google']);
        // Un nom qui n'est pas dans la liste blanche est refusé
        $this->get('/connexion/inconnu')->assertNotFound();
    }

    /** M4 : une clé technique de config/external_connector.php n'est pas un fournisseur. */
    // Test de la liste blanche sur "external_proxy" (provoquait une erreur 500 avant le correctif)
    public function test_cle_technique_refusee_meme_si_listee(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // On met volontairement la clé technique dans la liste blanche
        config(['suggestion.list_operators_openidconnect' => 'google,external_proxy']);
        // Elle est quand même refusée, car sa config n'est pas un bloc de fournisseur
        $this->get('/connexion/external_proxy')->assertNotFound();
    }

    /** M4 : un fournisseur qui existe mais n'est pas dans la liste blanche est refusé. */
    // Test de la liste blanche sur un fournisseur configuré mais non autorisé
    public function test_fournisseur_hors_liste_blanche_refuse(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // Seul Google est autorisé
        config(['suggestion.list_operators_openidconnect' => 'google']);
        // Microsoft est configuré (identifiants factices) mais absent de la liste blanche
        config(['external_connector.microsoft.client_id' => 'id-test', 'external_connector.microsoft.client_secret' => 'secret-test']);
        // Il doit être refusé
        $this->get('/connexion/microsoft')->assertNotFound();
    }

    /** M4 : un fournisseur autorisé mais sans identifiants est refusé. */
    // Test du contrôle des identifiants vides
    public function test_fournisseur_sans_identifiants_refuse(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // Google est autorisé…
        config(['suggestion.list_operators_openidconnect' => 'google']);
        // … mais sans identifiant ni secret
        config(['external_connector.google.client_id' => '', 'external_connector.google.client_secret' => '']);
        // La connexion doit répondre 404 au lieu de partir vers Google
        $this->get('/connexion/google')->assertNotFound();
    }

    /** M4 : la page de choix n'affiche que les fournisseurs de la liste blanche. */
    // Test de index() avec allowedOperators()
    public function test_page_de_choix_n_affiche_que_la_liste_blanche(): void
    {
        // Mode externe OIDC
        $this->loadWebRoutes(false);
        // Liste avec un fournisseur valide, une clé technique et un nom inventé
        config(['suggestion.list_operators_openidconnect' => 'google, external_proxy ,inconnu']);
        // Appel de la page de choix
        $response = $this->get('/');
        // La page s'affiche
        $response->assertOk();
        // Le lien vers Google est présent
        $response->assertSee('connexion/google', false);
        // La clé technique n'est pas proposée
        $response->assertDontSee('connexion/external_proxy', false);
        // Le nom inventé n'est pas proposé
        $response->assertDontSee('connexion/inconnu', false);
    }
}
