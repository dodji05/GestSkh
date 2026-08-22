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
