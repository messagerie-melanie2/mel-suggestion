<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Jumbojett\OpenIDConnectClient;
use Illuminate\Support\Facades\Config;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Class LoginController
 *
 * @package App\Http\Controllers
 */
class LoginController extends Controller
{
  /**
   * Display the login form.
   *
   * @return \Illuminate\Contracts\View\View
   */
  public function index()
  {
    // M4 : on n'affiche que les fournisseurs de la liste blanche 
    $operators = $this->allowedOperators();
    // Rendu de la vue list_operators avec la liste des fournisseurs
    return view('list_operators')->with('operators', $operators);
  }

  /**
   * Disconnect the user and clear session data.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function disconnect(Request $request)
  {
    // Retire l'identité de la session Laravel
    session()->forget('suggestion_user');

    // Réponse JSON attendue par le front
    return response()->json("Disconnected");
  }

  /**
   * Handle external authentication with OpenID Connect.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\RedirectResponse
   */
  public function externalConnection(Request $request, Session $session)
  {
    // Nom du fournisseur demandé dans l'URL, forcé en chaîne
    $name = (string) $request->route('connector');
    // M4 : fournisseur hors liste blanche (inconnu, ou clé technique comme "external_proxy") → 404 au lieu d'une erreur 500
    abort_unless(in_array($name, $this->allowedOperators(), true), 404);
    // Configuration du fournisseur (URL, client_id, client_secret, champs) lue dans config/external_connector.php
    $connector = config('external_connector.' . $name);
    // M4 : fournisseur listé mais sans identifiants configurés → 404 plutôt qu'une erreur de la bibliothèque OIDC
    abort_if(empty($connector['client_id']) || empty($connector['client_secret']), 404);
    // Emails des modérateurs, en minuscules pour une comparaison insensible à la casse
    $moderator = array_map('strtolower', array_map('trim', config('moderator.moderator')));

    // Création du client OIDC avec l'URL et les identifiants du fournisseur
    $oidc = new OpenIDConnectClient(
      // URL de l'émetteur (ex. https://accounts.google.com/)
      $connector['client_url'],
      // Identifiant client de l'application chez le fournisseur
      $connector['client_id'],
      // Secret client de l'application chez le fournisseur
      $connector['client_secret']
    );

    // Demande les informations email et profil (nom) au fournisseur
    $oidc->addScope(['email', 'profile']);
    // Autorités de certification utilisées pour vérifier le TLS du fournisseur
    $oidc->setCertPath(__DIR__ . '/cacert.pem');
    // Si un proxy sortant est configuré (EXTERNAL_PROXY)…
    if (config('external_connector.external_proxy')) {
      // le client OIDC passe par ce proxy
      $oidc->setHttpProxy(config('external_connector.external_proxy'));
    }

    // Redirige vers le fournisseur, puis traite le retour (échange du code contre les jetons)
    $oidc->authenticate();

    // Création de l'utilisateur stocké en session
    $user = new User([
      // Fournisseur utilisé, déjà validé par la liste blanche
      'origin' => $name,
      // Identifiant stable de l'utilisateur chez le fournisseur
      'sub' => $oidc->requestUserInfo('sub'),
      // Anonymisation des suggestions activée ou non (SUGGESTION_ANONYMIZE)
      'anonymised' => Config::get('app.suggestion_anonymize'),
      // M4 : personne n'est modérateur par défaut ; le droit n'est donné que sur un email vérifié (plus bas)
      'moderator' => false,
    ]);

    // Parcourt les champs demandés pour ce fournisseur (ex. GOOGLE_FIELDS=email,name)
    foreach ($connector['client_fields'] as $field) {
      // Cas particulier du champ email, qui décide aussi des droits de modération
      if ($field === "email") {
        // Le fournisseur n'a pas renvoyé de claim "email"…
        if ($oidc->requestUserInfo($field) === null) {
          // … mais il a renvoyé unique_name (cas de certains comptes Microsoft)
          if ($oidc->requestUserInfo('unique_name') !== null) {
            // On garde unique_name comme adresse affichée
            $user->$field = $oidc->requestUserInfo('unique_name');
            // M4 : unique_name n'est pas une adresse vérifiée, elle ne donne jamais les droits de modération
            $user->moderator = false;
            // Passe au champ suivant
            continue;
          }
        } else {
          // Adresse renvoyée par le fournisseur
          $email = $oidc->requestUserInfo('email');
          // On la stocke dans l'utilisateur
          $user->$field = $email;
          // M4 : le fournisseur garantit-il que cette adresse appartient à l'utilisateur ? (booléen ou "true" selon le fournisseur)
          $verified = in_array($oidc->requestUserInfo('email_verified'), [true, 'true'], true);
          // M4 : modérateur seulement si l'adresse est vérifiée ET figure dans MODERATOR
          $user->moderator = $verified && in_array(strtolower($email), $moderator, true);
        }
      } else {
        // Copie simple de la valeur renvoyée par le fournisseur
        $user->$field = $oidc->requestUserInfo($field);
      }
    }

    // Enregistre l'utilisateur dans la session Laravel
    session()->put('suggestion_user', $user);
    // Journalise la connexion avec le nom seulement (pas d'email, cf. M5)
    Log::info('Connexion OIDC d\'un utilisateur : ', [
      // Nom affiché de l'utilisateur
      'name' => $user->name,
      // Fournisseur utilisé
      'origin' => $name,
    ]);

    // Retour vers l'application
    return Redirect::to(config('app.url'));
  // Fin de externalConnection()
  }

  // M4 : liste blanche des fournisseurs, partagée par index() et externalConnection()
  private function allowedOperators(): array
  {
    // Découpe LIST_OPERATORS_OPENIDCONNECT sur les virgules (chaîne vide si elle n'est pas renseignée)
    $list = explode(',', (string) config('suggestion.list_operators_openidconnect'));
    // Enlève les espaces autour de chaque nom
    $list = array_map('trim', $list);
    // Ne garde que les fournisseurs qui ont un bloc de configuration dans config/external_connector.php
    $list = array_filter($list, function ($name) {
      // Le nom doit être non vide, et sa configuration doit être un tableau (exclut "external_proxy", "external_connector"…)
      return $name !== '' && is_array(config('external_connector.' . $name));
    });
    // Réindexe le tableau (0, 1, 2…) pour la vue
    return array_values($list);
  }
}
