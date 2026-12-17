<?php
/**
 * Universal Sport Sovizzo - Endpoint .ics (Aggiungi al calendario)
 *
 * Genera file iCalendar RFC 5545 sia per una singola partita futura/rimandata
 * sia per l'intero elenco di prossime partite di una competizione/stagione.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restituisce l'URL pubblico per scaricare il file .ics di una singola partita.
 *
 * @param int $match_id ID del post uss_match.
 * @return string
 */
function uss_sport_get_match_ics_url( $match_id ) {
	return add_query_arg(
		array(
			'uss_sport_ics' => '1',
			'match_id'      => absint( $match_id ),
		),
		home_url( '/' )
	);
}

/**
 * Restituisce l'URL pubblico per scaricare il calendario .ics delle prossime partite.
 *
 * @param string $comp_slug   Slug competizione oppure 'tutte'.
 * @param string $season_slug Slug stagione opzionale.
 * @param bool   $all_matches True se vista tutte le partite (incluse avversarie).
 * @return string
 */
function uss_sport_get_fixtures_ics_url( $comp_slug = '', $season_slug = '', $all_matches = false ) {
	$args = array( 'uss_sport_ics' => '1' );
	if ( '' !== $comp_slug ) {
		$args['comp'] = sanitize_title( $comp_slug );
	}
	if ( '' !== $season_slug ) {
		$args['stagione'] = sanitize_title( $season_slug );
	}
	if ( $all_matches ) {
		$args['vista'] = 'tutte';
	}
	return add_query_arg( $args, home_url( '/' ) );
}

/**
 * Esegue l'escaping RFC 5545 di una stringa di testo iCalendar.
 *
 * @param string $text Testo sorgente.
 * @return string
 */
function uss_sport_ics_escape( $text ) {
	$text = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\;', '\,' ), (string) $text );
	$text = str_replace( array( "\r\n", "\r", "\n" ), '\n', $text );
	return $text;
}

/**
 * Costruisce un blocco VEVENT RFC 5545 per un post uss_match.
 *
 * @param int $match_id ID partita.
 * @return string Blocco VEVENT oppure stringa vuota se dati insufficienti.
 */
function uss_sport_build_match_vevent( $match_id ) {
	$post = get_post( $match_id );
	if ( ! $post || 'uss_match' !== $post->post_type || 'publish' !== $post->post_status ) {
		return '';
	}

	$dt_raw = (string) get_post_meta( $match_id, '_uss_match_date', true );
	if ( '' === $dt_raw ) {
		$dt_raw = $post->post_date;
	}

	$tz = wp_timezone();
	try {
		$dt_start = new DateTimeImmutable( $dt_raw, $tz );
	} catch ( Exception $e ) {
		return '';
	}
	$dt_end = $dt_start->modify( '+90 minutes' );

	$home_id   = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
	$away_id   = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
	$home_name = $home_id ? get_the_title( $home_id ) : '';
	$away_name = $away_id ? get_the_title( $away_id ) : '';
	$status    = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';

	$summary = ( $home_name && $away_name ) ? ( $home_name . ' vs ' . $away_name ) : $post->post_title;
	if ( 'postponed' === $status ) {
		$summary = '[RIMANDATA] ' . $summary;
	}

	$comps     = wp_get_object_terms( $match_id, 'uss_competition' );
	$comp_name = ( ! is_wp_error( $comps ) && ! empty( $comps ) ) ? $comps[0]->name : 'Calcio Universale';

	$venues   = wp_get_object_terms( $match_id, 'uss_venue' );
	$location = '';
	if ( ! is_wp_error( $venues ) && ! empty( $venues ) ) {
		$v_term   = $venues[0];
		$v_addr   = (string) get_term_meta( $v_term->term_id, 'venue_address', true );
		$location = $v_addr ? ( $v_term->name . ' - ' . $v_addr ) : $v_term->name;
	}

	$permalink   = get_permalink( $match_id );
	$description = $comp_name . "\n" . $permalink;

	$host    = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'universalsportsovizzo.it';
	$uid     = 'uss-match-' . $match_id . '@' . $host;
	$dtstamp = gmdate( 'Ymd\THis\Z' );
	$tzid    = $tz->getName();

	$lines = array(
		'BEGIN:VEVENT',
		'UID:' . $uid,
		'DTSTAMP:' . $dtstamp,
		'DTSTART;TZID=' . $tzid . ':' . $dt_start->format( 'Ymd\THis' ),
		'DTEND;TZID=' . $tzid . ':' . $dt_end->format( 'Ymd\THis' ),
		'SUMMARY:' . uss_sport_ics_escape( $summary ),
		'DESCRIPTION:' . uss_sport_ics_escape( $description ),
		'URL:' . esc_url_raw( $permalink ),
		'STATUS:' . ( 'postponed' === $status ? 'TENTATIVE' : 'CONFIRMED' ),
	);

	if ( '' !== $location ) {
		$lines[] = 'LOCATION:' . uss_sport_ics_escape( $location );
	}

	$lines[] = 'END:VEVENT';

	return implode( "\r\n", $lines );
}

