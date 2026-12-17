<?php
/**
 * Universal Sport Sovizzo - Rank Math SEO, Open Graph WhatsApp & JSON-LD SportsEvent
 *
 * Gestisce titoli dinamici IT/EN (con DeepL), canonical pulito (escludendo ?vista= e ?stagione=),
 * og:description parlanti per le partite, fallback og:image a cascata e Schema.org SportsEvent.
 * Coabita senza interferenze con i filtri legacy delle 4 pagine SportsPress.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper: genera la meta/OG description parlante automatica per una partita uss_match.
 *
 * @param int  $match_id ID partita.
 * @param bool $is_en    True per inglese.
 * @return string
 */
function uss_sport_build_match_description( $match_id, $is_en = false ) {
	$home_id   = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
	$away_id   = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
	$home_name = $home_id ? get_the_title( $home_id ) : '';
	$away_name = $away_id ? get_the_title( $away_id ) : '';
	$h_score   = (string) get_post_meta( $match_id, '_uss_home_score', true );
	$a_score   = (string) get_post_meta( $match_id, '_uss_away_score', true );
	$status    = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';
	$dt_raw    = (string) get_post_meta( $match_id, '_uss_match_date', true ) ?: get_post_field( 'post_date', $match_id );
	$ts        = strtotime( $dt_raw );

	$comps     = wp_get_object_terms( $match_id, 'uss_competition' );
	$comp_name = '';
	if ( ! is_wp_error( $comps ) && ! empty( $comps ) ) {
		foreach ( $comps as $c ) {
			if ( 0 === (int) $c->parent ) {
				$comp_name = $c->name;
				break;
			}
		}
		if ( '' === $comp_name ) {
			$comp_name = $comps[0]->name;
		}
	}
	if ( $is_en && '' !== $comp_name && function_exists( 'uss_deepl_auto_translate_alt' ) ) {
		$comp_name = uss_deepl_auto_translate_alt( $comp_name );
	}

	$venues     = wp_get_object_terms( $match_id, 'uss_venue' );
	$venue_name = ( ! is_wp_error( $venues ) && ! empty( $venues ) ) ? $venues[0]->name : '';

	$comp_part = '' !== $comp_name ? ' (' . $comp_name . ')' : '';

	if ( 'played' === $status && '' !== $h_score && '' !== $a_score ) {
		if ( $is_en ) {
			return sprintf( 'Final score: %s %s–%s %s%s — Full match report, period scores, lineups and goalscorers.', $home_name, $h_score, $a_score, $away_name, $comp_part );
		}
		return sprintf( 'Risultato finale: %s %s–%s %s%s — Tabellino completo, parziali per tempo, formazioni e marcatori.', $home_name, $h_score, $a_score, $away_name, $comp_part );
	}

	if ( 'forfeit' === $status && '' !== $h_score && '' !== $a_score ) {
		if ( $is_en ) {
			return sprintf( 'Official result (forfeit): %s %s–%s %s%s — Universal Football match details.', $home_name, $h_score, $a_score, $away_name, $comp_part );
		}
		return sprintf( 'Risultato a tavolino: %s %s–%s %s%s — Dettagli partita di Calcio Universale.', $home_name, $h_score, $a_score, $away_name, $comp_part );
	}

	if ( 'postponed' === $status ) {
		if ( $is_en ) {
			return sprintf( 'Match postponed: %s vs %s%s — Check Universal Sport Sovizzo for schedule updates.', $home_name, $away_name, $comp_part );
		}
		return sprintf( 'Partita rimandata: %s vs %s%s — Segui gli aggiornamenti su Universal Sport Sovizzo.', $home_name, $away_name, $comp_part );
	}

	if ( 'cancelled' === $status ) {
		if ( $is_en ) {
			return sprintf( 'Match cancelled: %s vs %s%s.', $home_name, $away_name, $comp_part );
		}
		return sprintf( 'Partita annullata: %s vs %s%s.', $home_name, $away_name, $comp_part );
	}

	// Programmata
	$date_txt  = $ts ? date_i18n( $is_en ? 'F j, Y' : 'j F Y', $ts ) : '';
	$time_txt  = $ts ? date_i18n( 'H:i', $ts ) : '';
	$where_txt = '' !== $venue_name ? ( $is_en ? ' at ' . $venue_name : ' presso ' . $venue_name ) : '';

	if ( $is_en ) {
		return sprintf( 'Upcoming Universal Football match: %s vs %s%s — %s at %s%s.', $home_name, $away_name, $comp_part, $date_txt, $time_txt, $where_txt );
	}
	return sprintf( 'Prossima partita di Calcio Universale: %s vs %s%s — %s ore %s%s.', $home_name, $away_name, $comp_part, $date_txt, $time_txt, $where_txt );
}

