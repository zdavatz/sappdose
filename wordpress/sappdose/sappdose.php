<?php
/**
 * Plugin Name:       SAPPdose
 * Plugin URI:        https://github.com/zdavatz/sappdose
 * Description:       Suche und Anwendungsempfehlungen der SAPP (Arzneimittel in Schwangerschaft und Stillzeit) aus der Datenbank sappdose.sqlite, mit Kasse für die Monographien (Schweizer QR-Rechnung). Einbinden mit dem Shortcode [sappdose].
 * Version:           0.6.5
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            ywesee GmbH
 * Author URI:        https://ywesee.com
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       sappdose
 */

defined( 'ABSPATH' ) || exit;

define( 'SAPPDOSE_VERSION', '0.6.5' );

require_once __DIR__ . '/includes/class-sappdose-db.php';
require_once __DIR__ . '/includes/class-sappdose-plugin.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-qr.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-pdf.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-rechnung.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-bestand.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-kasse.php';
require_once __DIR__ . '/includes/kasse/class-sappdose-kasse-einstellungen.php';

Sappdose_Plugin::start( __FILE__ );
Sappdose_Kasse::start();
Sappdose_Kasse_Einstellungen::start();
register_deactivation_hook( __FILE__, array( 'Sappdose_Kasse_Einstellungen', 'abschalten' ) );
