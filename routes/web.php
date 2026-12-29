<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\MissionController;
use App\Http\Controllers\Admin\MissionNotificationController;
use App\Http\Controllers\Reception\ReceptionController; 
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\Reception\VehiculeParcController;
use App\Http\Controllers\Administrative\DossierController;
use App\Http\Controllers\Mecanicien\MecanicienController;
use App\Http\Controllers\Administrative\StockController;
use App\Http\Controllers\ChargeClientController; 
use App\Http\Controllers\Administrative\FactureController;
use App\Http\Controllers\EspaceClientController;
use App\Http\Controllers\Chauffeur\ChauffeurController;
use App\Http\Controllers\Admin\SecretariatController;
use App\Http\Controllers\SecretaireController;
use App\Http\Controllers\SecretariatChatController;
use App\Http\Controllers\SuperAdmin\SupervisionController;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Http\Controllers\SuperAdmin\ErreurController;
use App\Http\Controllers\SuperAdmin\PasswordRecoveryController;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/espace-client', [EspaceClientController::class, 'index'])->name('espace-client.index');
Route::get('/espace-client/tableau-de-bord', [EspaceClientController::class, 'dashboard'])->name('espace-client.dashboard');
Route::post('/espace-client/inscription', [EspaceClientController::class, 'register'])->middleware('throttle:3,1')->name('espace-client.register');
Route::post('/espace-client/connexion', [EspaceClientController::class, 'login'])->middleware('throttle:5,1')->name('espace-client.login');
Route::post('/espace-client/mot-de-passe-oublie', [EspaceClientController::class, 'requestPasswordRecovery'])->middleware('throttle:3,1')->name('espace-client.password-recovery.store');
Route::post('/espace-client/deconnexion', [EspaceClientController::class, 'logout'])->name('espace-client.logout');
Route::get('/espace-client/api/me', [EspaceClientController::class, 'me'])->name('espace-client.me');
Route::get('/espace-client/api/notifications', [EspaceClientController::class, 'notificationsPortail'])->name('espace-client.notifications');
Route::patch('/espace-client/api/notifications/{annonce}/read', [EspaceClientController::class, 'marquerAnnonceLue'])->name('espace-client.notifications.read');
Route::get('/espace-client/api/messages', [EspaceClientController::class, 'portalMessages'])->name('espace-client.messages.index');
Route::post('/espace-client/api/messages', [EspaceClientController::class, 'sendPortalMessage'])->middleware('throttle:30,1')->name('espace-client.messages.store');
Route::patch('/espace-client/api/mot-de-passe', [EspaceClientController::class, 'changePassword'])->name('espace-client.password');
Route::patch('/espace-client/api/profil', [EspaceClientController::class, 'updateProfile'])->name('espace-client.profile');
Route::post('/espace-client/api/vehicules', [EspaceClientController::class, 'addVehicle'])->name('espace-client.vehicles.store');
Route::patch('/espace-client/api/vehicules/{vehicule}', [EspaceClientController::class, 'updateVehicle'])->name('espace-client.vehicles.update');
Route::post('/espace-client/api/vehicules/{vehicule}/reparations', [EspaceClientController::class, 'addExternalRepair'])->name('espace-client.vehicles.repairs.store');
Route::patch('/espace-client/api/devis/{devis}/choix', [EspaceClientController::class, 'updateQuoteSelection'])->name('espace-client.quotes.selection');
Route::post('/espace-client/api/demandes', [EspaceClientController::class, 'storePortalRequest'])->middleware('throttle:10,1')->name('espace-client.requests.store');
Route::get('/espace-client/api/demandes/{portalRequest}/position', [EspaceClientController::class, 'requestPosition'])->name('espace-client.requests.position');