/**
 * Restituisce l'URL immagine Open Graph ('large') a cascata per una partita:
 * 1) Immagine in evidenza partita -> 2) Immagine Galleria collegata -> 3) Immagine OG default da Impostazioni.
 *
 * @param int $match_id ID partita.
 * @return string
 */
function uss_sport_get_match_og_image_url( $match_id ) {
	if ( has_post_thumbnail( $match_id ) ) {
		$url = get_the_post_thumbnail_url( $match_id, 'large' );
		if ( $url ) {
			return $url;
		}
	}

	$links = get_post_meta( $match_id, '_uss_links', true );
	if ( is_array( $links ) && ! empty( $links['gallery_id'] ) ) {
		$gal_id = absint( $links['gallery_id'] );
		if ( $gal_id && has_post_thumbnail( $gal_id ) ) {
			$gal_url = get_the_post_thumbnail_url( $gal_id, 'large' );
			if ( $gal_url ) {
				return $gal_url;
			}
		}
	}

	$default_og_id = absint( uss_sport_get_option( 'default_og_image_id', 0 ) );
	if ( $default_og_id > 0 ) {
		$def_url = wp_get_attachment_image_url( $default_og_id, 'large' );
		if ( $def_url ) {
			return $def_url;
		}
	}

	return '';
}

/* ==========================================================================
   FILTRI RANK MATH: TITOLI DINAMICI IT/EN, CANONICAL, OG & JSON-LD
   ========================================================================== */

/**
 * Titoli dinamici IT e EN (priorità 25, dopo il filtro legacy in functions.php a priorità 20)
 * applicati esclusivamente ai 4 nuovi Page Template sportivi.
 */
add_filter(
	'rank_math/frontend/title',
	function ( $title ) {
		$view = uss_sport_get_current_template_view();
		if ( '' === $view ) {
			return $title;
		}

		$ctx       = uss_sport_resolve_page_context( $view );
		$is_en     = uss_sport_is_english();
		$views_map = uss_sport_get_views_map();
		$site_name = get_bloginfo( 'name' );

		$page_label = $is_en ? $views_map[ $view ]['label_en'] : get_the_title();
		$comp_term  = $ctx['active_comp_term'];

		if ( $comp_term && 'tutte' !== $ctx['active_comp_slug'] ) {
			$comp_name = $comp_term->name;
			if ( $is_en && function_exists( 'uss_deepl_auto_translate_alt' ) ) {
				$comp_name = uss_deepl_auto_translate_alt( $comp_name );
			}
			return $comp_name . ' | ' . $page_label . ' - ' . $site_name;
		}

		return $page_label . ' - ' . $site_name;
	},
	25
);

/**
 * Canonical pulito per i 4 nuovi Page Template sportivi:
 * preserva ?comp= valido (non default) ed esclude sempre ?vista= e ?stagione=.
 */
add_filter(
	'rank_math/frontend/canonical',
	function ( $canonical ) {
		$view = uss_sport_get_current_template_view();
		if ( '' === $view ) {
			return $canonical;
		}

		$clean_base = remove_query_arg( array( 'comp', 'vista', 'stagione' ), $canonical );
		$ctx        = uss_sport_resolve_page_context( $view );

		if ( 'tutte' === $ctx['active_comp_slug'] && 'standings' !== $view ) {
			return add_query_arg( 'comp', 'tutte', $clean_base );
		}

		if ( $ctx['active_comp_term'] && $ctx['active_comp_slug'] !== $ctx['default_comp'] ) {
			return add_query_arg( 'comp', rawurlencode( $ctx['active_comp_slug'] ), $clean_base );
		}

		return $clean_base;
	},
	25
);

/**
 * Descrizione SEO e Open Graph parlante automatica per single-uss_match.php.
 */
function uss_sport_filter_match_description( $description ) {
	if ( ! is_singular( 'uss_match' ) ) {
		return $description;
	}
	$match_id = get_queried_object_id();
	if ( ! $match_id ) {
		return $description;
	}

	// Se l'amministratore ha impostato manualmente una meta description Rank Math, la rispetta.
	$manual_desc = get_post_meta( $match_id, 'rank_math_description', true );
	if ( ! empty( $manual_desc ) ) {
		return $description;
	}

	return uss_sport_build_match_description( $match_id, uss_sport_is_english() );
}
add_filter( 'rank_math/frontend/description', 'uss_sport_filter_match_description', 15 );
add_filter( 'rank_math/opengraph/facebook/og_description', 'uss_sport_filter_match_description', 15 );
add_filter( 'rank_math/opengraph/twitter/description', 'uss_sport_filter_match_description', 15 );

