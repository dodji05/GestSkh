import './stimulus_bootstrap.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
// AdminLTE 4 (bundle Bootstrap 5 complet + composants) remplace bootstrap.min.css seul —
// ne JAMAIS charger les deux CSS ensemble (adminlte.css redéfinit déjà toutes les
// variables --bs-*, un second chargement de bootstrap.min.css les écraserait).
import './vendor/adminlte/adminlte.min.css';
import './vendor/adminlte/adminlte.min.js';
import 'bootstrap-icons/font/bootstrap-icons.min.css';
import './styles/app.css';
import './styles/forms.css';
import './styles/tables.css';

// AdminLTE 4 fournit le CSS Bootstrap 5 (variables --bs-*) mais PAS le JS des
// composants (Modal, etc.) : adminlte.min.js n'est qu'un habillage AdminLTE,
// pas un bundle Bootstrap. On importe donc le JS Bootstrap seul (sans son CSS,
// déjà couvert par AdminLTE — ne jamais l'importer, double définition des
// variables --bs-*) et on l'expose globalement pour `data-bs-*` et
// `window.bootstrap.Modal.getInstance()` (voir modal_client_controller.js).
import * as bootstrap from 'bootstrap';

window.bootstrap = bootstrap;