// Tableau de bord : toute la logique (filtres, onglets, compteurs, redirections de rôle) est dans le contrôleur
Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/notifications/missions', [MissionNotificationController::class, 'index'])->name('notifications.missions');
    Route::patch('/notifications/missions/{notification}/read', [MissionNotificationController::class, 'markRead'])->name('notifications.missions.read');
    Route::post('/siege', [UserController::class, 'changerSiege'])->name('siege.switch');
    Route::get('/chauffeurs/historique', [MissionController::class, 'chauffeursHistory'])->name('chauffeurs.history');
    Route::get('/missions/historique', [MissionController::class, 'history'])->name('missions.history');
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy'); 
    Route::get('/clients', [ChargeClientController::class, 'index'])->name('clients.index');
    Route::post('/clients/attribuer', [\App\Http\Controllers\Admin\ClientAttributionController::class, 'store'])->name('clients.attribuer');
    Route::get('/clients/gestion', [\App\Http\Controllers\Admin\ClientManagementController::class, 'index'])->name('clients.gestion');
    Route::get('/clients/gestion/{client}', [\App\Http\Controllers\Admin\ClientManagementController::class, 'show'])->name('clients.gestion.show');
    Route::patch('/clients/gestion/{client}/status', [\App\Http\Controllers\Admin\ClientManagementController::class, 'toggleStatus'])->name('clients.gestion.status');
    Route::post('/clients/gestion/supprimer-selection', [\App\Http\Controllers\Admin\ClientManagementController::class, 'destroySelection'])->name('clients.gestion.destroy-selection');
    Route::delete('/clients/gestion/{client}', [\App\Http\Controllers\Admin\ClientManagementController::class, 'destroy'])->name('clients.gestion.destroy');

    // Demandes de suppression et de modification des collaborateurs à traiter
    Route::get('/demandes-suppression', [\App\Http\Controllers\Admin\DemandeSuppressionController::class, 'index'])->name('demandes-suppression.index');
    Route::post('/demandes-suppression/approuver-selection', [\App\Http\Controllers\Admin\DemandeSuppressionController::class, 'approuverSelection'])->name('demandes-suppression.approuver-selection');
    Route::post('/demandes-suppression/refuser-selection', [\App\Http\Controllers\Admin\DemandeSuppressionController::class, 'refuserSelection'])->name('demandes-suppression.refuser-selection');
    Route::post('/demandes-suppression/{demande}/approuver', [\App\Http\Controllers\Admin\DemandeSuppressionController::class, 'approuver'])->name('demandes-suppression.approuver');
    Route::post('/demandes-suppression/{demande}/refuser', [\App\Http\Controllers\Admin\DemandeSuppressionController::class, 'refuser'])->name('demandes-suppression.refuser');
    Route::get('/charge-clients/{user}/activites', [UserController::class, 'chargeClientActivities'])->name('charge_clients.activities');
    Route::get('/users/interactions', [UserController::class, 'interactionIndex'])->name('users.interactionindex');
    
    // Route pour enregistrer la consigne admin par rapport au rapport d'un client
    Route::post('/clients/{client}/consignes', [UserController::class, 'storeConsigne'])->name('clients.consignes.store');

    Route::get('/vehicules/status', [UserController::class, 'vehiculesStatus'])->name('vehicules.status');
    Route::get('/chiffre-affaires', [UserController::class, 'chiffreAffaires'])->name('chiffre-affaires');
    Route::get('/pieces', [StockController::class, 'adminIndex'])->name('pieces.index');
    // Historique des mouvements pour l'Admin depuis son espace
    Route::get('/stocks/historique', [StockController::class, 'historiqueMouvements'])->name('stocks.historique');
    // Annulation d'une sortie (Admin)
    Route::delete('/stocks/mouvements/{mouvement}', [StockController::class, 'annulerSortie'])->name('stocks.mouvements.annuler');

    // Secrétariat : tâches confiées aux secrétaires
    Route::get('/secretariat', [SecretariatController::class, 'index'])->name('secretariat.index');
    Route::post('/secretariat/taches', [SecretariatController::class, 'store'])->name('secretariat.taches.store');
    Route::put('/secretariat/taches/{tache}', [SecretariatController::class, 'update'])->name('secretariat.taches.update');
    Route::delete('/secretariat/taches/{tache}', [SecretariatController::class, 'destroy'])->name('secretariat.taches.destroy');
});

