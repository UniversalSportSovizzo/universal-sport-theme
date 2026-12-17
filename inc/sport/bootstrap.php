<?php
/**
 * Universal Sport Sovizzo - Sport Module Bootstrap (Calcio Universale EISI)
 *
 * Punto di ingresso unico del modulo sportivo custom.
 * Coabita in sicurezza con SportsPress fino allo switch completo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'USS_SPORT_VERSION' ) ) {
	define( 'USS_SPORT_VERSION', '1.0.0' );
}
if ( ! defined( 'USS_SPORT_DB_VERSION' ) ) {
	define( 'USS_SPORT_DB_VERSION', '1.0.0' );
}
if ( ! defined( 'USS_SPORT_DIR' ) ) {
	define( 'USS_SPORT_DIR', get_template_directory() . '/inc/sport' );
}
if ( ! defined( 'USS_SPORT_URI' ) ) {
	define( 'USS_SPORT_URI', get_template_directory_uri() . '/inc/sport' );
}

require_once USS_SPORT_DIR . '/helpers.php';
require_once USS_SPORT_DIR . '/schema.php';
require_once USS_SPORT_DIR . '/post-types.php';
require_once USS_SPORT_DIR . '/standings.php';
require_once USS_SPORT_DIR . '/frontend.php';
require_once USS_SPORT_DIR . '/ics.php';
require_once USS_SPORT_DIR . '/seo.php';

if ( is_admin() ) {
	require_once USS_SPORT_DIR . '/settings.php';
	require_once USS_SPORT_DIR . '/importer.php';
	require_once USS_SPORT_DIR . '/migrator.php';
	require_once USS_SPORT_DIR . '/admin-match.php';
	require_once USS_SPORT_DIR . '/admin-entities.php';
}
