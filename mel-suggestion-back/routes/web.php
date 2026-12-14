<?php

use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Route::group(['middleware' => ['web']], function () {
//   Route::get('/', [LoginController::class, 'index'])->name('connection');
//   Route::get('/connexion/{connector}', [LoginController::class, 'externalConnection'])->name('connection.external');
// });

// Route::get('/test-db', function () {
//   try {
//       \DB::connection()->getPdo();
//       return 'La connexion à la base de données fonctionne.';
//   } catch (\Exception $e) {
//       return 'La connexion à la base de données ne fonctionne pas : ' . $e->getMessage();
//   }
// });

// Mode intégré Bnum ? Alors on ne déclare aucune route web (toutes les URL ci-dessous répondront 404)
if (!config('suggestion.use_roundcube_session')) {
  // Groupe de routes avec le middleware "web" (session, cookies chiffrés, CSRF)
  Route::group(['middleware' => ['web']], function () {
    // GET / : page qui liste les fournisseurs OIDC (Google, Microsoft…) entre lesquels choisir
    Route::get('/', [LoginController::class, 'index'])->name('connection');
    // GET /connexion/{connector} : redirection vers le fournisseur choisi ({connector} est vérifié dans le contrôleur)
    Route::get('/connexion/{connector}', [LoginController::class, 'externalConnection'])->name('connection.external');
  // Fin du groupe "web"
  });
// Fin du test sur le mode intégré
}