// Super administrateur : supervision en direct, journal des erreurs, « voir en tant que »
Route::middleware(['auth', 'verified', 'superadmin'])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/', [\App\Http\Controllers\SuperAdmin\AccueilController::class, 'index'])->name('accueil');
    Route::get('/recuperations-mot-de-passe', [PasswordRecoveryController::class, 'index'])->name('recuperations-mot-de-passe.index');
    Route::post('/recuperations-mot-de-passe/{demande}/verifier', [PasswordRecoveryController::class, 'verifier'])->name('recuperations-mot-de-passe.verifier');
    Route::post('/recuperations-mot-de-passe/{demande}/rejeter', [PasswordRecoveryController::class, 'rejeter'])->name('recuperations-mot-de-passe.rejeter');
    Route::get('/espace-admin', [\App\Http\Controllers\SuperAdmin\AccueilController::class, 'espaceAdmin'])->name('espace-admin');
    Route::get('/supervision', [SupervisionController::class, 'index'])->name('supervision.index');
    Route::get('/supervision/etat', [SupervisionController::class, 'etat'])->name('supervision.etat');
    Route::get('/supervision/flux', [SupervisionController::class, 'flux'])->name('supervision.flux');
    Route::post('/supervision/voir-en-tant-que/{user}', [SupervisionController::class, 'impersonate'])->name('impersonate');
    Route::get('/erreurs', [ErreurController::class, 'index'])->name('erreurs.index');
    Route::get('/erreurs/{erreur}', [ErreurController::class, 'show'])->name('erreurs.show');
    Route::patch('/erreurs/{erreur}/resoudre', [ErreurController::class, 'resoudre'])->name('erreurs.resoudre');
    Route::patch('/erreurs/{erreur}/rouvrir', [ErreurController::class, 'rouvrir'])->name('erreurs.rouvrir');
    Route::get('/alertes', [ErreurController::class, 'alertes'])->name('alertes');
    Route::get('/petites-fournitures', [\App\Http\Controllers\SuperAdmin\PetitesFournituresController::class, 'index'])->name('petites-fournitures');
    Route::get('/supervision/direct', [SupervisionController::class, 'direct'])->name('supervision.direct');
    Route::patch('/alertes/{notification}/lue', [ErreurController::class, 'marquerLue'])->name('alertes.lue');

    // Comparatif des sièges
    Route::get('/sieges', [\App\Http\Controllers\SuperAdmin\SiegesController::class, 'index'])->name('sieges');
    Route::get('/sieges/export', [\App\Http\Controllers\SuperAdmin\SiegesController::class, 'export'])->name('sieges.export');

    // Performance des équipes
    Route::get('/equipes', [\App\Http\Controllers\SuperAdmin\EquipesController::class, 'index'])->name('equipes');
    Route::get('/equipes/export', [\App\Http\Controllers\SuperAdmin\EquipesController::class, 'export'])->name('equipes.export');

    // Contrôle et anti-fraude : actions sensibles, historique avant / après, inventaire
    Route::get('/controle', [\App\Http\Controllers\SuperAdmin\ControleController::class, 'index'])->name('controle');
    Route::get('/controle/export', [\App\Http\Controllers\SuperAdmin\ControleController::class, 'export'])->name('controle.export');
    Route::post('/controle/{audit}/annuler', [\App\Http\Controllers\SuperAdmin\ControleController::class, 'annuler'])->name('controle.annuler');
    Route::post('/controle/inventaire', [\App\Http\Controllers\SuperAdmin\ControleController::class, 'compter'])->name('controle.inventaire');

    // Sécurité des comptes
    Route::get('/securite', [\App\Http\Controllers\SuperAdmin\SecuriteController::class, 'index'])->name('securite');
    Route::post('/securite/{user}/deconnecter', [\App\Http\Controllers\SuperAdmin\SecuriteController::class, 'deconnecter'])->name('securite.deconnecter');
    Route::post('/securite/{user}/suspendre', [\App\Http\Controllers\SuperAdmin\SecuriteController::class, 'suspendre'])->name('securite.suspendre');
    Route::post('/securite/{user}/reactiver', [\App\Http\Controllers\SuperAdmin\SecuriteController::class, 'reactiver'])->name('securite.reactiver');

    // Outils système : paramètres, maintenance, annonces
    Route::get('/systeme', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'index'])->name('systeme');
    Route::put('/systeme/parametres', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'parametres'])->name('systeme.parametres');
    Route::put('/systeme/maintenance', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'maintenance'])->name('systeme.maintenance');
    Route::post('/systeme/annonces', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'annonceStore'])->name('systeme.annonces.store');
    Route::put('/systeme/annonces/{annonce}', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'annonceUpdate'])->name('systeme.annonces.update');
    Route::delete('/systeme/annonces/{annonce}', [\App\Http\Controllers\SuperAdmin\SystemeController::class, 'annonceDestroy'])->name('systeme.annonces.destroy');

    // Rapports quotidiens / hebdomadaires
    Route::get('/rapports', [\App\Http\Controllers\SuperAdmin\RapportController::class, 'index'])->name('rapports.index');
    Route::post('/rapports', [\App\Http\Controllers\SuperAdmin\RapportController::class, 'generer'])->name('rapports.generer');
    Route::get('/rapports/{rapport}', [\App\Http\Controllers\SuperAdmin\RapportController::class, 'show'])->name('rapports.show');
    Route::get('/rapports/{rapport}/pdf', [\App\Http\Controllers\SuperAdmin\RapportController::class, 'pdf'])->name('rapports.pdf');
});