/**
 * Immagine Open Graph WhatsApp/Social a cascata per single-uss_match.php.
 */
function uss_sport_filter_match_og_image( $attachment_url ) {
	if ( ! is_singular( 'uss_match' ) ) {
		return $attachment_url;
	}
	$match_id = get_queried_object_id();
	if ( ! $match_id ) {
		return $attachment_url;
	}
	$og_url = uss_sport_get_match_og_image_url( $match_id );
	return '' !== $og_url ? $og_url : $attachment_url;
}
add_filter( 'rank_math/opengraph/facebook/image', 'uss_sport_filter_match_og_image', 20 );
add_filter( 'rank_math/opengraph/twitter/image', 'uss_sport_filter_match_og_image', 20 );

/**
 * Inietta Schema.org JSON-LD SportsEvent nel grafo Rank Math per single-uss_match.php.
 */
add_filter(
	'rank_math/json_ld',
	function ( $data, $jsonld ) {
		if ( ! is_singular( 'uss_match' ) ) {
			return $data;
		}
		$match_id = get_queried_object_id();
		if ( ! $match_id ) {
			return $data;
		}

		$home_id   = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
		$away_id   = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
		$home_name = $home_id ? get_the_title( $home_id ) : '';
		$away_name = $away_id ? get_the_title( $away_id ) : '';
		$status    = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';
		$dt_raw    = (string) get_post_meta( $match_id, '_uss_match_date', true ) ?: get_post_field( 'post_date', $match_id );

		$status_map = array(
			'scheduled' => 'https://schema.org/EventScheduled',
			'played'    => 'https://schema.org/EventScheduled',
			'forfeit'   => 'https://schema.org/EventScheduled',
			'postponed' => 'https://schema.org/EventPostponed',
			'cancelled' => 'https://schema.org/EventCancelled',
		);

		$start_iso = '';
		try {
			$dt_obj    = new DateTimeImmutable( $dt_raw, wp_timezone() );
			$start_iso = $dt_obj->format( DATE_ATOM );
		} catch ( Exception $e ) {
			$start_iso = get_the_date( DATE_ATOM, $match_id );
		}

		$event = array(
			'@type'       => 'SportsEvent',
			'@id'         => get_permalink( $match_id ) . '#sportsevent',
			'name'        => get_the_title( $match_id ),
			'sport'       => uss_sport_is_english() ? 'Universal Football' : 'Calcio Universale',
			'url'         => get_permalink( $match_id ),
			'startDate'   => $start_iso,
			'eventStatus' => isset( $status_map[ $status ] ) ? $status_map[ $status ] : 'https://schema.org/EventScheduled',
			'description' => uss_sport_build_match_description( $match_id, uss_sport_is_english() ),
		);

		$competitors = array();
		if ( '' !== $home_name ) {
			$home_obj = array(
				'@type' => 'SportsTeam',
				'name'  => $home_name,
			);
			$event['homeTeam'] = $home_obj;
			$competitors[]     = $home_obj;
		}
		if ( '' !== $away_name ) {
			$away_obj = array(
				'@type' => 'SportsTeam',
				'name'  => $away_name,
			);
			$event['awayTeam'] = $away_obj;
			$competitors[]     = $away_obj;
		}
		if ( ! empty( $competitors ) ) {
			$event['competitor'] = $competitors;
		}

		$venues = wp_get_object_terms( $match_id, 'uss_venue' );
		if ( ! is_wp_error( $venues ) && ! empty( $venues ) ) {
			$v_term = $venues[0];
			$place  = array(
				'@type' => 'Place',
				'name'  => $v_term->name,
			);
			$addr = (string) get_term_meta( $v_term->term_id, 'venue_address', true );
			if ( '' !== $addr ) {
				$place['address'] = array(
					'@type'         => 'PostalAddress',
					'streetAddress' => $addr,
				);
			}
			$lat = (string) get_term_meta( $v_term->term_id, 'venue_lat', true );
			$lng = (string) get_term_meta( $v_term->term_id, 'venue_lng', true );
			if ( '' !== $lat && '' !== $lng && is_numeric( $lat ) && is_numeric( $lng ) ) {
				$place['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $lat,
					'longitude' => (float) $lng,
				);
			}
			$event['location'] = $place;
		}

		$og_img = uss_sport_get_match_og_image_url( $match_id );
		if ( '' !== $og_img ) {
			$event['image'] = $og_img;
		}

		$data['SportsEvent'] = $event;
		return $data;
	},
	20,
	2
);
