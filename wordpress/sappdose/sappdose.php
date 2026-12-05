<?php
/**
 * Plugin Name:       SAPPdose
 * Plugin URI:        https://github.com/zdavatz/sappdose
 * Description:       Suche und Anwendungsempfehlungen der SAPP (Arzneimittel in Schwangerschaft und Stillzeit) aus der Datenbank sappdose.sqlite. Einbinden mit dem Shortcode [sappdose].
 * Version:           0.2.1
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            ywesee GmbH
 * Author URI:        https://ywesee.com
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       sappdose
 */

defined( 'ABSPATH' ) || exit;

define( 'SAPPDOSE_VERSION', '0.2.1' );

require_once __DIR__ . '/includes/class-sappdose-db.php';
require_once __DIR__ . '/includes/class-sappdose-plugin.php';

Sappdose_Plugin::start( __FILE__ );