// Accessibles à tout utilisateur connecté
Route::middleware('auth')->group(function () {
    Route::post('/superadmin/retour', [ImpersonationController::class, 'stop'])->name('superadmin.impersonate.stop');
    Route::post('/erreurs-client', [ErreurController::class, 'client'])->middleware('throttle:20,1')->name('erreurs.client');
});

// Espace de la secrétaire : checklist des tâches reçues
Route::middleware(['auth', 'verified', 'role:secretaire'])->prefix('secretaire')->name('secretaire.')->group(function () {
    Route::get('/taches', [SecretaireController::class, 'index'])->name('index');
    Route::patch('/taches/{tache}/statut', [SecretaireController::class, 'updateStatut'])->name('taches.statut');
    Route::post('/taches/{tache}/etapes', [SecretaireController::class, 'storeItem'])->name('items.store');
    Route::patch('/etapes/{item}', [SecretaireController::class, 'toggleItem'])->name('items.toggle');
    Route::delete('/etapes/{item}', [SecretaireController::class, 'destroyItem'])->name('items.destroy');
});

// Messagerie admin <-> secrétaire et notifications du secrétariat (JSON)
Route::middleware(['auth', 'verified', 'role:admin,secretaire'])->prefix('secretariat')->name('secretariat.')->group(function () {
    Route::get('/chat/{secretaire}/messages', [SecretariatChatController::class, 'messages'])->name('chat.index');
    Route::post('/chat/{secretaire}/messages', [SecretariatChatController::class, 'store'])->middleware('throttle:30,1')->name('chat.store');
    Route::get('/chat/{secretaire}/pieces-jointes', [SecretariatChatController::class, 'piecesJointes'])->name('chat.pieces-jointes');
    Route::get('/chat/messages/{message}/piece-jointe', [SecretariatChatController::class, 'pieceJointe'])->name('chat.piece-jointe');
    Route::get('/notifications', [SecretariatChatController::class, 'notifications'])->name('notifications');
    Route::patch('/notifications/{notification}/read', [SecretariatChatController::class, 'markRead'])->name('notifications.read');
});

// Routes dédiées au Magasinier
Route::middleware(['auth', 'verified'])->prefix('magasinier')->name('magasinier.')->group(function () {
    Route::get('/pieces', [StockController::class, 'magasinierIndex'])->name('pieces.index');
    Route::put('/pieces/{stock}', [StockController::class, 'magasinierUpdate'])->name('pieces.update');
    // Historique des mouvements pour le Magasinier
    Route::get('/stocks/historique', [StockController::class, 'historiqueMouvements'])->name('stocks.historique');
    // Annulation d'une sortie (Magasinier)
    Route::delete('/stocks/mouvements/{mouvement}', [StockController::class, 'annulerSortie'])->name('stocks.mouvements.annuler');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/reception/create', [ReceptionController::class, 'create'])->name('reception.create');
    Route::post('/reception', [ReceptionController::class, 'store'])->name('reception.store');
    Route::get('/reception/{intervention}/diagnostic/pdf', [ReceptionController::class, 'diagnosticPdf'])
        ->name('reception.diagnostic.pdf');
});