/**
 * Intercetta le richieste ?uss_sport_ics=1 e restituisce il file .ics scaricabile.
 *
 * @return void
 */
function uss_sport_handle_ics_request() {
	if ( is_admin() || ! isset( $_GET['uss_sport_ics'] ) || '1' !== $_GET['uss_sport_ics'] ) {
		return;
	}

	$match_id  = isset( $_GET['match_id'] ) ? absint( $_GET['match_id'] ) : 0;
	$vevents   = array();
	$filename  = 'partite-universal-sport-sovizzo.ics';

	if ( $match_id > 0 ) {
		$vevent = uss_sport_build_match_vevent( $match_id );
		if ( '' === $vevent ) {
			status_header( 404 );
			exit;
		}
		$vevents[] = $vevent;
		$slug      = get_post_field( 'post_name', $match_id );
		$filename  = 'partita-' . sanitize_file_name( $slug ?: (string) $match_id ) . '.ics';
	} else {
		$comp_slug   = isset( $_GET['comp'] ) ? sanitize_title( wp_unslash( $_GET['comp'] ) ) : '';
		$season_slug = isset( $_GET['stagione'] ) ? sanitize_title( wp_unslash( $_GET['stagione'] ) ) : '';
		$all_matches = ( isset( $_GET['vista'] ) && 'tutte' === $_GET['vista'] );
		$primary_tid = uss_sport_get_primary_team_id();

		$q_args = array(
			'post_type'      => 'uss_match',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'meta_key'       => '_uss_match_date',
			'orderby'        => 'meta_value',
			'order'          => 'ASC',
			'meta_query'     => array(
				array(
					'key'     => '_uss_status',
					'value'   => array( 'scheduled', 'postponed' ),
					'compare' => 'IN',
				),
			),
		);

		if ( ! $all_matches && $primary_tid > 0 ) {
			$q_args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'   => '_uss_home_team_id',
					'value' => $primary_tid,
				),
				array(
					'key'   => '_uss_away_team_id',
					'value' => $primary_tid,
				),
			);
		}

		$tax_query = array();
		if ( '' !== $comp_slug && 'tutte' !== $comp_slug ) {
			$term = get_term_by( 'slug', $comp_slug, 'uss_competition' );
			if ( $term && ! is_wp_error( $term ) ) {
				$tax_query[] = array(
					'taxonomy'         => 'uss_competition',
					'field'            => 'term_id',
					'terms'            => (int) $term->term_id,
					'include_children' => true,
				);
				$filename = 'calendario-' . sanitize_file_name( $term->slug ) . '.ics';
			}
		}
		if ( '' !== $season_slug && 'tutte' !== $season_slug ) {
			$s_term = get_term_by( 'slug', $season_slug, 'uss_season' );
			if ( $s_term && ! is_wp_error( $s_term ) ) {
				$tax_query[] = array(
					'taxonomy' => 'uss_season',
					'field'    => 'term_id',
					'terms'    => (int) $s_term->term_id,
				);
			}
		}
		if ( ! empty( $tax_query ) ) {
			$q_args['tax_query'] = $tax_query;
		}

		$ids = get_posts( $q_args );
		foreach ( $ids as $id ) {
			$ev = uss_sport_build_match_vevent( $id );
			if ( '' !== $ev ) {
				$vevents[] = $ev;
			}
		}
	}

	$cal_lines = array(
		'BEGIN:VCALENDAR',
		'VERSION:2.0',
		'PRODID:-//Universal Sport Sovizzo//Calcio Universale//IT',
		'CALSCALE:GREGORIAN',
		'METHOD:PUBLISH',
		'X-WR-CALNAME:' . uss_sport_ics_escape( 'Universal Sport Sovizzo - Calcio Universale' ),
	);

	foreach ( $vevents as $vev ) {
		$cal_lines[] = $vev;
	}

	$cal_lines[] = 'END:VCALENDAR';

	nocache_headers();
	header( 'Content-Type: text/calendar; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	echo implode( "\r\n", $cal_lines ) . "\r\n";
	exit;
}
add_action( 'template_redirect', 'uss_sport_handle_ics_request', 2 );