Route::middleware(['auth'])->prefix('parc')->name('parc.')->group(function () {
    Route::get('/', [VehiculeParcController::class, 'index'])->name('index');
    Route::get('/{id}', [VehiculeParcController::class, 'show'])->name('show');
    Route::patch('/{id}/avancer', [VehiculeParcController::class, 'updateProgress'])->name('progress'); 
    Route::patch('/{id}/vehicule', [VehiculeParcController::class, 'updateVehicule'])->name('vehicule.update');
    Route::patch('/{id}/client', [VehiculeParcController::class, 'updateClient'])->name('client.update');
    Route::delete('/{id}', [VehiculeParcController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth', 'verified'])->prefix('suivi-client')->name('charge_client.')->group(function () {
    Route::get('/clients', [ChargeClientController::class, 'index'])->name('clients.index');
    Route::get('/clients/{client}', [ChargeClientController::class, 'showClient'])->name('clients.show');
    Route::get('/echeances-vehicules', [ChargeClientController::class, 'echeancesVehicules'])->name('vehicules.echeances.index');
    Route::get('/echeances-vehicules/export', [ChargeClientController::class, 'exporterEcheancesVehicules'])->name('vehicules.echeances.export');
    Route::get('/notifications/echeances-vehicules', [ChargeClientController::class, 'notificationsEcheancesVehicules'])->name('vehicules.echeances.notifications');
    Route::post('/clients/{client}/portail/mot-de-passe-provisoire', [ChargeClientController::class, 'resetPortalPassword'])->name('clients.portal-password.reset');
    Route::post('/clients/{client}/portail/demandes/{portalRequest}/accepter', [ChargeClientController::class, 'acceptPortalAppointment'])->name('clients.portal-requests.accept');
    Route::get('/clients/{client}/portail/messages', [ChargeClientController::class, 'portalMessages'])->name('clients.portal-messages.index');
    Route::post('/clients/{client}/portail/messages', [ChargeClientController::class, 'sendPortalMessage'])->middleware('throttle:30,1')->name('clients.portal-messages.store');
    Route::get('/clients/{client}/portail/demandes/{portalRequest}/position', [ChargeClientController::class, 'portalRequestPosition'])
        ->name('clients.portal-requests.position');
    Route::get('/vehicules/{vehicule}', [ChargeClientController::class, 'showVehicule'])->name('vehicules.show');
    Route::patch('/vehicules/{vehicule}/echeances', [ChargeClientController::class, 'updateVehiculeEcheances'])->name('vehicules.echeances.update');
    Route::get('/vehicules/{vehicule}/infos', [ChargeClientController::class, 'infosVehicule'])->name('vehicules.infos');
    Route::get('/vehicules/{vehicule}/relances', [ChargeClientController::class, 'relancesVehicule'])->name('vehicules.relances');
    Route::get('/vehicules/{vehicule}/interventions', [ChargeClientController::class, 'interventionsVehicule'])->name('vehicules.interventions');
    Route::patch('/interventions/{intervention}/statut', [ChargeClientController::class, 'updateStatut'])->name('vehicules.update-statut');
    Route::patch('/interventions/{intervention}/annuler-livraison', [ChargeClientController::class, 'annulerLivraison'])->name('vehicules.annuler-livraison');
    Route::post('/vehicules/{vehicule}/interactions', [ChargeClientController::class, 'storeInteraction'])->name('vehicules.interactions.store');
    Route::get('/interactions/photos/{photo}', [ChargeClientController::class, 'interactionPhoto'])->name('interactions.photos.show');
Route::get('clients/{client}/chat', [EspaceClientController::class, 'chat'])->name('clients.chat');
Route::get('clients/{client}/demandes', [ChargeClientController::class, 'demandes'])->name('clients.demandes');Route::get('clients/{client}/rendez-vous', [EspaceClientController::class, 'rendezVous'])->name('clients.rendez-vous');
Route::post('clients/{client}/portal-requests/{portalRequest}/refuse',
    [EspaceClientController::class, 'refuseRequest'])
    ->name('clients.portal-requests.refuse');

Route::get('notifications/messages',
    [EspaceClientController::class, 'messagesNonLus'])
    ->name('notifications.messages');    
Route::get('notifications/rendez-vous',
    [EspaceClientController::class, 'rendezVousEnAttente'])
    ->name('notifications.rendez-vous');
Route::get('notifications/instructions', [\App\Http\Controllers\ChargeClientInstructionNotificationController::class, 'index'])
->name('notifications.instructions');
Route::patch('notifications/instructions/{notification}/read', [\App\Http\Controllers\ChargeClientInstructionNotificationController::class, 'markRead'])
->name('notifications.instructions.read');
});

Route::middleware(['auth'])->prefix('administration')->name('administration.')->group(function () {
    Route::get('/dossiers', [DossierController::class, 'index'])->name('dossiers.index');
    Route::get('/dossiers/{dossier}', [DossierController::class, 'show'])->name('dossiers.show');
    Route::post('/dossiers/{dossier}/devis', [DossierController::class, 'storeDevis'])->name('devis.store');
    Route::get('/dossiers/{dossier}/devis-complementaire', [DossierController::class, 'createDevisComplementaire'])->name('devis.complementaire.create');
    Route::post('/dossiers/{dossier}/devis-complementaire', [DossierController::class, 'storeDevisComplementaire'])->name('devis.complementaire.store');
    Route::post('/dossiers/{dossier}/devis-complementaire/demande-modification', [DossierController::class, 'demanderModificationDevisComplementaire'])->name('devis.complementaire.demande-modification');
    Route::get('/dossiers/{dossier}/devis/modifier', [DossierController::class, 'editDevis'])->name('devis.edit');
    Route::put('/dossiers/{dossier}/devis', [DossierController::class, 'updateDevis'])->name('devis.update');
    // Suppression totale d'un devis (validé ou non) : administrateur uniquement
    Route::delete('/dossiers/{dossier}/devis/{devis}', [DossierController::class, 'destroyDevis'])->name('devis.destroy');

    Route::get('/facturation', [DossierController::class, 'facturationIndex'])->name('facturation.index');
    Route::get('/facturation/{dossier}', [DossierController::class, 'facturationShow'])->name('facturation.show');
    Route::post('/facturation/{dossier}/valider-devis', [DossierController::class, 'updateDevisValidation'])->name('facturation.valider-devis');

    Route::get('/devis', [DossierController::class, 'devisIndex'])->name('devis.index');
    Route::get('/devis-acceptes', [DossierController::class, 'devisAcceptesIndex'])->name('devis.acceptes');
    Route::get('/devis-acceptes/export', [DossierController::class, 'exporterDevisAcceptes'])->name('devis.acceptes.export');
    Route::get('/devis-acceptes/{dossier}/fiche-pieces', [DossierController::class, 'fichePiecesMagasinier'])->name('devis.fiche-pieces');
    Route::get('/devis-historique', [DossierController::class, 'devisHistoriqueIndex'])->name('devis.historique');

    Route::get('/interventions/{intervention}/devis/pdf', [DossierController::class, 'downloadDevisPdf'])->name('devis.pdf');
    Route::get('/interventions/{intervention}/devis/print', [DossierController::class, 'printDevis'])->name('devis.print');

    Route::get('/devis-directs', [DossierController::class, 'devisDirectIndex'])->name('devis.directs.index');
    Route::get('/devis-directs/create', [DossierController::class, 'devisDirectCreate'])->name('devis.directs.create');
    Route::post('/devis-directs', [DossierController::class, 'storeDevisDirect'])->name('devis.directs.store');

    Route::get('/dossiers/{dossier}/rechercher-pieces', [DossierController::class, 'rechercherPieces'])->name('dossiers.rechercher-pieces');
    Route::get('/devis-directs/rechercher-pieces', [DossierController::class, 'rechercherPieces'])->name('devis.directs.rechercher-pieces');

    Route::get('/stocks', [StockController::class, 'index'])->name('stocks.index');
    Route::post('/stocks', [StockController::class, 'store'])->name('stocks.store');
    Route::put('/stocks/{stock}', [StockController::class, 'update'])->name('stocks.update');
    Route::delete('/stocks/{stock}', [StockController::class, 'destroy'])->name('stocks.destroy');
    Route::get('/stocks/export', [StockController::class, 'export'])->name('stocks.export');
    Route::post('/stocks/import/preview', [StockController::class, 'previewImport'])->name('stocks.import.preview');
    Route::post('/stocks/import', [StockController::class, 'import'])->name('stocks.import');
    Route::get('/stocks/historique', [StockController::class, 'historiqueMouvements'])->name('stocks.historique');
    // Annulation d'une sortie (Administration)
    Route::delete('/stocks/mouvements/{mouvement}', [StockController::class, 'annulerSortie'])->name('stocks.mouvements.annuler');
    
    // Routes d'assistant de réapprovisionnement et bon de commande
    Route::get('/reapprovisionnement', [StockController::class, 'reapprovisionnement'])->name('stocks.reapprovisionnement');
    Route::post('/bon-de-commande', [StockController::class, 'genererBonCommande'])->name('stocks.bon-commande');

    Route::get('/chiffre-affaires', [UserController::class, 'chiffreAffaires'])->name('chiffre-affaires');

    Route::get('/factures/export', [FactureController::class, 'export'])->name('factures.export');
    Route::get('/factures', [FactureController::class, 'index'])->name('factures.index');
    Route::get('/factures/{id}', [FactureController::class, 'show'])->name('factures.show');
    Route::post('/factures/{id}/encaisser', [FactureController::class, 'storeEncaissement'])->name('factures.encaisser');
    Route::delete('/factures/{id}/paiements/{paiement}', [FactureController::class, 'annulerPaiement'])->name('factures.paiements.annuler');
    Route::delete('/factures/{id}', [FactureController::class, 'destroy'])->name('factures.destroy');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/mecanicien/interventions', [MecanicienController::class, 'index'])->name('mecanicien.index');
    Route::patch('/mecanicien/interventions/{intervention}/progres', [MecanicienController::class, 'progress'])->name('mecanicien.progress');
});

Route::middleware(['auth', 'verified'])->prefix('chauffeur')->name('chauffeur.')->group(function () {
    Route::get('/missions', [ChauffeurController::class, 'index'])->name('index');
    Route::post('/missions/{portalRequest}/accepter', [ChauffeurController::class, 'accept'])->name('missions.accept');
    Route::post('/missions/{portalRequest}/refuser', [ChauffeurController::class, 'decline'])->name('missions.decline');
    Route::post('/missions/{portalRequest}/demarrer', [ChauffeurController::class, 'start'])->name('missions.start');
    Route::post('/missions/{portalRequest}/arrive-recuperation', [ChauffeurController::class, 'arrivePickup'])->name('missions.arrive-pickup');
    Route::post('/missions/{portalRequest}/demarrer-garage', [ChauffeurController::class, 'startGarage'])->name('missions.start-garage');
    Route::post('/missions/{portalRequest}/terminer', [ChauffeurController::class, 'complete'])->name('missions.complete');
    Route::put('/missions/{portalRequest}/position', [ChauffeurController::class, 'updatePosition'])
        ->middleware('throttle:30,1')
        ->name('missions.position');
});

Route::middleware(['auth', 'verified'])->prefix('depanneur')->name('depanneur.')->group(function () {
    Route::get('/missions', [ChauffeurController::class, 'index'])->name('index');
    Route::post('/missions/{portalRequest}/accepter', [ChauffeurController::class, 'accept'])->name('missions.accept');
    Route::post('/missions/{portalRequest}/refuser', [ChauffeurController::class, 'decline'])->name('missions.decline');
    Route::post('/missions/{portalRequest}/demarrer', [ChauffeurController::class, 'start'])->name('missions.start');
    Route::post('/missions/{portalRequest}/arrive-recuperation', [ChauffeurController::class, 'arrivePickup'])->name('missions.arrive-pickup');
    Route::post('/missions/{portalRequest}/demarrer-garage', [ChauffeurController::class, 'startGarage'])->name('missions.start-garage');
    Route::post('/missions/{portalRequest}/terminer', [ChauffeurController::class, 'complete'])->name('missions.complete');
    Route::put('/missions/{portalRequest}/position', [ChauffeurController::class, 'updatePosition'])
        ->middleware('throttle:30,1')
        ->name('missions.position');
});

require __DIR__.'/auth.php';