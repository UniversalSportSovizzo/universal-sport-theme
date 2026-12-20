<?php
/**
 * Universal Sport Sovizzo - Importatore ed Esportatore JSON Universale
 *
 * Schema v1.0 100% speculare per backup, importazione da referti/AI e
 * aggiornamento idempotente delle gare (Dry-Run -> Conferma ed Esegui).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'USS_SPORT_JSON_SCHEMA_VERSION' ) ) {
	define( 'USS_SPORT_JSON_SCHEMA_VERSION', '1.0' );
}

/**
 * Registra la voce di sottomenu "Importa / Esporta JSON" sotto "Calcio Universale".
 *
 * @return void
 */
function uss_sport_register_json_page() {
	add_submenu_page(
		'uss-sport',
		'Importa / Esporta JSON — Calcio Universale',
		'Importa / Esporta JSON',
		'manage_options',
		'uss-sport-json',
		'uss_sport_render_json_page'
	);
}
add_action( 'admin_menu', 'uss_sport_register_json_page', 35 );

/* ==========================================================================
   1. UTILITY DI NORMALIZZAZIONE INTERNE
   ========================================================================== */

/**
 * Decodifica le entità HTML di WordPress e rimuove spazi superflui.
 *
 * @param mixed $value Valore testuale.
 * @return string
 */
function uss_sport_json_clean_text( $value ) {
	return trim( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) );
}

/**
 * Estrae l'attributo src da un eventuale tag <iframe> o URL mappa per confronto idempotente.
 *
 * @param string $iframe_or_url HTML iframe o URL.
 * @return string
 */
function uss_sport_json_extract_iframe_src( $iframe_or_url ) {
	$raw = trim( (string) $iframe_or_url );
	if ( '' === $raw ) {
		return '';
	}
	if ( stripos( $raw, '<iframe' ) !== false ) {
		if ( preg_match( '/<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1/is', $raw, $m ) ) {
			return html_entity_decode( trim( $m[2] ), ENT_QUOTES, 'UTF-8' );
		}
		return '';
	}
	return html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
}

/**
 * Normalizza una data/ora partita nel formato MySQL 'Y-m-d H:i:s'.
 *
 * @param string $raw Data in input.
 * @return string Stringa vuota se non valida.
 */
function uss_sport_json_parse_datetime( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}
	$candidate = str_replace( 'T', ' ', $raw );
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $candidate ) ) {
		$candidate .= ' 00:00:00';
	}
	try {
		$dt = new DateTimeImmutable( $candidate );
		return $dt->format( 'Y-m-d H:i:s' );
	} catch ( Exception $e ) {
		$ts = strtotime( $candidate );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : '';
	}
}

/**
 * Normalizza una lista di ID interi ordinati e univoci per confronti deterministici.
 *
 * @param array $ids Array di ID.
 * @return int[]
 */
function uss_sport_json_sorted_ids( array $ids ) {
	$clean = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	sort( $clean, SORT_NUMERIC );
	return $clean;
}

/**
 * Normalizza l'array _uss_periods alle chiavi canoniche per confronti idempotenti.
 *
 * @param mixed $periods Metadato _uss_periods dal DB o dal parser.
 * @return array<string, mixed>
 */
function uss_sport_json_normalize_periods( $periods ) {
	$periods = is_array( $periods ) ? $periods : array();
	$out     = array();
	foreach ( array( 'q1', 'q2', 'q3', 'q4', 'ot1', 'ot2', 'pens' ) as $pk ) {
		foreach ( array( '_home', '_away' ) as $sfx ) {
			$k        = $pk . $sfx;
			$val      = isset( $periods[ $k ] ) ? trim( (string) $periods[ $k ] ) : '';
			$out[ $k ] = ( '' !== $val && is_numeric( $val ) ) ? (string) max( 0, (int) $val ) : '';
		}
	}
	$decided               = isset( $periods['decided_by'] ) ? sanitize_key( (string) $periods['decided_by'] ) : 'regular';
	$out['decided_by']     = in_array( $decided, array( 'regular', 'ot', 'pens' ), true ) ? $decided : 'regular';
	$out['own_goals_home'] = isset( $periods['own_goals_home'] ) ? max( 0, (int) $periods['own_goals_home'] ) : 0;
	$out['own_goals_away'] = isset( $periods['own_goals_away'] ) ? max( 0, (int) $periods['own_goals_away'] ) : 0;
	$out['status_note']    = isset( $periods['status_note'] ) ? uss_sport_json_clean_text( $periods['status_note'] ) : '';
	return $out;
}

/**
 * Estrae il termine competizione più specifico (foglia) associato a una partita.
 *
 * @param int $match_id ID partita.
 * @return WP_Term|null
 */
function uss_sport_json_get_leaf_competition( $match_id ) {
	$terms = wp_get_object_terms( $match_id, 'uss_competition' );
	if ( is_wp_error( $terms ) || empty( $terms ) ) {
		return null;
	}
	$attached_ids = wp_list_pluck( $terms, 'term_id' );
	$parent_ids   = array();
	foreach ( $terms as $t ) {
		if ( (int) $t->parent > 0 ) {
			$parent_ids[] = (int) $t->parent;
		}
	}
	foreach ( $terms as $t ) {
		if ( ! in_array( (int) $t->term_id, $parent_ids, true ) ) {
			return $t;
		}
	}
	return $terms[0];
}

/* ==========================================================================
   2. ESPORTATORE JSON SPECULARE (SCHEMA v1.0)
   ========================================================================== */

/**
 * Costruisce il payload JSON completo (v1.0) esportabile 1:1 e re-importabile in modo idempotente.
 *
 * @param array $args {
 *     @type string $scope          'all' | 'season' | 'competition'.
 *     @type int    $season_id      Term ID stagione se scope === 'season'.
 *     @type int    $competition_id Term ID competizione se scope === 'competition'.
 * }
 * @return array<string, mixed>
 */
function uss_sport_json_export_payload( array $args = array() ) {
	$args = wp_parse_args(
		$args,
		array(
			'scope'          => 'all',
			'season_id'      => 0,
			'competition_id' => 0,
		)
	);

	$scope          = in_array( $args['scope'], array( 'all', 'season', 'competition' ), true ) ? $args['scope'] : 'all';
	$season_filter  = absint( $args['season_id'] );
	$comp_filter    = absint( $args['competition_id'] );

	if ( 'season' === $scope && ! $season_filter ) {
		$scope = 'all';
	}
	if ( 'competition' === $scope && ! $comp_filter ) {
		$scope = 'all';
	}

	// Carica tutte le tassonomie di base.
	$all_seasons = get_terms( array( 'taxonomy' => 'uss_season', 'hide_empty' => false, 'orderby' => 'term_id', 'order' => 'ASC' ) );
	$all_seasons = is_wp_error( $all_seasons ) ? array() : $all_seasons;
	$seasons_by_id = array();
	foreach ( $all_seasons as $s ) {
		$seasons_by_id[ (int) $s->term_id ] = $s;
	}

	$all_comps = get_terms( array( 'taxonomy' => 'uss_competition', 'hide_empty' => false, 'orderby' => 'term_id', 'order' => 'ASC' ) );
	$all_comps = is_wp_error( $all_comps ) ? array() : $all_comps;
	$comps_by_id = array();
	foreach ( $all_comps as $c ) {
		$comps_by_id[ (int) $c->term_id ] = $c;
	}

	$all_venues = get_terms( array( 'taxonomy' => 'uss_venue', 'hide_empty' => false, 'orderby' => 'term_id', 'order' => 'ASC' ) );
	$all_venues = is_wp_error( $all_venues ) ? array() : $all_venues;
	$venues_by_id = array();
	foreach ( $all_venues as $v ) {
		$venues_by_id[ (int) $v->term_id ] = $v;
	}

	$all_teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$teams_by_id = array();
	foreach ( $all_teams as $t ) {
		$teams_by_id[ (int) $t->ID ] = $t;
	}

	$all_players = get_posts(
		array(
			'post_type'      => 'uss_player',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$players_by_id = array();
	foreach ( $all_players as $p ) {
		$players_by_id[ (int) $p->ID ] = $p;
	}

	$all_staff = get_posts(
		array(
			'post_type'      => 'uss_staff',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	$staff_by_id = array();
	foreach ( $all_staff as $st ) {
		$staff_by_id[ (int) $st->ID ] = $st;
	}

	// Determina i set di ID inclusi nello scope.
	$selected_comp_ids   = array();
	$selected_season_ids = array();
	$match_query_args    = array(
		'post_type'      => 'uss_match',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'meta_key'       => '_uss_match_date',
		'orderby'        => array( 'meta_value' => 'ASC', 'ID' => 'ASC' ),
	);

	if ( 'competition' === $scope ) {
		$target_comp = isset( $comps_by_id[ $comp_filter ] ) ? $comps_by_id[ $comp_filter ] : null;
		if ( $target_comp ) {
			$selected_comp_ids[] = (int) $target_comp->term_id;
			$children            = get_term_children( (int) $target_comp->term_id, 'uss_competition' );
			if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
				foreach ( $children as $ch_id ) {
					$selected_comp_ids[] = (int) $ch_id;
				}
			}
			// Includi anche eventuali antenati per mantenere integra la gerarchia padre-figlio nell'export.
			$ancestors = get_ancestors( (int) $target_comp->term_id, 'uss_competition', 'taxonomy' );
			if ( ! empty( $ancestors ) ) {
				foreach ( $ancestors as $anc_id ) {
					$selected_comp_ids[] = (int) $anc_id;
				}
			}
			$selected_comp_ids = uss_sport_json_sorted_ids( $selected_comp_ids );

			$match_filter_ids = array_values( array_unique( array_merge( array( (int) $target_comp->term_id ), is_array( $children ) ? array_map( 'intval', $children ) : array() ) ) );
			$match_query_args['tax_query'] = array(
				array(
					'taxonomy' => 'uss_competition',
					'field'    => 'term_id',
					'terms'    => $match_filter_ids,
					'operator' => 'IN',
				),
			);
		}
	} elseif ( 'season' === $scope ) {
		$selected_season_ids[] = $season_filter;
		foreach ( $all_comps as $c ) {
			if ( absint( get_term_meta( $c->term_id, 'comp_season_id', true ) ) === $season_filter ) {
				$selected_comp_ids[] = (int) $c->term_id;
				$ancestors           = get_ancestors( (int) $c->term_id, 'uss_competition', 'taxonomy' );
				foreach ( $ancestors as $anc_id ) {
					$selected_comp_ids[] = (int) $anc_id;
				}
			}
		}
		$selected_comp_ids = uss_sport_json_sorted_ids( $selected_comp_ids );

		$tax_clauses = array(
			'relation' => 'OR',
			array(
				'taxonomy' => 'uss_season',
				'field'    => 'term_id',
				'terms'    => array( $season_filter ),
			),
		);
		if ( ! empty( $selected_comp_ids ) ) {
			$tax_clauses[] = array(
				'taxonomy' => 'uss_competition',
				'field'    => 'term_id',
				'terms'    => $selected_comp_ids,
			);
		}
		$match_query_args['tax_query'] = $tax_clauses;
	} else {
		$selected_season_ids = array_keys( $seasons_by_id );
		$selected_comp_ids   = array_keys( $comps_by_id );
	}

	$matches_posts = get_posts( $match_query_args );

	// Traccia le entità referenziate se lo scope è filtrato.
	$included_season_ids = ( 'all' === $scope ) ? array_keys( $seasons_by_id ) : $selected_season_ids;
	$included_comp_ids   = ( 'all' === $scope ) ? array_keys( $comps_by_id ) : $selected_comp_ids;
	$included_venue_ids  = ( 'all' === $scope ) ? array_keys( $venues_by_id ) : array();
	$included_team_ids   = ( 'all' === $scope ) ? array_keys( $teams_by_id ) : array();
	$included_player_ids = ( 'all' === $scope ) ? array_keys( $players_by_id ) : array();
	$included_staff_ids  = ( 'all' === $scope ) ? array_keys( $staff_by_id ) : array();

	if ( 'all' !== $scope ) {
		foreach ( $included_comp_ids as $cid ) {
			$s_id = absint( get_term_meta( $cid, 'comp_season_id', true ) );
			if ( $s_id > 0 ) {
				$included_season_ids[] = $s_id;
			}
			$adj = get_term_meta( $cid, 'comp_adjustments', true );
			if ( is_array( $adj ) ) {
				foreach ( array_keys( $adj ) as $tid ) {
					$included_team_ids[] = absint( $tid );
				}
			}
			$man = get_term_meta( $cid, 'comp_manual_standings', true );
			if ( is_array( $man ) ) {
				foreach ( $man as $mrow ) {
					if ( ! empty( $mrow['team_id'] ) ) {
						$included_team_ids[] = absint( $mrow['team_id'] );
					}
				}
			}
		}

		// Squadre iscritte alle competizioni incluse.
		if ( ! empty( $included_comp_ids ) ) {
			foreach ( $all_teams as $t ) {
				$t_comps = wp_get_object_terms( $t->ID, 'uss_competition', array( 'fields' => 'ids' ) );
				if ( ! is_wp_error( $t_comps ) && ! empty( array_intersect( $included_comp_ids, array_map( 'intval', $t_comps ) ) ) ) {
					$included_team_ids[] = (int) $t->ID;
				}
			}
		}
	}

	// Costruzione array matches (e raccolta dipendenze).
	$export_matches = array();
	foreach ( $matches_posts as $mp ) {
		$mid      = (int) $mp->ID;
		$home_id  = absint( get_post_meta( $mid, '_uss_home_team_id', true ) );
		$away_id  = absint( get_post_meta( $mid, '_uss_away_team_id', true ) );
		$status   = (string) get_post_meta( $mid, '_uss_status', true ) ?: 'scheduled';
		$dt       = (string) get_post_meta( $mid, '_uss_match_date', true );
		$round    = (string) get_post_meta( $mid, '_uss_round_label', true );
		$ext_key  = (string) get_post_meta( $mid, '_uss_external_key', true );
		$notes    = (string) get_post_meta( $mid, '_uss_notes', true );

		$h_score  = get_post_meta( $mid, '_uss_home_score', true );
		$a_score  = get_post_meta( $mid, '_uss_away_score', true );
		$periods  = get_post_meta( $mid, '_uss_periods', true );
		$periods  = is_array( $periods ) ? $periods : array();

		$leaf_comp   = uss_sport_json_get_leaf_competition( $mid );
		$season_list = wp_get_object_terms( $mid, 'uss_season' );
		$venue_list  = wp_get_object_terms( $mid, 'uss_venue' );
		$season_term = ( ! is_wp_error( $season_list ) && ! empty( $season_list ) ) ? $season_list[0] : null;
		$venue_term  = ( ! is_wp_error( $venue_list ) && ! empty( $venue_list ) ) ? $venue_list[0] : null;

		$staff_home = get_post_meta( $mid, '_uss_staff_home', true );
		$staff_away = get_post_meta( $mid, '_uss_staff_away', true );
		$staff_home = is_array( $staff_home ) ? array_values( array_filter( array_map( 'absint', $staff_home ) ) ) : array();
		$staff_away = is_array( $staff_away ) ? array_values( array_filter( array_map( 'absint', $staff_away ) ) ) : array();

		$links = get_post_meta( $mid, '_uss_links', true );
		$links = is_array( $links ) ? $links : array();
		$links = wp_parse_args(
			$links,
			array(
				'news_id'                => 0,
				'gallery_id'             => 0,
				'tec_event_id'           => 0,
				'youtube_url'            => '',
				'youtube_highlights_url' => '',
			)
		);

		if ( 'all' !== $scope ) {
			if ( $home_id ) {
				$included_team_ids[] = $home_id;
			}
			if ( $away_id ) {
				$included_team_ids[] = $away_id;
			}
			if ( $leaf_comp ) {
				$included_comp_ids[] = (int) $leaf_comp->term_id;
				foreach ( get_ancestors( (int) $leaf_comp->term_id, 'uss_competition', 'taxonomy' ) as $anc_id ) {
					$included_comp_ids[] = (int) $anc_id;
				}
			}
			if ( $season_term ) {
				$included_season_ids[] = (int) $season_term->term_id;
			}
			if ( $venue_term ) {
				$included_venue_ids[] = (int) $venue_term->term_id;
			}
			foreach ( $staff_home as $stid ) {
				$included_staff_ids[] = $stid;
			}
			foreach ( $staff_away as $stid ) {
				$included_staff_ids[] = $stid;
			}
		}

		// Parziali nel formato strutturato [home, away] | null.
		$period_pairs = array();
		foreach ( array( 'q1', 'q2', 'q3', 'q4', 'ot1', 'ot2', 'pens' ) as $pk ) {
			$ph = isset( $periods[ $pk . '_home' ] ) ? trim( (string) $periods[ $pk . '_home' ] ) : '';
			$pa = isset( $periods[ $pk . '_away' ] ) ? trim( (string) $periods[ $pk . '_away' ] ) : '';
			if ( '' !== $ph && is_numeric( $ph ) && '' !== $pa && is_numeric( $pa ) ) {
				$period_pairs[ $pk ] = array( (int) $ph, (int) $pa );
			} elseif ( ( '' !== $ph && is_numeric( $ph ) ) || ( '' !== $pa && is_numeric( $pa ) ) ) {
				$period_pairs[ $pk ] = array( is_numeric( $ph ) ? (int) $ph : 0, is_numeric( $pa ) ? (int) $pa : 0 );
			} else {
				$period_pairs[ $pk ] = null;
			}
		}

		// Distinte Casa / Ospite.
		$roster_home = array();
		$roster_away = array();
		$raw_rows    = uss_sport_get_match_players( $mid, 0, false );
		foreach ( $raw_rows as $r ) {
			$r_pid = absint( $r['player_id'] );
			$r_tid = absint( $r['team_id'] );
			if ( ! $r_pid || ! isset( $players_by_id[ $r_pid ] ) ) {
				continue;
			}
			if ( 'all' !== $scope ) {
				$included_player_ids[] = $r_pid;
			}
			$item = array(
				'player'       => $players_by_id[ $r_pid ]->post_name,
				'player_name'  => uss_sport_json_clean_text( $players_by_id[ $r_pid ]->post_title ),
				'number'       => (string) $r['jersey_number'],
				'role'         => (int) $r['role_group'],
				'played'       => ! empty( $r['played'] ),
				'goals'        => (int) $r['goals'],
				'penalty_goals'=> (int) $r['penalty_goals'],
				'captain'      => ! empty( $r['is_captain'] ),
				'vice_captain' => ! empty( $r['is_vice_captain'] ),
				'sort_order'   => (int) $r['sort_order'],
			);
			if ( $r_tid === $home_id ) {
				$roster_home[] = $item;
			} elseif ( $r_tid === $away_id ) {
				$roster_away[] = $item;
			}
		}

		$staff_home_slugs = array();
		foreach ( $staff_home as $stid ) {
			if ( isset( $staff_by_id[ $stid ] ) ) {
				$staff_home_slugs[] = $staff_by_id[ $stid ]->post_name;
			}
		}
		$staff_away_slugs = array();
		foreach ( $staff_away as $stid ) {
			if ( isset( $staff_by_id[ $stid ] ) ) {
				$staff_away_slugs[] = $staff_by_id[ $stid ]->post_name;
			}
		}

		$match_obj = array(
			'slug'        => $mp->post_name,
			'title'       => uss_sport_json_clean_text( $mp->post_title ),
			'date'        => $dt,
			'status'      => $status,
			'round_label' => uss_sport_json_clean_text( $round ),
			'competition' => $leaf_comp ? $leaf_comp->slug : null,
			'season'      => $season_term ? $season_term->slug : null,
			'venue'       => $venue_term ? $venue_term->slug : null,
			'home_team'   => isset( $teams_by_id[ $home_id ] ) ? $teams_by_id[ $home_id ]->post_name : null,
			'away_team'   => isset( $teams_by_id[ $away_id ] ) ? $teams_by_id[ $away_id ]->post_name : null,
			'score'       => array(
				'home'           => ( '' !== (string) $h_score && is_numeric( $h_score ) ) ? (int) $h_score : null,
				'away'           => ( '' !== (string) $a_score && is_numeric( $a_score ) ) ? (int) $a_score : null,
				'periods'        => $period_pairs,
				'decided_by'     => isset( $periods['decided_by'] ) && in_array( $periods['decided_by'], array( 'regular', 'ot', 'pens' ), true ) ? $periods['decided_by'] : 'regular',
				'own_goals_home' => isset( $periods['own_goals_home'] ) ? (int) $periods['own_goals_home'] : 0,
				'own_goals_away' => isset( $periods['own_goals_away'] ) ? (int) $periods['own_goals_away'] : 0,
				'status_note'    => isset( $periods['status_note'] ) ? uss_sport_json_clean_text( $periods['status_note'] ) : '',
			),
			'rosters'     => array(
				'home' => $roster_home,
				'away' => $roster_away,
			),
			'staff'       => array(
				'home' => $staff_home_slugs,
				'away' => $staff_away_slugs,
			),
			'links'       => array(
				'news'                   => absint( $links['news_id'] ) ? ( get_post_field( 'post_name', absint( $links['news_id'] ) ) ?: absint( $links['news_id'] ) ) : null,
				'gallery'                => absint( $links['gallery_id'] ) ? ( get_post_field( 'post_name', absint( $links['gallery_id'] ) ) ?: absint( $links['gallery_id'] ) ) : null,
				'tec_event'              => absint( $links['tec_event_id'] ) ? ( get_post_field( 'post_name', absint( $links['tec_event_id'] ) ) ?: absint( $links['tec_event_id'] ) ) : null,
				'youtube_url'            => trim( (string) $links['youtube_url'] ),
				'youtube_highlights_url' => trim( (string) $links['youtube_highlights_url'] ),
			),
			'notes'       => uss_sport_json_clean_text( $notes ),
		);

		if ( '' !== $ext_key ) {
			$match_obj = array_merge( array( 'external_key' => $ext_key ), $match_obj );
		}

		$export_matches[] = $match_obj;
	}

	if ( 'all' !== $scope ) {
		// Includi giocatori e staff collegati alle squadre esportate.
		$included_team_ids = uss_sport_json_sorted_ids( $included_team_ids );
		if ( ! empty( $included_team_ids ) ) {
			foreach ( $all_players as $p ) {
				$p_teams = get_post_meta( $p->ID, '_uss_team_ids', true );
				if ( is_array( $p_teams ) && ! empty( array_intersect( $included_team_ids, array_map( 'intval', $p_teams ) ) ) ) {
					$included_player_ids[] = (int) $p->ID;
				}
			}
			foreach ( $all_staff as $st ) {
				$st_teams = get_post_meta( $st->ID, '_uss_team_ids', true );
				if ( is_array( $st_teams ) && ! empty( array_intersect( $included_team_ids, array_map( 'intval', $st_teams ) ) ) ) {
					$included_staff_ids[] = (int) $st->ID;
				}
			}
		}
	}

	$included_season_ids = uss_sport_json_sorted_ids( $included_season_ids );
	$included_comp_ids   = uss_sport_json_sorted_ids( $included_comp_ids );
	$included_venue_ids  = uss_sport_json_sorted_ids( $included_venue_ids );
	$included_team_ids   = uss_sport_json_sorted_ids( $included_team_ids );
	$included_player_ids = uss_sport_json_sorted_ids( $included_player_ids );
	$included_staff_ids  = uss_sport_json_sorted_ids( $included_staff_ids );

	// Costruzione sezioni export.
	$export_seasons = array();
	foreach ( $included_season_ids as $sid ) {
		if ( isset( $seasons_by_id[ $sid ] ) ) {
			$s = $seasons_by_id[ $sid ];
			$export_seasons[] = array(
				'slug' => $s->slug,
				'name' => uss_sport_json_clean_text( $s->name ),
			);
		}
	}

	// Ordina competizioni: padri prima (parent=0), poi per sort_order e term_id.
	$comp_objs = array();
	foreach ( $included_comp_ids as $cid ) {
		if ( isset( $comps_by_id[ $cid ] ) ) {
			$comp_objs[] = $comps_by_id[ $cid ];
		}
	}
	usort(
		$comp_objs,
		function ( $a, $b ) {
			$pa = (int) $a->parent > 0 ? 1 : 0;
			$pb = (int) $b->parent > 0 ? 1 : 0;
			if ( $pa !== $pb ) {
				return $pa - $pb;
			}
			$oa = (int) get_term_meta( $a->term_id, 'comp_sort_order', true );
			$ob = (int) get_term_meta( $b->term_id, 'comp_sort_order', true );
			if ( $oa !== $ob ) {
				return $oa - $ob;
			}
			return (int) $a->term_id - (int) $b->term_id;
		}
	);

	$export_comps            = array();
	$export_manual_standings = array();
	foreach ( $comp_objs as $c ) {
		$cid       = (int) $c->term_id;
		$season_id = absint( get_term_meta( $cid, 'comp_season_id', true ) );
		$parent_id = (int) $c->parent;
		$adj_raw   = get_term_meta( $cid, 'comp_adjustments', true );
		$adj_list  = array();
		if ( is_array( $adj_raw ) ) {
			ksort( $adj_raw, SORT_NUMERIC );
			foreach ( $adj_raw as $tid => $adata ) {
				$tid = absint( $tid );
				if ( ! $tid || ! isset( $teams_by_id[ $tid ] ) ) {
					continue;
				}
				$adj_list[] = array(
					'team'    => $teams_by_id[ $tid ]->post_name,
					'pts_adj' => isset( $adata['pts_adj'] ) ? (int) $adata['pts_adj'] : 0,
					'note'    => isset( $adata['note'] ) ? uss_sport_json_clean_text( $adata['note'] ) : '',
				);
			}
		}

		$export_comps[] = array(
			'slug'           => $c->slug,
			'name'           => uss_sport_json_clean_text( $c->name ),
			'parent'         => ( $parent_id > 0 && isset( $comps_by_id[ $parent_id ] ) ) ? $comps_by_id[ $parent_id ]->slug : null,
			'season'         => ( $season_id > 0 && isset( $seasons_by_id[ $season_id ] ) ) ? $seasons_by_id[ $season_id ]->slug : null,
			'status'         => (string) ( get_term_meta( $cid, 'comp_status', true ) ?: 'in_corso' ),
			'hidden'         => ( '1' === (string) get_term_meta( $cid, 'comp_hidden', true ) ),
			'type'           => (string) ( get_term_meta( $cid, 'comp_type', true ) ?: 'campionato' ),
			'standings_mode' => (string) ( get_term_meta( $cid, 'comp_standings_mode', true ) ?: 'auto' ),
			'tiebreaker'     => (string) ( get_term_meta( $cid, 'comp_tiebreaker', true ) ?: uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' ) ),
			'sort_order'     => (int) get_term_meta( $cid, 'comp_sort_order', true ),
			'adjustments'    => $adj_list,
		);

		$manual_raw = get_term_meta( $cid, 'comp_manual_standings', true );
		if ( is_array( $manual_raw ) && ! empty( $manual_raw ) ) {
			$mrows = array();
			foreach ( $manual_raw as $mr ) {
				$mtid = isset( $mr['team_id'] ) ? absint( $mr['team_id'] ) : 0;
				if ( ! $mtid || ! isset( $teams_by_id[ $mtid ] ) ) {
					continue;
				}
				$mrows[] = array(
					'team' => $teams_by_id[ $mtid ]->post_name,
					'p'    => isset( $mr['p'] ) ? (int) $mr['p'] : 0,
					'w'    => isset( $mr['w'] ) ? (int) $mr['w'] : 0,
					'd'    => isset( $mr['d'] ) ? (int) $mr['d'] : 0,
					'l'    => isset( $mr['l'] ) ? (int) $mr['l'] : 0,
					'gf'   => isset( $mr['gf'] ) ? (int) $mr['gf'] : 0,
					'gs'   => isset( $mr['gs'] ) ? (int) $mr['gs'] : 0,
					'pts'  => isset( $mr['pts'] ) ? (int) $mr['pts'] : 0,
				);
			}
			if ( ! empty( $mrows ) ) {
				$export_manual_standings[] = array(
					'competition' => $c->slug,
					'rows'        => $mrows,
				);
			}
		}
	}

	$export_venues = array();
	foreach ( $included_venue_ids as $vid ) {
		if ( isset( $venues_by_id[ $vid ] ) ) {
			$v = $venues_by_id[ $vid ];
			$export_venues[] = array(
				'slug'      => $v->slug,
				'name'      => uss_sport_json_clean_text( $v->name ),
				'address'   => uss_sport_json_clean_text( get_term_meta( $vid, 'venue_address', true ) ),
				'lat'       => (string) get_term_meta( $vid, 'venue_lat', true ),
				'lng'       => (string) get_term_meta( $vid, 'venue_lng', true ),
				'map_embed' => (string) get_term_meta( $vid, 'venue_map_iframe', true ),
				'notes'     => uss_sport_json_clean_text( get_term_meta( $vid, 'venue_notes', true ) ),
			);
		}
	}

	$export_teams = array();
	foreach ( $included_team_ids as $tid ) {
		if ( isset( $teams_by_id[ $tid ] ) ) {
			$t          = $teams_by_id[ $tid ];
			$comp_terms = wp_get_object_terms( $tid, 'uss_competition' );
			$comp_slugs = array();
			if ( ! is_wp_error( $comp_terms ) ) {
				foreach ( $comp_terms as $ct ) {
					if ( 'all' === $scope || in_array( (int) $ct->term_id, $included_comp_ids, true ) ) {
						$comp_slugs[] = $ct->slug;
					}
				}
			}
			sort( $comp_slugs );
			$export_teams[] = array(
				'slug'         => $t->post_name,
				'name'         => uss_sport_json_clean_text( $t->post_title ),
				'short_name'   => uss_sport_json_clean_text( get_post_meta( $tid, '_uss_team_short', true ) ),
				'colors'       => uss_sport_json_clean_text( get_post_meta( $tid, '_uss_team_colors', true ) ),
				'competitions' => $comp_slugs,
			);
		}
	}

	$export_players = array();
	foreach ( $included_player_ids as $pid ) {
		if ( isset( $players_by_id[ $pid ] ) ) {
			$p          = $players_by_id[ $pid ];
			$team_ids   = get_post_meta( $pid, '_uss_team_ids', true );
			$team_ids   = is_array( $team_ids ) ? uss_sport_json_sorted_ids( $team_ids ) : array();
			$team_slugs = array();
			foreach ( $team_ids as $tid ) {
				if ( isset( $teams_by_id[ $tid ] ) && ( 'all' === $scope || in_array( $tid, $included_team_ids, true ) ) ) {
					$team_slugs[] = $teams_by_id[ $tid ]->post_name;
				}
			}
			$export_players[] = array(
				'slug'           => $p->post_name,
				'name'           => uss_sport_json_clean_text( $p->post_title ),
				'role'           => (int) get_post_meta( $pid, '_uss_role', true ),
				'default_number' => (string) get_post_meta( $pid, '_uss_default_number', true ),
				'teams'          => $team_slugs,
			);
		}
	}

	$export_staff = array();
	foreach ( $included_staff_ids as $stid ) {
		if ( isset( $staff_by_id[ $stid ] ) ) {
			$st         = $staff_by_id[ $stid ];
			$team_ids   = get_post_meta( $stid, '_uss_team_ids', true );
			$team_ids   = is_array( $team_ids ) ? uss_sport_json_sorted_ids( $team_ids ) : array();
			$team_slugs = array();
			foreach ( $team_ids as $tid ) {
				if ( isset( $teams_by_id[ $tid ] ) && ( 'all' === $scope || in_array( $tid, $included_team_ids, true ) ) ) {
					$team_slugs[] = $teams_by_id[ $tid ]->post_name;
				}
			}
			$export_staff[] = array(
				'slug'  => $st->post_name,
				'name'  => uss_sport_json_clean_text( $st->post_title ),
				'role'  => (string) get_post_meta( $stid, '_uss_staff_role', true ),
				'teams' => $team_slugs,
			);
		}
	}

	return array(
		'schema_version'   => USS_SPORT_JSON_SCHEMA_VERSION,
		'generated_at'     => current_time( 'c' ),
		'export_scope'     => $scope,
		'seasons'          => $export_seasons,
		'competitions'     => $export_comps,
		'venues'           => $export_venues,
		'teams'            => $export_teams,
		'players'          => $export_players,
		'staff'            => $export_staff,
		'matches'          => $export_matches,
		'manual_standings' => $export_manual_standings,
	);
}

/**
 * Handler download diretto file .json esportato.
 *
 * @return void
 */
function uss_sport_handle_export_json() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Permessi insufficienti.' );
	}
	check_admin_referer( 'uss_sport_json_export', 'uss_export_nonce' );

	$scope   = isset( $_POST['export_scope'] ) ? sanitize_key( wp_unslash( $_POST['export_scope'] ) ) : 'all';
	$season  = isset( $_POST['export_season_id'] ) ? absint( $_POST['export_season_id'] ) : 0;
	$comp    = isset( $_POST['export_competition_id'] ) ? absint( $_POST['export_competition_id'] ) : 0;

	$payload = uss_sport_json_export_payload(
		array(
			'scope'          => $scope,
			'season_id'      => $season,
			'competition_id' => $comp,
		)
	);

	$suffix = 'all';
	if ( 'season' === $payload['export_scope'] && $season ) {
		$t      = get_term( $season, 'uss_season' );
		$suffix = ( $t && ! is_wp_error( $t ) ) ? $t->slug : 'season-' . $season;
	} elseif ( 'competition' === $payload['export_scope'] && $comp ) {
		$t      = get_term( $comp, 'uss_competition' );
		$suffix = ( $t && ! is_wp_error( $t ) ) ? $t->slug : 'comp-' . $comp;
	}

	$filename = sanitize_file_name( 'uss-sport-' . $suffix . '-' . current_time( 'Y-m-d' ) . '.json' );
	$json     = wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	header( 'Content-Length: ' . strlen( $json ) );
	echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}
add_action( 'admin_post_uss_sport_export_json', 'uss_sport_handle_export_json' );

/* ==========================================================================
   3. REGISTRO IN MEMORIA & RISOLUZIONE RIFERIMENTI UMANI
   ========================================================================== */

/**
 * Inizializza il registro completo delle entità esistenti per risoluzione veloce e idempotente.
 *
 * @return array<string, mixed>
 */
function uss_sport_json_build_registry() {
	$reg = array(
		'next_virtual_id' => -1,
		'seasons'         => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array() ),
		'competitions'    => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array() ),
		'venues'          => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array(), 'by_stop' => array() ),
		'teams'           => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array() ),
		'players'         => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array() ),
		'staff'           => array( 'by_id' => array(), 'by_slug' => array(), 'by_name' => array() ),
		'matches'         => array( 'by_id' => array(), 'by_ext' => array(), 'by_slug' => array(), 'by_tuple' => array() ),
	);

	// Stagioni
	$seasons = get_terms( array( 'taxonomy' => 'uss_season', 'hide_empty' => false ) );
	if ( ! is_wp_error( $seasons ) ) {
		foreach ( $seasons as $s ) {
			uss_sport_json_reg_add_term(
				$reg['seasons'],
				array(
					'id'   => (int) $s->term_id,
					'slug' => (string) $s->slug,
					'name' => uss_sport_json_clean_text( $s->name ),
				)
			);
		}
	}

	// Competizioni
	$comps = get_terms( array( 'taxonomy' => 'uss_competition', 'hide_empty' => false ) );
	if ( ! is_wp_error( $comps ) ) {
		foreach ( $comps as $c ) {
			$cid      = (int) $c->term_id;
			$adj_raw  = get_term_meta( $cid, 'comp_adjustments', true );
			$adj_norm = array();
			if ( is_array( $adj_raw ) ) {
				foreach ( $adj_raw as $tid => $ad ) {
					$tid = absint( $tid );
					if ( $tid ) {
						$adj_norm[ $tid ] = array(
							'pts_adj' => isset( $ad['pts_adj'] ) ? (int) $ad['pts_adj'] : 0,
							'note'    => isset( $ad['note'] ) ? uss_sport_json_clean_text( $ad['note'] ) : '',
						);
					}
				}
				ksort( $adj_norm, SORT_NUMERIC );
			}

			$man_raw  = get_term_meta( $cid, 'comp_manual_standings', true );
			$man_norm = array();
			if ( is_array( $man_raw ) ) {
				foreach ( $man_raw as $mr ) {
					$mtid = isset( $mr['team_id'] ) ? absint( $mr['team_id'] ) : 0;
					if ( $mtid ) {
						$man_norm[] = array(
							'team_id' => $mtid,
							'p'       => isset( $mr['p'] ) ? (int) $mr['p'] : 0,
							'w'       => isset( $mr['w'] ) ? (int) $mr['w'] : 0,
							'd'       => isset( $mr['d'] ) ? (int) $mr['d'] : 0,
							'l'       => isset( $mr['l'] ) ? (int) $mr['l'] : 0,
							'gf'      => isset( $mr['gf'] ) ? (int) $mr['gf'] : 0,
							'gs'      => isset( $mr['gs'] ) ? (int) $mr['gs'] : 0,
							'pts'     => isset( $mr['pts'] ) ? (int) $mr['pts'] : 0,
						);
					}
				}
			}

			uss_sport_json_reg_add_term(
				$reg['competitions'],
				array(
					'id'               => $cid,
					'slug'             => (string) $c->slug,
					'name'             => uss_sport_json_clean_text( $c->name ),
					'parent_id'        => (int) $c->parent,
					'season_id'        => absint( get_term_meta( $cid, 'comp_season_id', true ) ),
					'status'           => (string) ( get_term_meta( $cid, 'comp_status', true ) ?: 'in_corso' ),
					'hidden'           => ( '1' === (string) get_term_meta( $cid, 'comp_hidden', true ) ),
					'type'             => (string) ( get_term_meta( $cid, 'comp_type', true ) ?: 'campionato' ),
					'standings_mode'   => (string) ( get_term_meta( $cid, 'comp_standings_mode', true ) ?: 'auto' ),
					'tiebreaker'       => (string) ( get_term_meta( $cid, 'comp_tiebreaker', true ) ?: uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' ) ),
					'sort_order'       => (int) get_term_meta( $cid, 'comp_sort_order', true ),
					'adjustments'      => $adj_norm,
					'manual_standings' => $man_norm,
				)
			);
		}
	}

	// Campi / Palestre
	$venues = get_terms( array( 'taxonomy' => 'uss_venue', 'hide_empty' => false ) );
	if ( ! is_wp_error( $venues ) ) {
		foreach ( $venues as $v ) {
			$vid   = (int) $v->term_id;
			$vname = uss_sport_json_clean_text( $v->name );
			$entry = array(
				'id'        => $vid,
				'slug'      => (string) $v->slug,
				'name'      => $vname,
				'address'   => uss_sport_json_clean_text( get_term_meta( $vid, 'venue_address', true ) ),
				'lat'       => (string) get_term_meta( $vid, 'venue_lat', true ),
				'lng'       => (string) get_term_meta( $vid, 'venue_lng', true ),
				'map_embed' => (string) get_term_meta( $vid, 'venue_map_iframe', true ),
				'notes'     => uss_sport_json_clean_text( get_term_meta( $vid, 'venue_notes', true ) ),
			);
			uss_sport_json_reg_add_term( $reg['venues'], $entry );
			$stop_key = uss_sport_normalize_key( $vname, true );
			if ( '' !== $stop_key && ! isset( $reg['venues']['by_stop'][ $stop_key ] ) ) {
				$reg['venues']['by_stop'][ $stop_key ] = $vid;
			}
		}
	}

	// Squadre
	$teams = get_posts( array( 'post_type' => 'uss_team', 'post_status' => 'publish', 'posts_per_page' => -1 ) );
	foreach ( $teams as $t ) {
		$tid        = (int) $t->ID;
		$comp_ids   = wp_get_object_terms( $tid, 'uss_competition', array( 'fields' => 'ids' ) );
		$comp_ids   = is_wp_error( $comp_ids ) ? array() : uss_sport_json_sorted_ids( $comp_ids );
		uss_sport_json_reg_add_term(
			$reg['teams'],
			array(
				'id'              => $tid,
				'slug'            => (string) $t->post_name,
				'name'            => uss_sport_json_clean_text( $t->post_title ),
				'short_name'      => uss_sport_json_clean_text( get_post_meta( $tid, '_uss_team_short', true ) ),
				'colors'          => uss_sport_json_clean_text( get_post_meta( $tid, '_uss_team_colors', true ) ),
				'competition_ids' => $comp_ids,
			)
		);
	}

	// Giocatori (mantiene lista candidati su by_name per disambiguazione per squadra)
	$players = get_posts( array( 'post_type' => 'uss_player', 'post_status' => 'publish', 'posts_per_page' => -1 ) );
	foreach ( $players as $p ) {
		$pid      = (int) $p->ID;
		$team_ids = get_post_meta( $pid, '_uss_team_ids', true );
		$team_ids = is_array( $team_ids ) ? uss_sport_json_sorted_ids( $team_ids ) : array();
		$pname    = uss_sport_json_clean_text( $p->post_title );
		$entry    = array(
			'id'             => $pid,
			'slug'           => (string) $p->post_name,
			'name'           => $pname,
			'role'           => (int) get_post_meta( $pid, '_uss_role', true ),
			'default_number' => (string) get_post_meta( $pid, '_uss_default_number', true ),
			'team_ids'       => $team_ids,
		);
		$reg['players']['by_id'][ $pid ]                  = $entry;
		$reg['players']['by_slug'][ strtolower( $p->post_name ) ] = $pid;
		$nkey                                             = uss_sport_normalize_key( $pname );
		if ( '' !== $nkey ) {
			if ( ! isset( $reg['players']['by_name'][ $nkey ] ) ) {
				$reg['players']['by_name'][ $nkey ] = array();
			}
			$reg['players']['by_name'][ $nkey ][] = $pid;
		}
	}

	// Staff
	$staff = get_posts( array( 'post_type' => 'uss_staff', 'post_status' => 'publish', 'posts_per_page' => -1 ) );
	foreach ( $staff as $st ) {
		$stid     = (int) $st->ID;
		$team_ids = get_post_meta( $stid, '_uss_team_ids', true );
		$team_ids = is_array( $team_ids ) ? uss_sport_json_sorted_ids( $team_ids ) : array();
		uss_sport_json_reg_add_term(
			$reg['staff'],
			array(
				'id'       => $stid,
				'slug'     => (string) $st->post_name,
				'name'     => uss_sport_json_clean_text( $st->post_title ),
				'role'     => (string) get_post_meta( $stid, '_uss_staff_role', true ),
				'team_ids' => $team_ids,
			)
		);
	}

	// Partite esistenti
	$matches = get_posts( array( 'post_type' => 'uss_match', 'post_status' => 'publish', 'posts_per_page' => -1 ) );
	foreach ( $matches as $m ) {
		$mid       = (int) $m->ID;
		$home_id   = absint( get_post_meta( $mid, '_uss_home_team_id', true ) );
		$away_id   = absint( get_post_meta( $mid, '_uss_away_team_id', true ) );
		$dt        = (string) get_post_meta( $mid, '_uss_match_date', true );
		$ymd       = $dt ? substr( $dt, 0, 10 ) : '';
		$ext_key   = trim( (string) get_post_meta( $mid, '_uss_external_key', true ) );
		$leaf_comp = uss_sport_json_get_leaf_competition( $mid );
		$comp_id   = $leaf_comp ? (int) $leaf_comp->term_id : 0;
		$s_ids     = wp_get_object_terms( $mid, 'uss_season', array( 'fields' => 'ids' ) );
		$v_ids     = wp_get_object_terms( $mid, 'uss_venue', array( 'fields' => 'ids' ) );
		$season_id = ( ! is_wp_error( $s_ids ) && ! empty( $s_ids ) ) ? (int) $s_ids[0] : 0;
		$venue_id  = ( ! is_wp_error( $v_ids ) && ! empty( $v_ids ) ) ? (int) $v_ids[0] : 0;

		$periods   = uss_sport_json_normalize_periods( get_post_meta( $mid, '_uss_periods', true ) );
		$links     = get_post_meta( $mid, '_uss_links', true );
		$links     = is_array( $links ) ? $links : array();
		$sh        = get_post_meta( $mid, '_uss_staff_home', true );
		$sa        = get_post_meta( $mid, '_uss_staff_away', true );

		$raw_rows    = uss_sport_get_match_players( $mid, 0, false );
		$roster_home = array();
		$roster_away = array();
		foreach ( $raw_rows as $r ) {
			$item = array(
				'player_id'       => (int) $r['player_id'],
				'jersey_number'   => (string) $r['jersey_number'],
				'role_group'      => (int) $r['role_group'],
				'played'          => ! empty( $r['played'] ) ? 1 : 0,
				'goals'           => (int) $r['goals'],
				'penalty_goals'   => (int) $r['penalty_goals'],
				'is_captain'      => ! empty( $r['is_captain'] ) ? 1 : 0,
				'is_vice_captain' => ! empty( $r['is_vice_captain'] ) ? 1 : 0,
			);
			if ( (int) $r['team_id'] === $home_id ) {
				$roster_home[] = $item;
			} elseif ( (int) $r['team_id'] === $away_id ) {
				$roster_away[] = $item;
			}
		}

		$entry = array(
			'id'             => $mid,
			'external_key'   => $ext_key,
			'slug'           => (string) $m->post_name,
			'title'          => uss_sport_json_clean_text( $m->post_title ),
			'date'           => $dt,
			'status'         => (string) ( get_post_meta( $mid, '_uss_status', true ) ?: 'scheduled' ),
			'round_label'    => uss_sport_json_clean_text( get_post_meta( $mid, '_uss_round_label', true ) ),
			'competition_id' => $comp_id,
			'season_id'      => $season_id,
			'venue_id'       => $venue_id,
			'home_team_id'   => $home_id,
			'away_team_id'   => $away_id,
			'home_score'     => get_post_meta( $mid, '_uss_home_score', true ),
			'away_score'     => get_post_meta( $mid, '_uss_away_score', true ),
			'periods'        => $periods,
			'staff_home'     => is_array( $sh ) ? array_values( array_filter( array_map( 'absint', $sh ) ) ) : array(),
			'staff_away'     => is_array( $sa ) ? array_values( array_filter( array_map( 'absint', $sa ) ) ) : array(),
			'links'          => wp_parse_args( $links, array( 'news_id' => 0, 'gallery_id' => 0, 'tec_event_id' => 0, 'youtube_url' => '', 'youtube_highlights_url' => '' ) ),
			'notes'          => uss_sport_json_clean_text( get_post_meta( $mid, '_uss_notes', true ) ),
			'roster_home'    => $roster_home,
			'roster_away'    => $roster_away,
		);

		$reg['matches']['by_id'][ $mid ] = $entry;
		if ( '' !== $ext_key ) {
			$reg['matches']['by_ext'][ strtolower( $ext_key ) ] = $mid;
		}
		if ( '' !== $m->post_name ) {
			$reg['matches']['by_slug'][ strtolower( $m->post_name ) ] = $mid;
		}
		if ( $ymd && $home_id && $away_id ) {
			$tuple                                     = $ymd . '|' . $home_id . '|' . $away_id . '|' . $comp_id;
			$reg['matches']['by_tuple'][ $tuple ]      = $mid;
			$tuple_any                                 = $ymd . '|' . $home_id . '|' . $away_id . '|0';
			if ( ! isset( $reg['matches']['by_tuple'][ $tuple_any ] ) ) {
				$reg['matches']['by_tuple'][ $tuple_any ] = $mid;
			}
		}
	}

	return $reg;
}

/**
 * Helper interno per aggiungere una voce indicizzata per id/slug/name nel registro.
 *
 * @param array $bucket Riferimento al sotto-registro.
 * @param array $entry  Dati entità.
 * @return void
 */
function uss_sport_json_reg_add_term( array &$bucket, array $entry ) {
	$id                  = (int) $entry['id'];
	$bucket['by_id'][ $id ] = $entry;
	if ( ! empty( $entry['slug'] ) ) {
		$bucket['by_slug'][ strtolower( $entry['slug'] ) ] = $id;
	}
	if ( ! empty( $entry['name'] ) ) {
		$nkey = uss_sport_normalize_key( $entry['name'] );
		if ( '' !== $nkey && ! isset( $bucket['by_name'][ $nkey ] ) ) {
			$bucket['by_name'][ $nkey ] = $id;
		}
	}
}

/**
 * Estrae componenti (id, slug, name) da un riferimento JSON (int | string | object).
 *
 * @param mixed $ref Riferimento in input.
 * @return array{id:int, slug:string, name:string}|null
 */
function uss_sport_json_parse_ref( $ref ) {
	if ( is_null( $ref ) || '' === $ref ) {
		return null;
	}
	if ( is_int( $ref ) || ( is_string( $ref ) && ctype_digit( trim( $ref ) ) ) ) {
		$id = absint( $ref );
		return $id > 0 ? array( 'id' => $id, 'slug' => '', 'name' => '' ) : null;
	}
	if ( is_string( $ref ) ) {
		$str = trim( $ref );
		if ( '' === $str ) {
			return null;
		}
		$maybe_slug = sanitize_title( $str );
		return array(
			'id'   => 0,
			'slug' => $maybe_slug,
			'name' => $str,
		);
	}
	if ( is_array( $ref ) ) {
		$id   = isset( $ref['id'] ) ? absint( $ref['id'] ) : 0;
		$slug = isset( $ref['slug'] ) ? sanitize_title( (string) $ref['slug'] ) : '';
		$name = isset( $ref['name'] ) ? trim( (string) $ref['name'] ) : '';
		if ( ! $id && '' === $slug && '' === $name ) {
			return null;
		}
		return array( 'id' => $id, 'slug' => $slug, 'name' => $name );
	}
	return null;
}

/**
 * Risolve un riferimento su una sezione standard (seasons, competitions, venues, teams, staff).
 *
 * @param array  $bucket Sotto-registro sezione.
 * @param mixed  $ref    Riferimento in input.
 * @param string $type   Nome sezione (per fallback stopwords sui campi).
 * @return int ID risolto (positivo reale o negativo virtuale) oppure 0.
 */
function uss_sport_json_resolve_ref( array $bucket, $ref, $type = '' ) {
	$parsed = uss_sport_json_parse_ref( $ref );
	if ( ! $parsed ) {
		return 0;
	}
	if ( $parsed['id'] && isset( $bucket['by_id'][ $parsed['id'] ] ) ) {
		return (int) $parsed['id'];
	}
	if ( '' !== $parsed['slug'] ) {
		$skey = strtolower( $parsed['slug'] );
		if ( isset( $bucket['by_slug'][ $skey ] ) ) {
			return (int) $bucket['by_slug'][ $skey ];
		}
	}
	if ( '' !== $parsed['name'] ) {
		$nkey = uss_sport_normalize_key( $parsed['name'] );
		if ( '' !== $nkey && isset( $bucket['by_name'][ $nkey ] ) ) {
			return (int) $bucket['by_name'][ $nkey ];
		}
		if ( 'venues' === $type && isset( $bucket['by_stop'] ) ) {
			$stop_key = uss_sport_normalize_key( $parsed['name'], true );
			if ( '' !== $stop_key && isset( $bucket['by_stop'][ $stop_key ] ) ) {
				return (int) $bucket['by_stop'][ $stop_key ];
			}
		}
		if ( '' !== $parsed['name'] ) {
			$as_slug = strtolower( sanitize_title( $parsed['name'] ) );
			if ( isset( $bucket['by_slug'][ $as_slug ] ) ) {
				return (int) $bucket['by_slug'][ $as_slug ];
			}
		}
	}
	return 0;
}

/**
 * Risolve un giocatore con disambiguazione per squadra in caso di omonimia.
 *
 * @param array $players_bucket   Sotto-registro giocatori.
 * @param mixed $ref              Riferimento giocatore.
 * @param int   $preferred_team_id ID squadra della distinta corrente (opzionale).
 * @return int ID giocatore risolto oppure 0.
 */
function uss_sport_json_resolve_player_ref( array $players_bucket, $ref, $preferred_team_id = 0 ) {
	$parsed = uss_sport_json_parse_ref( $ref );
	if ( ! $parsed ) {
		return 0;
	}
	if ( $parsed['id'] && isset( $players_bucket['by_id'][ $parsed['id'] ] ) ) {
		return (int) $parsed['id'];
	}
	if ( '' !== $parsed['slug'] ) {
		$skey = strtolower( $parsed['slug'] );
		if ( isset( $players_bucket['by_slug'][ $skey ] ) ) {
			return (int) $players_bucket['by_slug'][ $skey ];
		}
	}
	if ( '' !== $parsed['name'] ) {
		$nkey = uss_sport_normalize_key( $parsed['name'] );
		if ( '' !== $nkey && ! empty( $players_bucket['by_name'][ $nkey ] ) ) {
			$candidates = (array) $players_bucket['by_name'][ $nkey ];
			if ( $preferred_team_id ) {
				foreach ( $candidates as $cid ) {
					if ( isset( $players_bucket['by_id'][ $cid ]['team_ids'] ) && in_array( (int) $preferred_team_id, $players_bucket['by_id'][ $cid ]['team_ids'], true ) ) {
						return (int) $cid;
					}
				}
			}
			return (int) $candidates[0];
		}
	}
	return 0;
}

/**
 * Risolve un link generico a un post WP (News `post`, Galleria `gallerie`, Evento `tribe_events`).
 *
 * @param mixed  $ref       ID o slug o titolo.
 * @param string $post_type Post type WP.
 * @return int ID del post o 0 se non trovato.
 */
function uss_sport_json_resolve_site_post( $ref, $post_type ) {
	if ( empty( $ref ) ) {
		return 0;
	}
	if ( ! post_type_exists( $post_type ) ) {
		return 0;
	}
	if ( is_int( $ref ) || ( is_string( $ref ) && ctype_digit( trim( $ref ) ) ) ) {
		$p = get_post( absint( $ref ) );
		return ( $p && $post_type === $p->post_type && 'publish' === $p->post_status ) ? (int) $p->ID : 0;
	}
	if ( is_string( $ref ) ) {
		$slug = sanitize_title( trim( $ref ) );
		if ( '' !== $slug ) {
			$found = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'publish',
					'name'           => $slug,
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			if ( ! empty( $found ) ) {
				return (int) $found[0];
			}
		}
	}
	return 0;
}

/* ==========================================================================
   4. MOTORE DRY-RUN & ESECUZIONE IMPORTAZIONE
   ========================================================================== */

/**
 * Esegue il Dry-Run completo del JSON (ZERO scritture sul DB).
 * Valida sintassi, schema v1.0, sicurezza iframe/URL, riferimenti e regole Calcio Universale.
 *
 * @param string $raw_json JSON grezzo in input.
 * @param array  $options  { missing_mode: 'strict'|'auto_create' }.
 * @return array<string, mixed>
 */
function uss_sport_json_import_dry_run( $raw_json, array $options = array() ) {
	return uss_sport_json_run_pipeline( $raw_json, $options, false );
}

/**
 * Esegue realmente l'importazione JSON sul database dopo aver superato la validazione Dry-Run.
 * Applica cache-bump O(1) una sola volta al termine.
 *
 * @param string $raw_json JSON grezzo in input.
 * @param array  $options  { missing_mode: 'strict'|'auto_create' }.
 * @return array<string, mixed>
 */
function uss_sport_json_import_execute( $raw_json, array $options = array() ) {
	$dry = uss_sport_json_run_pipeline( $raw_json, $options, false );
	if ( ! $dry['ok'] || ! empty( $dry['blocking_errors'] ) ) {
		return $dry;
	}

	uss_sport_set_batch_cache_mode( true );
	try {
		$result = uss_sport_json_run_pipeline( $raw_json, $options, true );
	} finally {
		uss_sport_set_batch_cache_mode( false );
	}

	if ( $result['counts']['create'] > 0 || $result['counts']['update'] > 0 ) {
		$result['cache_version'] = uss_sport_bump_cache();
	} else {
		$result['cache_version'] = uss_sport_get_cache_version();
	}

	return $result;
}

/**
 * Pipeline unificata Dry-Run / Execute per garantire aderenza totale tra anteprima e scritture reali.
 *
 * @param string $raw_json JSON in input.
 * @param array  $options  Opzioni.
 * @param bool   $write    False = Dry-Run senza scritture DB; True = applica su DB.
 * @return array<string, mixed>
 */
function uss_sport_json_run_pipeline( $raw_json, array $options, $write ) {
	$missing_mode = ( isset( $options['missing_mode'] ) && 'auto_create' === $options['missing_mode'] ) ? 'auto_create' : 'strict';

	$result = array(
		'ok'              => false,
		'executed'        => (bool) $write,
		'missing_mode'    => $missing_mode,
		'blocking_errors' => array(),
		'warnings'        => array(),
		'counts'          => array(
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'total'     => 0,
		),
		'plan'            => array(),
		'cache_version'   => uss_sport_get_cache_version(),
	);

	$raw_json = trim( (string) $raw_json );
	// Rimuove eventuale BOM UTF-8 incollato dall'utente.
	$raw_json = preg_replace( '/^\xEF\xBB\xBF/', '', $raw_json );

	if ( '' === $raw_json ) {
		$result['blocking_errors'][] = 'Il contenuto JSON è vuoto.';
		return $result;
	}

	$data = json_decode( $raw_json, true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
		$result['blocking_errors'][] = 'JSON non valido: ' . json_last_error_msg();
		return $result;
	}

	if ( empty( $data['schema_version'] ) || (string) $data['schema_version'] !== USS_SPORT_JSON_SCHEMA_VERSION ) {
		$got = isset( $data['schema_version'] ) ? (string) $data['schema_version'] : '(mancante)';
		$result['blocking_errors'][] = sprintf(
			'Versione schema non supportata (%s). Attesa schema_version "%s".',
			$got,
			USS_SPORT_JSON_SCHEMA_VERSION
		);
		return $result;
	}

	$reg                   = uss_sport_json_build_registry();
	$is_full_replace_scope = ( isset( $data['export_scope'] ) && 'all' === (string) $data['export_scope'] );
	$allowed_roles         = array_keys( uss_sport_get_staff_roles( false ) );
	$allowed_status = array_keys( uss_sport_get_match_statuses( false ) );
	$allowed_c_stat = array_keys( uss_sport_get_competition_statuses( false ) );
	$allowed_c_type = array_keys( uss_sport_get_competition_types() );
	$allowed_modes  = array_keys( uss_sport_get_standings_modes() );
	$allowed_tbs    = array_keys( uss_sport_get_tiebreaker_modes() );

	$add_plan = function ( $section, $label, $action, $existing_id = 0, $changed_fields = array(), $item_warnings = array() ) use ( &$result ) {
		if ( ! isset( $result['counts'][ $action ] ) ) {
			$result['counts'][ $action ] = 0;
		}
		$result['counts'][ $action ]++;
		$result['counts']['total']++;
		$result['plan'][] = array(
			'section'        => $section,
			'label'          => $label,
			'action'         => $action,
			'existing_id'    => (int) $existing_id,
			'changed_fields' => $changed_fields,
			'warnings'       => $item_warnings,
		);
	};

	$alloc_virtual_id = function () use ( &$reg ) {
		return $reg['next_virtual_id']--;
	};

	// Helper auto-creazione entità mancanti (in strict restituisce 0 e registra errore bloccante).
	$ensure_season = function ( $ref, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		if ( is_null( $ref ) || '' === $ref ) {
			return 0;
		}
		$id = uss_sport_json_resolve_ref( $reg['seasons'], $ref );
		if ( $id ) {
			return $id;
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: stagione "%s" non trovata (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		if ( $write ) {
			$inserted = wp_insert_term( $label, 'uss_season', array( 'slug' => $slug ) );
			if ( is_wp_error( $inserted ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione stagione "%s": %s', $context_label, $label, $inserted->get_error_message() );
				return 0;
			}
			$new_id = (int) $inserted['term_id'];
			$term   = get_term( $new_id, 'uss_season' );
			$slug   = ( $term && ! is_wp_error( $term ) ) ? $term->slug : $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		uss_sport_json_reg_add_term( $reg['seasons'], array( 'id' => $new_id, 'slug' => $slug, 'name' => $label ) );
		$add_plan( 'seasons (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return $new_id;
	};

	$ensure_competition = function ( $ref, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		if ( is_null( $ref ) || '' === $ref ) {
			return 0;
		}
		$id = uss_sport_json_resolve_ref( $reg['competitions'], $ref );
		if ( $id ) {
			return $id;
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: competizione "%s" non trovata (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		if ( $write ) {
			$inserted = wp_insert_term( $label, 'uss_competition', array( 'slug' => $slug ) );
			if ( is_wp_error( $inserted ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione competizione "%s": %s', $context_label, $label, $inserted->get_error_message() );
				return 0;
			}
			$new_id = (int) $inserted['term_id'];
			update_term_meta( $new_id, 'comp_status', 'in_corso' );
			update_term_meta( $new_id, 'comp_hidden', '0' );
			update_term_meta( $new_id, 'comp_type', 'campionato' );
			update_term_meta( $new_id, 'comp_standings_mode', 'auto' );
			update_term_meta( $new_id, 'comp_has_standings', '1' );
			$term = get_term( $new_id, 'uss_competition' );
			$slug = ( $term && ! is_wp_error( $term ) ) ? $term->slug : $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		uss_sport_json_reg_add_term(
			$reg['competitions'],
			array(
				'id'               => $new_id,
				'slug'             => $slug,
				'name'             => $label,
				'parent_id'        => 0,
				'season_id'        => 0,
				'status'           => 'in_corso',
				'hidden'           => false,
				'type'             => 'campionato',
				'standings_mode'   => 'auto',
				'tiebreaker'       => uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' ),
				'sort_order'       => 0,
				'adjustments'      => array(),
				'manual_standings' => array(),
			)
		);
		$add_plan( 'competitions (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return $new_id;
	};

	$ensure_venue = function ( $ref, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		if ( is_null( $ref ) || '' === $ref ) {
			return 0;
		}
		$id = uss_sport_json_resolve_ref( $reg['venues'], $ref, 'venues' );
		if ( $id ) {
			return $id;
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: campo "%s" non trovato (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		if ( $write ) {
			$inserted = wp_insert_term( $label, 'uss_venue', array( 'slug' => $slug ) );
			if ( is_wp_error( $inserted ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione campo "%s": %s', $context_label, $label, $inserted->get_error_message() );
				return 0;
			}
			$new_id = (int) $inserted['term_id'];
			$term   = get_term( $new_id, 'uss_venue' );
			$slug   = ( $term && ! is_wp_error( $term ) ) ? $term->slug : $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		uss_sport_json_reg_add_term(
			$reg['venues'],
			array( 'id' => $new_id, 'slug' => $slug, 'name' => $label, 'address' => '', 'lat' => '', 'lng' => '', 'map_embed' => '', 'notes' => '' )
		);
		$add_plan( 'venues (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return $new_id;
	};

	$ensure_team = function ( $ref, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		if ( is_null( $ref ) || '' === $ref ) {
			return 0;
		}
		$id = uss_sport_json_resolve_ref( $reg['teams'], $ref );
		if ( $id ) {
			return $id;
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: squadra "%s" non trovata (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		if ( $write ) {
			$new_id = wp_insert_post(
				array(
					'post_type'   => 'uss_team',
					'post_title'  => $label,
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $new_id ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione squadra "%s": %s', $context_label, $label, $new_id->get_error_message() );
				return 0;
			}
			$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		uss_sport_json_reg_add_term(
			$reg['teams'],
			array( 'id' => (int) $new_id, 'slug' => $slug, 'name' => $label, 'short_name' => '', 'colors' => '', 'competition_ids' => array() )
		);
		$add_plan( 'teams (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return (int) $new_id;
	};

	$ensure_player = function ( $ref, $player_name_hint, $team_id, $jersey, $role_hint, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		$id = uss_sport_json_resolve_player_ref( $reg['players'], $ref, $team_id );
		if ( $id ) {
			return $id;
		}
		if ( ! $id && '' !== $player_name_hint ) {
			$id = uss_sport_json_resolve_player_ref( $reg['players'], $player_name_hint, $team_id );
			if ( $id ) {
				return $id;
			}
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = '' !== trim( (string) $player_name_hint )
			? trim( (string) $player_name_hint )
			: ( $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref ) );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: giocatore "%s" non trovato (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug         = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		$inferred     = ( $role_hint >= 1 && $role_hint <= 5 ) ? $role_hint : uss_sport_infer_role_from_number( $jersey );
		$init_teams   = $team_id > 0 ? array( (int) $team_id ) : array();
		if ( $write ) {
			$new_id = wp_insert_post(
				array(
					'post_type'   => 'uss_player',
					'post_title'  => $label,
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $new_id ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione giocatore "%s": %s', $context_label, $label, $new_id->get_error_message() );
				return 0;
			}
			update_post_meta( $new_id, '_uss_role', (string) $inferred );
			update_post_meta( $new_id, '_uss_default_number', substr( trim( (string) $jersey ), 0, 10 ) );
			update_post_meta( $new_id, '_uss_team_ids', $init_teams );
			$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		$entry = array(
			'id'             => (int) $new_id,
			'slug'           => $slug,
			'name'           => $label,
			'role'           => $inferred,
			'default_number' => substr( trim( (string) $jersey ), 0, 10 ),
			'team_ids'       => $init_teams,
		);
		$reg['players']['by_id'][ (int) $new_id ]        = $entry;
		$reg['players']['by_slug'][ strtolower( $slug ) ] = (int) $new_id;
		$nkey                                            = uss_sport_normalize_key( $label );
		if ( '' !== $nkey ) {
			$reg['players']['by_name'][ $nkey ][] = (int) $new_id;
		}
		$add_plan( 'players (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return (int) $new_id;
	};

	$ensure_staff = function ( $ref, $team_id, $context_label ) use ( &$reg, $missing_mode, $write, &$result, $add_plan, $alloc_virtual_id ) {
		if ( is_null( $ref ) || '' === $ref ) {
			return 0;
		}
		$id = uss_sport_json_resolve_ref( $reg['staff'], $ref );
		if ( $id ) {
			return $id;
		}
		$parsed = uss_sport_json_parse_ref( $ref );
		$label  = $parsed && '' !== $parsed['name'] ? $parsed['name'] : ( $parsed ? $parsed['slug'] : (string) $ref );
		if ( 'auto_create' !== $missing_mode || '' === $label ) {
			$result['blocking_errors'][] = sprintf( '%s: membro staff "%s" non trovato (modalità rigorosa).', $context_label, $label );
			return 0;
		}
		$slug       = ( $parsed && '' !== $parsed['slug'] ) ? $parsed['slug'] : sanitize_title( $label );
		$init_teams = $team_id > 0 ? array( (int) $team_id ) : array();
		if ( $write ) {
			$new_id = wp_insert_post(
				array(
					'post_type'   => 'uss_staff',
					'post_title'  => $label,
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $new_id ) ) {
				$result['blocking_errors'][] = sprintf( '%s: errore creazione staff "%s": %s', $context_label, $label, $new_id->get_error_message() );
				return 0;
			}
			update_post_meta( $new_id, '_uss_staff_role', 'dirigente' );
			update_post_meta( $new_id, '_uss_team_ids', $init_teams );
			$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
		} else {
			$new_id = $alloc_virtual_id();
		}
		uss_sport_json_reg_add_term(
			$reg['staff'],
			array( 'id' => (int) $new_id, 'slug' => $slug, 'name' => $label, 'role' => 'dirigente', 'team_ids' => $init_teams )
		);
		$add_plan( 'staff (auto)', $label, 'create', $new_id, array( 'auto_create' ) );
		return (int) $new_id;
	};

	/* ----------------------------------------------------------------------
	   SEZIONE 1: STAGIONI (seasons)
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['seasons'] ) && is_array( $data['seasons'] ) ) {
		foreach ( $data['seasons'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "seasons[{$idx}]: elemento non valido.";
				continue;
			}
			$existing_id = uss_sport_json_resolve_ref( $reg['seasons'], $item );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "seasons[{$idx}]: 'name' obbligatorio per creare una nuova stagione.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				if ( $write ) {
					$ins = wp_insert_term( $name, 'uss_season', array( 'slug' => $slug ) );
					if ( is_wp_error( $ins ) ) {
						$result['blocking_errors'][] = "seasons[{$idx}]: " . $ins->get_error_message();
						continue;
					}
					$new_id = (int) $ins['term_id'];
					$t      = get_term( $new_id, 'uss_season' );
					$slug   = ( $t && ! is_wp_error( $t ) ) ? $t->slug : $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}
				uss_sport_json_reg_add_term( $reg['seasons'], array( 'id' => $new_id, 'slug' => $slug, 'name' => $name ) );
				$add_plan( 'seasons', $name, 'create', $new_id, array( 'name', 'slug' ) );
			} else {
				$cur     = $reg['seasons']['by_id'][ $existing_id ];
				$changed = array();
				$new_n   = '' !== $name ? $name : $cur['name'];
				$new_s   = '' !== $slug ? $slug : $cur['slug'];
				if ( $new_n !== $cur['name'] ) {
					$changed[] = 'name';
				}
				if ( $new_s !== $cur['slug'] ) {
					$changed[] = 'slug';
				}
				if ( ! empty( $changed ) && $write ) {
					wp_update_term( $existing_id, 'uss_season', array( 'name' => $new_n, 'slug' => $new_s ) );
					$cur['name'] = $new_n;
					$cur['slug'] = $new_s;
					uss_sport_json_reg_add_term( $reg['seasons'], $cur );
				}
				$add_plan( 'seasons', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 2: COMPETIZIONI (competitions) — padri prima dei figli
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['competitions'] ) && is_array( $data['competitions'] ) ) {
		$comp_items = array_values( $data['competitions'] );
		// Ordina: senza parent prima, con parent dopo (preserva ordine relativo).
		usort(
			$comp_items,
			function ( $a, $b ) {
				$pa = ( is_array( $a ) && ! empty( $a['parent'] ) ) ? 1 : 0;
				$pb = ( is_array( $b ) && ! empty( $b['parent'] ) ) ? 1 : 0;
				return $pa - $pb;
			}
		);

		$pending_adjustments = array();

		foreach ( $comp_items as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "competitions[{$idx}]: elemento non valido.";
				continue;
			}
			$existing_id = uss_sport_json_resolve_ref( $reg['competitions'], $item );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';

			$parent_id = null;
			if ( array_key_exists( 'parent', $item ) ) {
				if ( empty( $item['parent'] ) ) {
					$parent_id = 0;
				} else {
					$parent_id = $ensure_competition( $item['parent'], "competitions[{$idx}].parent" );
				}
			}

			$season_id = null;
			if ( array_key_exists( 'season', $item ) ) {
				if ( empty( $item['season'] ) ) {
					$season_id = 0;
				} else {
					$season_id = $ensure_season( $item['season'], "competitions[{$idx}].season" );
				}
			}

			// Validazione enum opzionali
			if ( isset( $item['status'] ) && ! in_array( (string) $item['status'], $allowed_c_stat, true ) ) {
				$result['blocking_errors'][] = sprintf( 'competitions[%d]: status "%s" non valido.', $idx, (string) $item['status'] );
				continue;
			}
			if ( isset( $item['type'] ) && ! in_array( (string) $item['type'], $allowed_c_type, true ) ) {
				$result['blocking_errors'][] = sprintf( 'competitions[%d]: type "%s" non valido.', $idx, (string) $item['type'] );
				continue;
			}
			if ( isset( $item['standings_mode'] ) && ! in_array( (string) $item['standings_mode'], $allowed_modes, true ) ) {
				$result['blocking_errors'][] = sprintf( 'competitions[%d]: standings_mode "%s" non valido.', $idx, (string) $item['standings_mode'] );
				continue;
			}
			if ( isset( $item['tiebreaker'] ) && ! in_array( (string) $item['tiebreaker'], $allowed_tbs, true ) ) {
				$result['blocking_errors'][] = sprintf( 'competitions[%d]: tiebreaker "%s" non valido.', $idx, (string) $item['tiebreaker'] );
				continue;
			}

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "competitions[{$idx}]: 'name' obbligatorio in creazione.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				$meta_new = array(
					'parent_id'      => ( null !== $parent_id ) ? (int) $parent_id : 0,
					'season_id'      => ( null !== $season_id ) ? (int) $season_id : 0,
					'status'         => isset( $item['status'] ) ? (string) $item['status'] : 'in_corso',
					'hidden'         => ! empty( $item['hidden'] ),
					'type'           => isset( $item['type'] ) ? (string) $item['type'] : 'campionato',
					'standings_mode' => isset( $item['standings_mode'] ) ? (string) $item['standings_mode'] : 'auto',
					'tiebreaker'     => isset( $item['tiebreaker'] ) ? (string) $item['tiebreaker'] : uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' ),
					'sort_order'     => isset( $item['sort_order'] ) ? (int) $item['sort_order'] : 0,
				);

				if ( $write ) {
					$ins = wp_insert_term(
						$name,
						'uss_competition',
						array(
							'slug'   => $slug,
							'parent' => max( 0, $meta_new['parent_id'] ),
						)
					);
					if ( is_wp_error( $ins ) ) {
						$result['blocking_errors'][] = "competitions[{$idx}]: " . $ins->get_error_message();
						continue;
					}
					$new_id = (int) $ins['term_id'];
					update_term_meta( $new_id, 'comp_status', $meta_new['status'] );
					update_term_meta( $new_id, 'comp_hidden', $meta_new['hidden'] ? '1' : '0' );
					update_term_meta( $new_id, 'comp_season_id', max( 0, $meta_new['season_id'] ) );
					update_term_meta( $new_id, 'comp_type', $meta_new['type'] );
					update_term_meta( $new_id, 'comp_standings_mode', $meta_new['standings_mode'] );
					update_term_meta( $new_id, 'comp_has_standings', ( 'none' !== $meta_new['standings_mode'] ) ? '1' : '0' );
					update_term_meta( $new_id, 'comp_tiebreaker', $meta_new['tiebreaker'] );
					update_term_meta( $new_id, 'comp_sort_order', $meta_new['sort_order'] );
					$t    = get_term( $new_id, 'uss_competition' );
					$slug = ( $t && ! is_wp_error( $t ) ) ? $t->slug : $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}

				uss_sport_json_reg_add_term(
					$reg['competitions'],
					array_merge(
						array(
							'id'               => $new_id,
							'slug'             => $slug,
							'name'             => $name,
							'adjustments'      => array(),
							'manual_standings' => array(),
						),
						$meta_new
					)
				);
				$add_plan( 'competitions', $name, 'create', $new_id, array( 'name', 'meta' ) );
				$target_comp_id = $new_id;
			} else {
				$cur     = $reg['competitions']['by_id'][ $existing_id ];
				$changed = array();

				$new_n   = '' !== $name ? $name : $cur['name'];
				$new_s   = '' !== $slug ? $slug : $cur['slug'];
				$new_par = ( null !== $parent_id ) ? (int) $parent_id : $cur['parent_id'];
				$new_sea = ( null !== $season_id ) ? (int) $season_id : $cur['season_id'];
				$new_st  = isset( $item['status'] ) ? (string) $item['status'] : $cur['status'];
				$new_hid = array_key_exists( 'hidden', $item ) ? ! empty( $item['hidden'] ) : $cur['hidden'];
				$new_typ = isset( $item['type'] ) ? (string) $item['type'] : $cur['type'];
				$new_mod = isset( $item['standings_mode'] ) ? (string) $item['standings_mode'] : $cur['standings_mode'];
				$new_tb  = isset( $item['tiebreaker'] ) ? (string) $item['tiebreaker'] : $cur['tiebreaker'];
				$new_ord = array_key_exists( 'sort_order', $item ) ? (int) $item['sort_order'] : $cur['sort_order'];

				if ( $new_n !== $cur['name'] ) { $changed[] = 'name'; }
				if ( $new_s !== $cur['slug'] ) { $changed[] = 'slug'; }
				if ( $new_par !== $cur['parent_id'] ) { $changed[] = 'parent'; }
				if ( $new_sea !== $cur['season_id'] ) { $changed[] = 'season'; }
				if ( $new_st !== $cur['status'] ) { $changed[] = 'status'; }
				if ( $new_hid !== $cur['hidden'] ) { $changed[] = 'hidden'; }
				if ( $new_typ !== $cur['type'] ) { $changed[] = 'type'; }
				if ( $new_mod !== $cur['standings_mode'] ) { $changed[] = 'standings_mode'; }
				if ( $new_tb !== $cur['tiebreaker'] ) { $changed[] = 'tiebreaker'; }
				if ( $new_ord !== $cur['sort_order'] ) { $changed[] = 'sort_order'; }

				if ( ! empty( $changed ) && $write ) {
					wp_update_term( $existing_id, 'uss_competition', array( 'name' => $new_n, 'slug' => $new_s, 'parent' => max( 0, $new_par ) ) );
					update_term_meta( $existing_id, 'comp_status', $new_st );
					update_term_meta( $existing_id, 'comp_hidden', $new_hid ? '1' : '0' );
					update_term_meta( $existing_id, 'comp_season_id', max( 0, $new_sea ) );
					update_term_meta( $existing_id, 'comp_type', $new_typ );
					update_term_meta( $existing_id, 'comp_standings_mode', $new_mod );
					update_term_meta( $existing_id, 'comp_has_standings', ( 'none' !== $new_mod ) ? '1' : '0' );
					update_term_meta( $existing_id, 'comp_tiebreaker', $new_tb );
					update_term_meta( $existing_id, 'comp_sort_order', $new_ord );
				}

				$cur['name']           = $new_n;
				$cur['slug']           = $new_s;
				$cur['parent_id']      = $new_par;
				$cur['season_id']      = $new_sea;
				$cur['status']         = $new_st;
				$cur['hidden']         = $new_hid;
				$cur['type']           = $new_typ;
				$cur['standings_mode'] = $new_mod;
				$cur['tiebreaker']     = $new_tb;
				$cur['sort_order']     = $new_ord;
				uss_sport_json_reg_add_term( $reg['competitions'], $cur );

				$add_plan( 'competitions', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
				$target_comp_id = $existing_id;
			}

			if ( ! empty( $item['adjustments'] ) && is_array( $item['adjustments'] ) ) {
				$pending_adjustments[] = array(
					'comp_id' => $target_comp_id,
					'label'   => $name ?: $slug,
					'rows'    => $item['adjustments'],
				);
			}
		}
	} else {
		$pending_adjustments = array();
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 3: CAMPI / PALESTRE (venues) — verifica rigorosa map_embed
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['venues'] ) && is_array( $data['venues'] ) ) {
		foreach ( $data['venues'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "venues[{$idx}]: elemento non valido.";
				continue;
			}
			$existing_id = uss_sport_json_resolve_ref( $reg['venues'], $item, 'venues' );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';
			$vname_label = $name ?: ( $existing_id ? $reg['venues']['by_id'][ $existing_id ]['name'] : "venues[{$idx}]" );

			// Controllo sicurezza whitelist su map_embed
			$clean_iframe = null;
			if ( array_key_exists( 'map_embed', $item ) ) {
				$raw_map = trim( (string) $item['map_embed'] );
				if ( '' === $raw_map ) {
					$clean_iframe = '';
				} else {
					$sanitized = uss_sport_sanitize_map_iframe( $raw_map, $vname_label );
					if ( '' === $sanitized ) {
						$result['blocking_errors'][] = sprintf(
							'venues[%d] (%s): map_embed rifiutato per sicurezza. Sono ammessi solo iframe/URL HTTPS Google Maps Embed (https://www.google.com/maps/embed...).',
							$idx,
							$vname_label
						);
						continue;
					}
					$clean_iframe = $sanitized;
				}
			}

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "venues[{$idx}]: 'name' obbligatorio per creare un nuovo campo.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				$v_addr  = isset( $item['address'] ) ? uss_sport_json_clean_text( $item['address'] ) : '';
				$v_lat   = isset( $item['lat'] ) ? trim( (string) $item['lat'] ) : '';
				$v_lng   = isset( $item['lng'] ) ? trim( (string) $item['lng'] ) : '';
				$v_map   = ( null !== $clean_iframe ) ? $clean_iframe : '';
				$v_notes = isset( $item['notes'] ) ? uss_sport_json_clean_text( $item['notes'] ) : '';

				if ( $write ) {
					$ins = wp_insert_term( $name, 'uss_venue', array( 'slug' => $slug ) );
					if ( is_wp_error( $ins ) ) {
						$result['blocking_errors'][] = "venues[{$idx}]: " . $ins->get_error_message();
						continue;
					}
					$new_id = (int) $ins['term_id'];
					update_term_meta( $new_id, 'venue_address', sanitize_text_field( $v_addr ) );
					update_term_meta( $new_id, 'venue_lat', sanitize_text_field( $v_lat ) );
					update_term_meta( $new_id, 'venue_lng', sanitize_text_field( $v_lng ) );
					update_term_meta( $new_id, 'venue_map_iframe', $v_map );
					update_term_meta( $new_id, 'venue_notes', sanitize_textarea_field( $v_notes ) );
					$t    = get_term( $new_id, 'uss_venue' );
					$slug = ( $t && ! is_wp_error( $t ) ) ? $t->slug : $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}

				uss_sport_json_reg_add_term(
					$reg['venues'],
					array(
						'id'        => $new_id,
						'slug'      => $slug,
						'name'      => $name,
						'address'   => $v_addr,
						'lat'       => $v_lat,
						'lng'       => $v_lng,
						'map_embed' => $v_map,
						'notes'     => $v_notes,
					)
				);
				$add_plan( 'venues', $name, 'create', $new_id, array( 'name', 'meta' ) );
			} else {
				$cur     = $reg['venues']['by_id'][ $existing_id ];
				$changed = array();
				$new_n   = '' !== $name ? $name : $cur['name'];
				$new_s   = '' !== $slug ? $slug : $cur['slug'];
				$v_addr  = array_key_exists( 'address', $item ) ? uss_sport_json_clean_text( $item['address'] ) : $cur['address'];
				$v_lat   = array_key_exists( 'lat', $item ) ? trim( (string) $item['lat'] ) : $cur['lat'];
				$v_lng   = array_key_exists( 'lng', $item ) ? trim( (string) $item['lng'] ) : $cur['lng'];
				$v_map   = ( null !== $clean_iframe ) ? $clean_iframe : $cur['map_embed'];
				$v_notes = array_key_exists( 'notes', $item ) ? uss_sport_json_clean_text( $item['notes'] ) : $cur['notes'];

				if ( $new_n !== $cur['name'] ) { $changed[] = 'name'; }
				if ( $new_s !== $cur['slug'] ) { $changed[] = 'slug'; }
				if ( $v_addr !== $cur['address'] ) { $changed[] = 'address'; }
				if ( $v_lat !== $cur['lat'] ) { $changed[] = 'lat'; }
				if ( $v_lng !== $cur['lng'] ) { $changed[] = 'lng'; }
				if ( uss_sport_json_extract_iframe_src( $v_map ) !== uss_sport_json_extract_iframe_src( $cur['map_embed'] ) ) {
					$changed[] = 'map_embed';
				}
				if ( $v_notes !== $cur['notes'] ) { $changed[] = 'notes'; }

				if ( ! empty( $changed ) && $write ) {
					wp_update_term( $existing_id, 'uss_venue', array( 'name' => $new_n, 'slug' => $new_s ) );
					update_term_meta( $existing_id, 'venue_address', sanitize_text_field( $v_addr ) );
					update_term_meta( $existing_id, 'venue_lat', sanitize_text_field( $v_lat ) );
					update_term_meta( $existing_id, 'venue_lng', sanitize_text_field( $v_lng ) );
					update_term_meta( $existing_id, 'venue_map_iframe', $v_map );
					update_term_meta( $existing_id, 'venue_notes', sanitize_textarea_field( $v_notes ) );
				}

				$cur['name']      = $new_n;
				$cur['slug']      = $new_s;
				$cur['address']   = $v_addr;
				$cur['lat']       = $v_lat;
				$cur['lng']       = $v_lng;
				$cur['map_embed'] = $v_map;
				$cur['notes']     = $v_notes;
				uss_sport_json_reg_add_term( $reg['venues'], $cur );

				$add_plan( 'venues', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 4: SQUADRE (teams)
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['teams'] ) && is_array( $data['teams'] ) ) {
		foreach ( $data['teams'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "teams[{$idx}]: elemento non valido.";
				continue;
			}
			$existing_id = uss_sport_json_resolve_ref( $reg['teams'], $item );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';

			$comp_ids = null;
			if ( array_key_exists( 'competitions', $item ) && is_array( $item['competitions'] ) ) {
				$comp_ids = array();
				foreach ( $item['competitions'] as $cref ) {
					$cid = $ensure_competition( $cref, "teams[{$idx}].competitions" );
					if ( $cid ) {
						$comp_ids[] = $cid;
					}
				}
				$comp_ids = uss_sport_json_sorted_ids( $comp_ids );
			}

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "teams[{$idx}]: 'name' obbligatorio per creare una nuova squadra.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				$short  = isset( $item['short_name'] ) ? uss_sport_json_clean_text( $item['short_name'] ) : '';
				$colors = isset( $item['colors'] ) ? uss_sport_json_clean_text( $item['colors'] ) : '';
				$c_ids  = ( null !== $comp_ids ) ? $comp_ids : array();

				if ( $write ) {
					$new_id = wp_insert_post(
						array(
							'post_type'   => 'uss_team',
							'post_title'  => $name,
							'post_name'   => $slug,
							'post_status' => 'publish',
						),
						true
					);
					if ( is_wp_error( $new_id ) ) {
						$result['blocking_errors'][] = "teams[{$idx}]: " . $new_id->get_error_message();
						continue;
					}
					update_post_meta( $new_id, '_uss_team_short', sanitize_text_field( $short ) );
					update_post_meta( $new_id, '_uss_team_colors', sanitize_text_field( $colors ) );
					if ( ! empty( $c_ids ) ) {
						wp_set_object_terms( $new_id, array_filter( $c_ids, function ( $v ) { return $v > 0; } ), 'uss_competition', false );
					}
					$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}

				uss_sport_json_reg_add_term(
					$reg['teams'],
					array(
						'id'              => (int) $new_id,
						'slug'            => $slug,
						'name'            => $name,
						'short_name'      => $short,
						'colors'          => $colors,
						'competition_ids' => $c_ids,
					)
				);
				$add_plan( 'teams', $name, 'create', $new_id, array( 'name', 'meta' ) );
			} else {
				$cur     = $reg['teams']['by_id'][ $existing_id ];
				$changed = array();
				$new_n   = '' !== $name ? $name : $cur['name'];
				$new_s   = '' !== $slug ? $slug : $cur['slug'];
				$short   = array_key_exists( 'short_name', $item ) ? uss_sport_json_clean_text( $item['short_name'] ) : $cur['short_name'];
				$colors  = array_key_exists( 'colors', $item ) ? uss_sport_json_clean_text( $item['colors'] ) : $cur['colors'];
				$c_ids   = ( null !== $comp_ids )
					? ( $is_full_replace_scope ? $comp_ids : uss_sport_json_sorted_ids( array_merge( $cur['competition_ids'], $comp_ids ) ) )
					: $cur['competition_ids'];

				if ( $new_n !== $cur['name'] ) { $changed[] = 'name'; }
				if ( $new_s !== $cur['slug'] ) { $changed[] = 'slug'; }
				if ( $short !== $cur['short_name'] ) { $changed[] = 'short_name'; }
				if ( $colors !== $cur['colors'] ) { $changed[] = 'colors'; }
				if ( $c_ids !== $cur['competition_ids'] ) { $changed[] = 'competitions'; }

				if ( ! empty( $changed ) && $write ) {
					if ( $new_n !== $cur['name'] || $new_s !== $cur['slug'] ) {
						wp_update_post( array( 'ID' => $existing_id, 'post_title' => $new_n, 'post_name' => $new_s ) );
					}
					update_post_meta( $existing_id, '_uss_team_short', sanitize_text_field( $short ) );
					update_post_meta( $existing_id, '_uss_team_colors', sanitize_text_field( $colors ) );
					wp_set_object_terms( $existing_id, array_filter( $c_ids, function ( $v ) { return $v > 0; } ), 'uss_competition', false );
				}

				$cur['name']            = $new_n;
				$cur['slug']            = $new_s;
				$cur['short_name']      = $short;
				$cur['colors']          = $colors;
				$cur['competition_ids'] = $c_ids;
				uss_sport_json_reg_add_term( $reg['teams'], $cur );

				$add_plan( 'teams', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
			}
		}
	}

	// Applica eventuali adjustments sulle competizioni ora che le squadre sono state risolte/create.
	foreach ( $pending_adjustments as $adj_item ) {
		$cid       = $adj_item['comp_id'];
		$cur_comp  = isset( $reg['competitions']['by_id'][ $cid ] ) ? $reg['competitions']['by_id'][ $cid ] : null;
		$clean_adj = array();
		foreach ( $adj_item['rows'] as $arow ) {
			if ( ! is_array( $arow ) || empty( $arow['team'] ) ) {
				continue;
			}
			$tid = $ensure_team( $arow['team'], 'competitions(' . $adj_item['label'] . ').adjustments' );
			if ( ! $tid ) {
				continue;
			}
			$pts_adj = isset( $arow['pts_adj'] ) ? (int) $arow['pts_adj'] : 0;
			$note    = isset( $arow['note'] ) ? uss_sport_json_clean_text( $arow['note'] ) : '';
			if ( 0 !== $pts_adj || '' !== $note ) {
				$clean_adj[ $tid ] = array( 'pts_adj' => $pts_adj, 'note' => sanitize_text_field( $note ) );
			}
		}
		ksort( $clean_adj, SORT_NUMERIC );
		if ( $cur_comp && $clean_adj !== $cur_comp['adjustments'] ) {
			if ( $write && $cid > 0 ) {
				update_term_meta( $cid, 'comp_adjustments', $clean_adj );
			}
			$reg['competitions']['by_id'][ $cid ]['adjustments'] = $clean_adj;
			// Aggiorna l'ultima voce di piano relativa a questa competizione se segnata unchanged.
			for ( $pi = count( $result['plan'] ) - 1; $pi >= 0; $pi-- ) {
				if ( 'competitions' === $result['plan'][ $pi ]['section'] && (int) $result['plan'][ $pi ]['existing_id'] === $cid ) {
					if ( 'unchanged' === $result['plan'][ $pi ]['action'] ) {
						$result['plan'][ $pi ]['action'] = 'update';
						$result['counts']['unchanged']--;
						$result['counts']['update']++;
					}
					$result['plan'][ $pi ]['changed_fields'][] = 'adjustments';
					break;
				}
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 5: GIOCATORI (players)
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['players'] ) && is_array( $data['players'] ) ) {
		foreach ( $data['players'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "players[{$idx}]: elemento non valido.";
				continue;
			}
			$team_ids = null;
			if ( array_key_exists( 'teams', $item ) && is_array( $item['teams'] ) ) {
				$team_ids = array();
				foreach ( $item['teams'] as $tref ) {
					$tid = $ensure_team( $tref, "players[{$idx}].teams" );
					if ( $tid ) {
						$team_ids[] = $tid;
					}
				}
				$team_ids = uss_sport_json_sorted_ids( $team_ids );
			}

			$pref_team   = ( is_array( $team_ids ) && ! empty( $team_ids ) ) ? (int) $team_ids[0] : 0;
			$existing_id = uss_sport_json_resolve_player_ref( $reg['players'], $item, $pref_team );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';

			if ( array_key_exists( 'role', $item ) && '' !== $item['role'] && ! is_null( $item['role'] ) ) {
				$role_val = (int) $item['role'];
				if ( $role_val < 0 || $role_val > 5 ) {
					$result['blocking_errors'][] = sprintf( 'players[%d]: role (%d) deve essere compreso tra 0 e 5.', $idx, $role_val );
					continue;
				}
			} else {
				$role_val = null;
			}

			$def_num = array_key_exists( 'default_number', $item ) ? substr( trim( (string) $item['default_number'] ), 0, 10 ) : null;

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "players[{$idx}]: 'name' obbligatorio per creare un nuovo giocatore.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				$num_save  = ( null !== $def_num ) ? $def_num : '';
				$role_save = ( null !== $role_val ) ? $role_val : uss_sport_infer_role_from_number( $num_save );
				$t_save    = ( null !== $team_ids ) ? $team_ids : array();

				if ( $write ) {
					$new_id = wp_insert_post(
						array(
							'post_type'   => 'uss_player',
							'post_title'  => $name,
							'post_name'   => $slug,
							'post_status' => 'publish',
						),
						true
					);
					if ( is_wp_error( $new_id ) ) {
						$result['blocking_errors'][] = "players[{$idx}]: " . $new_id->get_error_message();
						continue;
					}
					update_post_meta( $new_id, '_uss_role', (string) $role_save );
					update_post_meta( $new_id, '_uss_default_number', sanitize_text_field( $num_save ) );
					update_post_meta( $new_id, '_uss_team_ids', array_filter( $t_save, function ( $v ) { return $v > 0; } ) );
					$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}

				$entry = array(
					'id'             => (int) $new_id,
					'slug'           => $slug,
					'name'           => $name,
					'role'           => $role_save,
					'default_number' => $num_save,
					'team_ids'       => $t_save,
				);
				$reg['players']['by_id'][ (int) $new_id ]        = $entry;
				$reg['players']['by_slug'][ strtolower( $slug ) ] = (int) $new_id;
				$nkey                                            = uss_sport_normalize_key( $name );
				if ( '' !== $nkey ) {
					$reg['players']['by_name'][ $nkey ][] = (int) $new_id;
				}
				$add_plan( 'players', $name, 'create', $new_id, array( 'name', 'role', 'teams' ) );
			} else {
				$cur       = $reg['players']['by_id'][ $existing_id ];
				$changed   = array();
				$new_n     = '' !== $name ? $name : $cur['name'];
				$new_s     = '' !== $slug ? $slug : $cur['slug'];
				$role_save = ( null !== $role_val ) ? $role_val : $cur['role'];
				$num_save  = ( null !== $def_num ) ? $def_num : $cur['default_number'];
				$t_save    = ( null !== $team_ids )
					? ( $is_full_replace_scope ? $team_ids : uss_sport_json_sorted_ids( array_merge( $cur['team_ids'], $team_ids ) ) )
					: $cur['team_ids'];

				if ( $new_n !== $cur['name'] ) { $changed[] = 'name'; }
				if ( $new_s !== $cur['slug'] ) { $changed[] = 'slug'; }
				if ( $role_save !== $cur['role'] ) { $changed[] = 'role'; }
				if ( $num_save !== $cur['default_number'] ) { $changed[] = 'default_number'; }
				if ( $t_save !== $cur['team_ids'] ) { $changed[] = 'teams'; }

				if ( ! empty( $changed ) && $write ) {
					if ( $new_n !== $cur['name'] || $new_s !== $cur['slug'] ) {
						wp_update_post( array( 'ID' => $existing_id, 'post_title' => $new_n, 'post_name' => $new_s ) );
					}
					update_post_meta( $existing_id, '_uss_role', (string) $role_save );
					update_post_meta( $existing_id, '_uss_default_number', sanitize_text_field( $num_save ) );
					update_post_meta( $existing_id, '_uss_team_ids', array_filter( $t_save, function ( $v ) { return $v > 0; } ) );
				}

				$cur['name']           = $new_n;
				$cur['slug']           = $new_s;
				$cur['role']           = $role_save;
				$cur['default_number'] = $num_save;
				$cur['team_ids']       = $t_save;
				$reg['players']['by_id'][ $existing_id ] = $cur;

				$add_plan( 'players', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 6: STAFF TECNICO (staff)
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['staff'] ) && is_array( $data['staff'] ) ) {
		foreach ( $data['staff'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "staff[{$idx}]: elemento non valido.";
				continue;
			}
			$existing_id = uss_sport_json_resolve_ref( $reg['staff'], $item );
			$name        = isset( $item['name'] ) ? uss_sport_json_clean_text( $item['name'] ) : '';
			$slug        = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';

			if ( isset( $item['role'] ) && '' !== (string) $item['role'] && ! in_array( (string) $item['role'], $allowed_roles, true ) ) {
				$result['blocking_errors'][] = sprintf( 'staff[%d]: role "%s" non valido.', $idx, (string) $item['role'] );
				continue;
			}

			$team_ids = null;
			if ( array_key_exists( 'teams', $item ) && is_array( $item['teams'] ) ) {
				$team_ids = array();
				foreach ( $item['teams'] as $tref ) {
					$tid = $ensure_team( $tref, "staff[{$idx}].teams" );
					if ( $tid ) {
						$team_ids[] = $tid;
					}
				}
				$team_ids = uss_sport_json_sorted_ids( $team_ids );
			}

			if ( ! $existing_id ) {
				if ( '' === $name ) {
					$result['blocking_errors'][] = "staff[{$idx}]: 'name' obbligatorio in creazione.";
					continue;
				}
				if ( '' === $slug ) {
					$slug = sanitize_title( $name );
				}
				$s_role = isset( $item['role'] ) ? (string) $item['role'] : 'dirigente';
				$t_save = ( null !== $team_ids ) ? $team_ids : array();

				if ( $write ) {
					$new_id = wp_insert_post(
						array(
							'post_type'   => 'uss_staff',
							'post_title'  => $name,
							'post_name'   => $slug,
							'post_status' => 'publish',
						),
						true
					);
					if ( is_wp_error( $new_id ) ) {
						$result['blocking_errors'][] = "staff[{$idx}]: " . $new_id->get_error_message();
						continue;
					}
					update_post_meta( $new_id, '_uss_staff_role', sanitize_key( $s_role ) );
					update_post_meta( $new_id, '_uss_team_ids', array_filter( $t_save, function ( $v ) { return $v > 0; } ) );
					$slug = get_post_field( 'post_name', $new_id ) ?: $slug;
				} else {
					$new_id = $alloc_virtual_id();
				}

				uss_sport_json_reg_add_term(
					$reg['staff'],
					array( 'id' => (int) $new_id, 'slug' => $slug, 'name' => $name, 'role' => $s_role, 'team_ids' => $t_save )
				);
				$add_plan( 'staff', $name, 'create', $new_id, array( 'name', 'role' ) );
			} else {
				$cur     = $reg['staff']['by_id'][ $existing_id ];
				$changed = array();
				$new_n   = '' !== $name ? $name : $cur['name'];
				$new_s   = '' !== $slug ? $slug : $cur['slug'];
				$s_role  = array_key_exists( 'role', $item ) ? (string) $item['role'] : $cur['role'];
				$t_save  = ( null !== $team_ids )
					? ( $is_full_replace_scope ? $team_ids : uss_sport_json_sorted_ids( array_merge( $cur['team_ids'], $team_ids ) ) )
					: $cur['team_ids'];

				if ( $new_n !== $cur['name'] ) { $changed[] = 'name'; }
				if ( $new_s !== $cur['slug'] ) { $changed[] = 'slug'; }
				if ( $s_role !== $cur['role'] ) { $changed[] = 'role'; }
				if ( $t_save !== $cur['team_ids'] ) { $changed[] = 'teams'; }

				if ( ! empty( $changed ) && $write ) {
					if ( $new_n !== $cur['name'] || $new_s !== $cur['slug'] ) {
						wp_update_post( array( 'ID' => $existing_id, 'post_title' => $new_n, 'post_name' => $new_s ) );
					}
					update_post_meta( $existing_id, '_uss_staff_role', sanitize_key( $s_role ) );
					update_post_meta( $existing_id, '_uss_team_ids', array_filter( $t_save, function ( $v ) { return $v > 0; } ) );
				}

				$cur['name']     = $new_n;
				$cur['slug']     = $new_s;
				$cur['role']     = $s_role;
				$cur['team_ids'] = $t_save;
				uss_sport_json_reg_add_term( $reg['staff'], $cur );

				$add_plan( 'staff', $new_n, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed );
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 7: PARTITE (matches) — single or multi-match upsert idempotente
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['matches'] ) && is_array( $data['matches'] ) ) {
		foreach ( $data['matches'] as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$result['blocking_errors'][] = "matches[{$idx}]: elemento non valido.";
				continue;
			}

			$ctx_label     = "matches[{$idx}]";
			$item_warnings = array();

			// Risoluzione squadre Casa / Ospite.
			$home_id = isset( $item['home_team'] ) ? $ensure_team( $item['home_team'], $ctx_label . '.home_team' ) : 0;
			$away_id = isset( $item['away_team'] ) ? $ensure_team( $item['away_team'], $ctx_label . '.away_team' ) : 0;

			// Risoluzione partita esistente in ordine: id -> external_key -> slug -> tupla (data + casa + ospite + comp).
			$existing_id = 0;
			if ( ! empty( $item['id'] ) ) {
				$mid_cand = absint( $item['id'] );
				if ( isset( $reg['matches']['by_id'][ $mid_cand ] ) ) {
					$existing_id = $mid_cand;
				}
			}
			$ext_key_in = isset( $item['external_key'] ) ? trim( sanitize_text_field( (string) $item['external_key'] ) ) : '';
			if ( ! $existing_id && '' !== $ext_key_in ) {
				$ekey_l = strtolower( $ext_key_in );
				if ( isset( $reg['matches']['by_ext'][ $ekey_l ] ) ) {
					$existing_id = (int) $reg['matches']['by_ext'][ $ekey_l ];
				}
			}
			$slug_in = isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '';
			if ( ! $existing_id && '' !== $slug_in ) {
				$s_l = strtolower( $slug_in );
				if ( isset( $reg['matches']['by_slug'][ $s_l ] ) ) {
					$existing_id = (int) $reg['matches']['by_slug'][ $s_l ];
				}
			}

			// Data gara
			$parsed_date = '';
			if ( array_key_exists( 'date', $item ) && '' !== trim( (string) $item['date'] ) ) {
				$parsed_date = uss_sport_json_parse_datetime( $item['date'] );
				if ( '' === $parsed_date ) {
					$result['blocking_errors'][] = sprintf( '%s: data/ora "%s" non valida (atteso YYYY-MM-DD HH:MM).', $ctx_label, (string) $item['date'] );
					continue;
				}
			}

			// Competizione, Stagione, Campo
			$comp_id = null;
			if ( array_key_exists( 'competition', $item ) ) {
				$comp_id = ! empty( $item['competition'] ) ? $ensure_competition( $item['competition'], $ctx_label . '.competition' ) : 0;
			}
			$season_id = null;
			if ( array_key_exists( 'season', $item ) ) {
				$season_id = ! empty( $item['season'] ) ? $ensure_season( $item['season'], $ctx_label . '.season' ) : 0;
			}
			$venue_id = null;
			if ( array_key_exists( 'venue', $item ) ) {
				$venue_id = ! empty( $item['venue'] ) ? $ensure_venue( $item['venue'], $ctx_label . '.venue' ) : 0;
			}

			// Tuple match fallback
			if ( ! $existing_id && $parsed_date && $home_id && $away_id ) {
				$ymd       = substr( $parsed_date, 0, 10 );
				$cid_check = ( null !== $comp_id ) ? (int) $comp_id : 0;
				$tkey      = $ymd . '|' . $home_id . '|' . $away_id . '|' . $cid_check;
				$tkey_any  = $ymd . '|' . $home_id . '|' . $away_id . '|0';
				if ( isset( $reg['matches']['by_tuple'][ $tkey ] ) ) {
					$existing_id = (int) $reg['matches']['by_tuple'][ $tkey ];
				} elseif ( isset( $reg['matches']['by_tuple'][ $tkey_any ] ) ) {
					$existing_id = (int) $reg['matches']['by_tuple'][ $tkey_any ];
				}
			}

			$cur_match = $existing_id ? $reg['matches']['by_id'][ $existing_id ] : null;

			// Fallback squadre/data da match esistente in update parziale
			if ( $cur_match ) {
				if ( ! $home_id ) {
					$home_id = $cur_match['home_team_id'];
				}
				if ( ! $away_id ) {
					$away_id = $cur_match['away_team_id'];
				}
				if ( '' === $parsed_date ) {
					$parsed_date = $cur_match['date'];
				}
			}

			if ( ! $home_id || ! $away_id ) {
				if ( empty( $item['home_team'] ) && ! $home_id ) {
					$result['blocking_errors'][] = "{$ctx_label}: home_team obbligatoria.";
				}
				if ( empty( $item['away_team'] ) && ! $away_id ) {
					$result['blocking_errors'][] = "{$ctx_label}: away_team obbligatoria.";
				}
				continue;
			}
			if ( $home_id === $away_id ) {
				$result['blocking_errors'][] = "{$ctx_label}: home_team e away_team non possono coincidere.";
				continue;
			}
			if ( '' === $parsed_date ) {
				$result['blocking_errors'][] = "{$ctx_label}: 'date' obbligatoria per creare una partita.";
				continue;
			}

			// Stato gara
			$status_in = isset( $item['status'] ) ? sanitize_key( (string) $item['status'] ) : ( $cur_match ? $cur_match['status'] : 'scheduled' );
			if ( ! in_array( $status_in, $allowed_status, true ) ) {
				$result['blocking_errors'][] = sprintf( '%s: stato "%s" non valido.', $ctx_label, $status_in );
				continue;
			}

			// Titolo partita
			$home_name   = isset( $reg['teams']['by_id'][ $home_id ]['name'] ) ? $reg['teams']['by_id'][ $home_id ]['name'] : 'Casa';
			$away_name   = isset( $reg['teams']['by_id'][ $away_id ]['name'] ) ? $reg['teams']['by_id'][ $away_id ]['name'] : 'Ospite';
			$date_suffix = $parsed_date ? ' (' . date_i18n( 'd/m/Y', strtotime( $parsed_date ) ) . ')' : '';
			$auto_title  = $home_name . ' - ' . $away_name . $date_suffix;
			$title_save  = ( isset( $item['title'] ) && '' !== trim( (string) $item['title'] ) )
				? uss_sport_json_clean_text( $item['title'] )
				: ( $cur_match ? $cur_match['title'] : $auto_title );
			$slug_save   = '' !== $slug_in ? $slug_in : ( $cur_match ? $cur_match['slug'] : sanitize_title( $auto_title ) );

			$comp_save   = ( null !== $comp_id ) ? (int) $comp_id : ( $cur_match ? $cur_match['competition_id'] : 0 );
			$season_save = ( null !== $season_id ) ? (int) $season_id : ( $cur_match ? $cur_match['season_id'] : 0 );
			$venue_save  = ( null !== $venue_id ) ? (int) $venue_id : ( $cur_match ? $cur_match['venue_id'] : 0 );
			$round_save  = array_key_exists( 'round_label', $item ) ? uss_sport_json_clean_text( $item['round_label'] ) : ( $cur_match ? $cur_match['round_label'] : '' );
			$notes_save  = array_key_exists( 'notes', $item ) ? uss_sport_json_clean_text( $item['notes'] ) : ( $cur_match ? $cur_match['notes'] : '' );
			$ext_save    = '' !== $ext_key_in ? $ext_key_in : ( $cur_match ? $cur_match['external_key'] : '' );

			// Punteggio e Parziali
			$h_score_save = $cur_match ? (string) $cur_match['home_score'] : '';
			$a_score_save = $cur_match ? (string) $cur_match['away_score'] : '';
			$periods_save = uss_sport_json_normalize_periods( $cur_match ? $cur_match['periods'] : array() );

			if ( isset( $item['score'] ) && is_array( $item['score'] ) ) {
				$sc = $item['score'];
				if ( array_key_exists( 'home', $sc ) ) {
					$h_score_save = ( '' !== (string) $sc['home'] && ! is_null( $sc['home'] ) && is_numeric( $sc['home'] ) ) ? (string) max( 0, (int) $sc['home'] ) : '';
				}
				if ( array_key_exists( 'away', $sc ) ) {
					$a_score_save = ( '' !== (string) $sc['away'] && ! is_null( $sc['away'] ) && is_numeric( $sc['away'] ) ) ? (string) max( 0, (int) $sc['away'] ) : '';
				}
				if ( isset( $sc['periods'] ) && is_array( $sc['periods'] ) ) {
					foreach ( array( 'q1', 'q2', 'q3', 'q4', 'ot1', 'ot2', 'pens' ) as $pk ) {
						if ( array_key_exists( $pk, $sc['periods'] ) ) {
							$pair = $sc['periods'][ $pk ];
							if ( is_array( $pair ) && count( $pair ) >= 2 ) {
								$periods_save[ $pk . '_home' ] = ( '' !== (string) $pair[0] && ! is_null( $pair[0] ) && is_numeric( $pair[0] ) ) ? (string) max( 0, (int) $pair[0] ) : '';
								$periods_save[ $pk . '_away' ] = ( '' !== (string) $pair[1] && ! is_null( $pair[1] ) && is_numeric( $pair[1] ) ) ? (string) max( 0, (int) $pair[1] ) : '';
							} else {
								$periods_save[ $pk . '_home' ] = '';
								$periods_save[ $pk . '_away' ] = '';
							}
						} elseif ( array_key_exists( $pk . '_home', $sc['periods'] ) || array_key_exists( $pk . '_away', $sc['periods'] ) ) {
							$ph = isset( $sc['periods'][ $pk . '_home' ] ) ? $sc['periods'][ $pk . '_home' ] : '';
							$pa = isset( $sc['periods'][ $pk . '_away' ] ) ? $sc['periods'][ $pk . '_away' ] : '';
							$periods_save[ $pk . '_home' ] = ( '' !== (string) $ph && is_numeric( $ph ) ) ? (string) max( 0, (int) $ph ) : '';
							$periods_save[ $pk . '_away' ] = ( '' !== (string) $pa && is_numeric( $pa ) ) ? (string) max( 0, (int) $pa ) : '';
						}
					}
				}
				if ( isset( $sc['decided_by'] ) ) {
					$db_val                      = sanitize_key( (string) $sc['decided_by'] );
					$periods_save['decided_by']  = in_array( $db_val, array( 'regular', 'ot', 'pens' ), true ) ? $db_val : 'regular';
				}
				if ( array_key_exists( 'own_goals_home', $sc ) ) {
					$periods_save['own_goals_home'] = max( 0, (int) $sc['own_goals_home'] );
				}
				if ( array_key_exists( 'own_goals_away', $sc ) ) {
					$periods_save['own_goals_away'] = max( 0, (int) $sc['own_goals_away'] );
				}
				if ( array_key_exists( 'status_note', $sc ) ) {
					$periods_save['status_note'] = uss_sport_json_clean_text( $sc['status_note'] );
				}
			}

			// Collegamenti sito (links)
			$links_save = $cur_match ? $cur_match['links'] : array( 'news_id' => 0, 'gallery_id' => 0, 'tec_event_id' => 0, 'youtube_url' => '', 'youtube_highlights_url' => '' );
			if ( isset( $item['links'] ) && is_array( $item['links'] ) ) {
				$lk = $item['links'];
				if ( array_key_exists( 'news', $lk ) ) {
					if ( empty( $lk['news'] ) ) {
						$links_save['news_id'] = 0;
					} else {
						$nid = uss_sport_json_resolve_site_post( $lk['news'], 'post' );
						if ( ! $nid ) {
							$item_warnings[] = sprintf( 'Link news "%s" non trovato (ignorato).', is_scalar( $lk['news'] ) ? (string) $lk['news'] : 'ref' );
						}
						$links_save['news_id'] = $nid;
					}
				}
				if ( array_key_exists( 'gallery', $lk ) ) {
					if ( empty( $lk['gallery'] ) ) {
						$links_save['gallery_id'] = 0;
					} else {
						$gid = uss_sport_json_resolve_site_post( $lk['gallery'], 'gallerie' );
						if ( ! $gid ) {
							$item_warnings[] = sprintf( 'Link galleria "%s" non trovato (ignorato).', is_scalar( $lk['gallery'] ) ? (string) $lk['gallery'] : 'ref' );
						}
						$links_save['gallery_id'] = $gid;
					}
				}
				if ( array_key_exists( 'tec_event', $lk ) ) {
					if ( empty( $lk['tec_event'] ) ) {
						$links_save['tec_event_id'] = 0;
					} else {
						$eid = uss_sport_json_resolve_site_post( $lk['tec_event'], 'tribe_events' );
						if ( ! $eid ) {
							$item_warnings[] = sprintf( 'Link evento TEC "%s" non trovato (ignorato).', is_scalar( $lk['tec_event'] ) ? (string) $lk['tec_event'] : 'ref' );
						}
						$links_save['tec_event_id'] = $eid;
					}
				}
				if ( array_key_exists( 'youtube_url', $lk ) ) {
					$yt = trim( (string) $lk['youtube_url'] );
					if ( '' !== $yt && ! filter_var( $yt, FILTER_VALIDATE_URL ) ) {
						$result['blocking_errors'][] = sprintf( '%s: links.youtube_url "%s" non è un URL valido.', $ctx_label, $yt );
						continue;
					}
					$links_save['youtube_url'] = $yt ? esc_url_raw( $yt ) : '';
				}
				if ( array_key_exists( 'youtube_highlights_url', $lk ) ) {
					$yt_hl = trim( (string) $lk['youtube_highlights_url'] );
					if ( '' !== $yt_hl && ! filter_var( $yt_hl, FILTER_VALIDATE_URL ) ) {
						$result['blocking_errors'][] = sprintf( '%s: links.youtube_highlights_url "%s" non è un URL valido.', $ctx_label, $yt_hl );
						continue;
					}
					$links_save['youtube_highlights_url'] = $yt_hl ? esc_url_raw( $yt_hl ) : '';
				}
			}

			// Staff partita
			$staff_home_save = $cur_match ? $cur_match['staff_home'] : array();
			$staff_away_save = $cur_match ? $cur_match['staff_away'] : array();
			if ( isset( $item['staff'] ) && is_array( $item['staff'] ) ) {
				if ( array_key_exists( 'home', $item['staff'] ) && is_array( $item['staff']['home'] ) ) {
					$staff_home_save = array();
					foreach ( $item['staff']['home'] as $sref ) {
						$sid = $ensure_staff( $sref, $home_id, $ctx_label . '.staff.home' );
						if ( $sid ) {
							$staff_home_save[] = $sid;
						}
					}
					$staff_home_save = array_values( array_unique( $staff_home_save ) );
				}
				if ( array_key_exists( 'away', $item['staff'] ) && is_array( $item['staff']['away'] ) ) {
					$staff_away_save = array();
					foreach ( $item['staff']['away'] as $sref ) {
						$sid = $ensure_staff( $sref, $away_id, $ctx_label . '.staff.away' );
						if ( $sid ) {
							$staff_away_save[] = $sid;
						}
					}
					$staff_away_save = array_values( array_unique( $staff_away_save ) );
				}
			}

			// Distinte (rosters) Casa e Ospite
			$roster_home_save = $cur_match ? $cur_match['roster_home'] : array();
			$roster_away_save = $cur_match ? $cur_match['roster_away'] : array();
			$rosters_touched  = false;

			if ( isset( $item['rosters'] ) && is_array( $item['rosters'] ) ) {
				foreach ( array( 'home' => $home_id, 'away' => $away_id ) as $side_key => $side_tid ) {
					if ( array_key_exists( $side_key, $item['rosters'] ) && is_array( $item['rosters'][ $side_key ] ) ) {
						$rosters_touched = true;
						$built           = array();
						$seen_pids       = array();

						foreach ( $item['rosters'][ $side_key ] as $r_idx => $rrow ) {
							if ( ! is_array( $rrow ) || empty( $rrow['player'] ) ) {
								$result['blocking_errors'][] = sprintf( '%s.rosters.%s[%d]: campo "player" obbligatorio.', $ctx_label, $side_key, $r_idx );
								continue;
							}
							$jersey    = isset( $rrow['number'] ) ? substr( trim( (string) $rrow['number'] ), 0, 10 ) : '';
							$role_in   = isset( $rrow['role'] ) ? (int) $rrow['role'] : 0;
							if ( $role_in < 0 || $role_in > 5 ) {
								$result['blocking_errors'][] = sprintf( '%s.rosters.%s[%d]: role (%d) non valido (ammesso 0..5).', $ctx_label, $side_key, $r_idx, $role_in );
								continue;
							}
							$hint_name = isset( $rrow['player_name'] ) ? (string) $rrow['player_name'] : '';
							$pid       = $ensure_player( $rrow['player'], $hint_name, $side_tid, $jersey, $role_in, "{$ctx_label}.rosters.{$side_key}[{$r_idx}]" );
							if ( ! $pid ) {
								continue;
							}
							if ( isset( $seen_pids[ $pid ] ) ) {
								continue;
							}
							$seen_pids[ $pid ] = true;

							$role_resolved = $role_in > 0 ? $role_in : ( isset( $reg['players']['by_id'][ $pid ]['role'] ) ? (int) $reg['players']['by_id'][ $pid ]['role'] : 0 );
							if ( $role_resolved < 1 || $role_resolved > 5 ) {
								$role_resolved = uss_sport_infer_role_from_number( $jersey );
							}

							$played        = array_key_exists( 'played', $rrow ) ? ( $rrow['played'] ? 1 : 0 ) : 1;
							$goals         = isset( $rrow['goals'] ) ? max( 0, (int) $rrow['goals'] ) : 0;
							$penalty_goals = isset( $rrow['penalty_goals'] ) ? max( 0, (int) $rrow['penalty_goals'] ) : 0;
							$is_captain    = ! empty( $rrow['captain'] ) ? 1 : 0;
							$is_vc         = ( ! $is_captain && ! empty( $rrow['vice_captain'] ) ) ? 1 : 0;

							// Controllo coerenza prima cifra maglia vs ruolo (warning non bloccante)
							$inferred_from_jersey = uss_sport_infer_role_from_number( $jersey );
							if ( $inferred_from_jersey >= 1 && $role_resolved >= 1 && $inferred_from_jersey !== $role_resolved ) {
								$pl_label        = isset( $reg['players']['by_id'][ $pid ]['name'] ) ? $reg['players']['by_id'][ $pid ]['name'] : $pid;
								$item_warnings[] = sprintf(
									'%s — %s: maglia "%s" suggerisce Ruolo %d ma è impostato Ruolo %d.',
									'home' === $side_key ? $home_name : $away_name,
									$pl_label,
									$jersey,
									$inferred_from_jersey,
									$role_resolved
								);
							}

							$built[] = array(
								'player_id'       => $pid,
								'jersey_number'   => $jersey,
								'role_group'      => $role_resolved,
								'played'          => $played,
								'goals'           => $goals,
								'penalty_goals'   => $penalty_goals,
								'is_captain'      => $is_captain,
								'is_vice_captain' => $is_vc,
								'_sort_order'     => isset( $rrow['sort_order'] ) ? max( 0, (int) $rrow['sort_order'] ) : null,
							);
						}

						if ( 'home' === $side_key ) {
							$roster_home_save = $built;
						} else {
							$roster_away_save = $built;
						}
					}
				}
			}

			/* --- Validazioni regolamentari NON bloccanti Calcio Universale --- */
			if ( 'played' === $status_in ) {
				// 1. Quadratura parziali -> totale
				$has_reg_periods = false;
				$sum_h           = 0;
				$sum_a           = 0;
				foreach ( array( 'q1', 'q2', 'q3', 'q4', 'ot1', 'ot2' ) as $pk ) {
					if ( '' !== $periods_save[ $pk . '_home' ] && '' !== $periods_save[ $pk . '_away' ] ) {
						$has_reg_periods = true;
						$sum_h          += (int) $periods_save[ $pk . '_home' ];
						$sum_a          += (int) $periods_save[ $pk . '_away' ];
					}
				}
				if ( $has_reg_periods && '' !== $h_score_save && '' !== $a_score_save ) {
					if ( $sum_h !== (int) $h_score_save || $sum_a !== (int) $a_score_save ) {
						$item_warnings[] = sprintf(
							'Somma parziali (%d–%d) diversa dal risultato finale (%d–%d).',
							$sum_h,
							$sum_a,
							(int) $h_score_save,
							(int) $a_score_save
						);
					}
				}

				// 2. Regola 8: max 12 gol su azione nei 4 tempi regolamentari per singolo giocatore (esclusi rigori e supplementari)
				$has_ot = ( '' !== $periods_save['ot1_home'] || '' !== $periods_save['ot1_away'] || '' !== $periods_save['ot2_home'] || '' !== $periods_save['ot2_away'] || 'ot' === $periods_save['decided_by'] || 'pens' === $periods_save['decided_by'] );

				// 3. Regola 5 (6–12 convocati presenti), Regola 8 per singolo giocatore e quadratura gol distinta + autogol
				foreach ( array( 'home' => array( $roster_home_save, $home_name, $h_score_save, (int) $periods_save['own_goals_home'] ), 'away' => array( $roster_away_save, $away_name, $a_score_save, (int) $periods_save['own_goals_away'] ) ) as $side_k => $sinfo ) {
					list( $s_rows, $s_name, $s_score, $s_og ) = $sinfo;
					if ( ! empty( $s_rows ) ) {
						$present_cnt = 0;
						$goals_sum   = 0;
						foreach ( $s_rows as $sr ) {
							if ( ! empty( $sr['played'] ) ) {
								$present_cnt++;
							}
							$goals_sum    += (int) $sr['goals'];
							$action_goals  = (int) $sr['goals'] - (int) $sr['penalty_goals'];
							if ( ! $has_ot && $action_goals > 12 ) {
								$pl_key          = isset( $sr['player_id'] ) ? $sr['player_id'] : '';
								$pl_label        = ( '' !== $pl_key && isset( $reg['players']['by_id'][ $pl_key ]['name'] ) ) ? $reg['players']['by_id'][ $pl_key ]['name'] : (string) $pl_key;
								$item_warnings[] = sprintf(
									'Regola 8 Calcio Universale (%s — %s): %d gol su azione nei 4 tempi regolamentari (limite: 12 gol, esclusi rigori e supplementari).',
									$s_name,
									$pl_label,
									$action_goals
								);
							}
						}
						if ( $present_cnt < 6 || $present_cnt > 12 ) {
							$item_warnings[] = sprintf( '%s: %d presenti in distinta (regolamento prevede 6–12).', $s_name, $present_cnt );
						}
						if ( '' !== $s_score && ( $goals_sum + $s_og ) !== (int) $s_score ) {
							$item_warnings[] = sprintf(
								'%s: gol distinta (%d) + autogol (%d) = %d != punteggio (%d).',
								$s_name,
								$goals_sum,
								$s_og,
								$goals_sum + $s_og,
								(int) $s_score
							);
						}
					}
				}
			} elseif ( 'forfeit' === $status_in ) {
				foreach ( array_merge( $roster_home_save, $roster_away_save ) as $sr ) {
					if ( (int) $sr['goals'] > 0 || (int) $sr['penalty_goals'] > 0 ) {
						$item_warnings[] = 'Partita "A tavolino" (forfeit) con gol individuali in distinta: in classifica marcatori i gol a tavolino vengono comunque esclusi.';
						break;
					}
				}
			}

			foreach ( $item_warnings as $iw ) {
				$result['warnings'][] = "{$title_save}: {$iw}";
			}

			// Normalizza righe distinta per confronto (rimuove chiave interna _sort_order).
			$strip_sort = function ( array $rows ) {
				$out = array();
				foreach ( $rows as $r ) {
					unset( $r['_sort_order'] );
					$out[] = $r;
				}
				return $out;
			};

			if ( ! $cur_match ) {
				if ( $write ) {
					// IMPORTANTE: non impostare mai post_date nel futuro, altrimenti WP mette post_status='future'.
					$new_id = wp_insert_post(
						array(
							'post_type'   => 'uss_match',
							'post_title'  => $title_save,
							'post_name'   => $slug_save,
							'post_status' => 'publish',
						),
						true
					);
					if ( is_wp_error( $new_id ) ) {
						$result['blocking_errors'][] = "{$ctx_label}: " . $new_id->get_error_message();
						continue;
					}
					uss_sport_json_persist_match(
						(int) $new_id,
						array(
							'external_key'   => $ext_save,
							'home_team_id'   => $home_id,
							'away_team_id'   => $away_id,
							'status'         => $status_in,
							'match_date'     => $parsed_date,
							'round_label'    => $round_save,
							'competition_id' => $comp_save,
							'season_id'      => $season_save,
							'venue_id'       => $venue_save,
							'home_score'     => $h_score_save,
							'away_score'     => $a_score_save,
							'periods'        => $periods_save,
							'staff_home'     => $staff_home_save,
							'staff_away'     => $staff_away_save,
							'links'          => $links_save,
							'notes'          => $notes_save,
							'roster_home'    => $roster_home_save,
							'roster_away'    => $roster_away_save,
						)
					);
					$slug_save = get_post_field( 'post_name', $new_id ) ?: $slug_save;
				} else {
					$new_id = $alloc_virtual_id();
				}

				$new_entry = array(
					'id'             => (int) $new_id,
					'external_key'   => $ext_save,
					'slug'           => $slug_save,
					'title'          => $title_save,
					'date'           => $parsed_date,
					'status'         => $status_in,
					'round_label'    => $round_save,
					'competition_id' => $comp_save,
					'season_id'      => $season_save,
					'venue_id'       => $venue_save,
					'home_team_id'   => $home_id,
					'away_team_id'   => $away_id,
					'home_score'     => $h_score_save,
					'away_score'     => $a_score_save,
					'periods'        => $periods_save,
					'staff_home'     => $staff_home_save,
					'staff_away'     => $staff_away_save,
					'links'          => $links_save,
					'notes'          => $notes_save,
					'roster_home'    => $strip_sort( $roster_home_save ),
					'roster_away'    => $strip_sort( $roster_away_save ),
				);
				$reg['matches']['by_id'][ (int) $new_id ] = $new_entry;
				if ( '' !== $ext_save ) {
					$reg['matches']['by_ext'][ strtolower( $ext_save ) ] = (int) $new_id;
				}
				if ( '' !== $slug_save ) {
					$reg['matches']['by_slug'][ strtolower( $slug_save ) ] = (int) $new_id;
				}
				$add_plan( 'matches', $title_save, 'create', $new_id, array( 'match', 'score', 'rosters' ), $item_warnings );
			} else {
				$changed = array();
				if ( $title_save !== $cur_match['title'] ) { $changed[] = 'title'; }
				if ( $slug_save !== $cur_match['slug'] ) { $changed[] = 'slug'; }
				if ( $ext_save !== $cur_match['external_key'] ) { $changed[] = 'external_key'; }
				if ( $parsed_date !== $cur_match['date'] ) { $changed[] = 'date'; }
				if ( $status_in !== $cur_match['status'] ) { $changed[] = 'status'; }
				if ( $round_save !== $cur_match['round_label'] ) { $changed[] = 'round_label'; }
				if ( $comp_save !== $cur_match['competition_id'] ) { $changed[] = 'competition'; }
				if ( $season_save !== $cur_match['season_id'] ) { $changed[] = 'season'; }
				if ( $venue_save !== $cur_match['venue_id'] ) { $changed[] = 'venue'; }
				if ( $home_id !== $cur_match['home_team_id'] ) { $changed[] = 'home_team'; }
				if ( $away_id !== $cur_match['away_team_id'] ) { $changed[] = 'away_team'; }
				if ( (string) $h_score_save !== (string) $cur_match['home_score'] || (string) $a_score_save !== (string) $cur_match['away_score'] ) {
					$changed[] = 'score';
				}
				if ( $periods_save != $cur_match['periods'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
					$changed[] = 'periods';
				}
				if ( $staff_home_save !== $cur_match['staff_home'] || $staff_away_save !== $cur_match['staff_away'] ) {
					$changed[] = 'staff';
				}
				if ( $links_save != $cur_match['links'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
					$changed[] = 'links';
				}
				if ( $notes_save !== $cur_match['notes'] ) { $changed[] = 'notes'; }
				if ( $rosters_touched ) {
					$norm_h = $strip_sort( $roster_home_save );
					$norm_a = $strip_sort( $roster_away_save );
					if ( $norm_h !== $cur_match['roster_home'] || $norm_a !== $cur_match['roster_away'] ) {
						$changed[] = 'rosters';
					}
				}

				if ( ! empty( $changed ) && $write ) {
					if ( $title_save !== $cur_match['title'] || $slug_save !== $cur_match['slug'] ) {
						wp_update_post( array( 'ID' => $existing_id, 'post_title' => $title_save, 'post_name' => $slug_save ) );
					}
					uss_sport_json_persist_match(
						$existing_id,
						array(
							'external_key'   => $ext_save,
							'home_team_id'   => $home_id,
							'away_team_id'   => $away_id,
							'status'         => $status_in,
							'match_date'     => $parsed_date,
							'round_label'    => $round_save,
							'competition_id' => $comp_save,
							'season_id'      => $season_save,
							'venue_id'       => $venue_save,
							'home_score'     => $h_score_save,
							'away_score'     => $a_score_save,
							'periods'        => $periods_save,
							'staff_home'     => $staff_home_save,
							'staff_away'     => $staff_away_save,
							'links'          => $links_save,
							'notes'          => $notes_save,
							'roster_home'    => $roster_home_save,
							'roster_away'    => $roster_away_save,
							'write_rosters'  => in_array( 'rosters', $changed, true ) || $home_id !== $cur_match['home_team_id'] || $away_id !== $cur_match['away_team_id'],
						)
					);
				}

				$add_plan( 'matches', $title_save, empty( $changed ) ? 'unchanged' : 'update', $existing_id, $changed, $item_warnings );
			}
		}
	}

	/* ----------------------------------------------------------------------
	   SEZIONE 8: CLASSIFICHE MANUALI (manual_standings)
	   ---------------------------------------------------------------------- */
	if ( ! empty( $data['manual_standings'] ) && is_array( $data['manual_standings'] ) ) {
		foreach ( $data['manual_standings'] as $idx => $item ) {
			if ( ! is_array( $item ) || empty( $item['competition'] ) || ! isset( $item['rows'] ) || ! is_array( $item['rows'] ) ) {
				$result['blocking_errors'][] = "manual_standings[{$idx}]: 'competition' e array 'rows' obbligatori.";
				continue;
			}
			$cid = $ensure_competition( $item['competition'], "manual_standings[{$idx}].competition" );
			if ( ! $cid ) {
				continue;
			}
			$cur_comp   = $reg['competitions']['by_id'][ $cid ];
			$ms_warn    = array();
			if ( 'manual' !== $cur_comp['standings_mode'] ) {
				$ms_warn[]             = sprintf( 'La competizione "%s" ha standings_mode="%s" (non "manual"); la tabella salvata non sarà visibile finché non si imposta "manual".', $cur_comp['name'], $cur_comp['standings_mode'] );
				$result['warnings'][]  = $ms_warn[0];
			}

			$clean_rows = array();
			$seen_t     = array();
			foreach ( $item['rows'] as $ridx => $mrow ) {
				if ( ! is_array( $mrow ) || empty( $mrow['team'] ) ) {
					$result['blocking_errors'][] = "manual_standings[{$idx}].rows[{$ridx}]: campo 'team' obbligatorio.";
					continue;
				}
				$tid = $ensure_team( $mrow['team'], "manual_standings[{$idx}].rows[{$ridx}].team" );
				if ( ! $tid || isset( $seen_t[ $tid ] ) ) {
					continue;
				}
				$seen_t[ $tid ] = true;
				$clean_rows[]   = array(
					'team_id' => $tid,
					'p'       => isset( $mrow['p'] ) ? max( 0, (int) $mrow['p'] ) : 0,
					'w'       => isset( $mrow['w'] ) ? max( 0, (int) $mrow['w'] ) : 0,
					'd'       => isset( $mrow['d'] ) ? max( 0, (int) $mrow['d'] ) : 0,
					'l'       => isset( $mrow['l'] ) ? max( 0, (int) $mrow['l'] ) : 0,
					'gf'      => isset( $mrow['gf'] ) ? max( 0, (int) $mrow['gf'] ) : 0,
					'gs'      => isset( $mrow['gs'] ) ? max( 0, (int) $mrow['gs'] ) : 0,
					'pts'     => isset( $mrow['pts'] ) ? (int) $mrow['pts'] : 0,
				);
			}

			$is_same = ( $clean_rows === $cur_comp['manual_standings'] );
			if ( ! $is_same && $write && $cid > 0 ) {
				update_term_meta( $cid, 'comp_manual_standings', $clean_rows );
			}
			$add_plan( 'manual_standings', $cur_comp['name'], $is_same ? 'unchanged' : 'update', $cid, $is_same ? array() : array( 'manual_standings' ), $ms_warn );
		}
	}

	$result['ok'] = empty( $result['blocking_errors'] );
	return $result;
}

/**
 * Scrive metadati, tassonomie (con antenati competizione) e distinte di una partita uss_match.
 *
 * @param int   $match_id ID post uss_match.
 * @param array $m        Dati normalizzati.
 * @return void
 */
function uss_sport_json_persist_match( $match_id, array $m ) {
	if ( '' !== $m['external_key'] ) {
		update_post_meta( $match_id, '_uss_external_key', $m['external_key'] );
	}
	update_post_meta( $match_id, '_uss_home_team_id', absint( $m['home_team_id'] ) );
	update_post_meta( $match_id, '_uss_away_team_id', absint( $m['away_team_id'] ) );
	update_post_meta( $match_id, '_uss_status', $m['status'] );
	update_post_meta( $match_id, '_uss_match_date', $m['match_date'] );
	update_post_meta( $match_id, '_uss_round_label', sanitize_text_field( $m['round_label'] ) );
	update_post_meta( $match_id, '_uss_home_score', $m['home_score'] );
	update_post_meta( $match_id, '_uss_away_score', $m['away_score'] );
	update_post_meta( $match_id, '_uss_periods', $m['periods'] );
	update_post_meta( $match_id, '_uss_staff_home', array_values( array_filter( array_map( 'absint', $m['staff_home'] ) ) ) );
	update_post_meta( $match_id, '_uss_staff_away', array_values( array_filter( array_map( 'absint', $m['staff_away'] ) ) ) );
	update_post_meta( $match_id, '_uss_links', $m['links'] );
	update_post_meta( $match_id, '_uss_notes', sanitize_textarea_field( $m['notes'] ) );

	// Tassonomia competizione: attacca automaticamente eventuali antenati padre.
	$comp_ids = array();
	if ( ! empty( $m['competition_id'] ) && $m['competition_id'] > 0 ) {
		$comp_ids[] = (int) $m['competition_id'];
		$ancestors  = get_ancestors( (int) $m['competition_id'], 'uss_competition', 'taxonomy' );
		if ( ! empty( $ancestors ) ) {
			$comp_ids = array_values( array_unique( array_merge( array_map( 'intval', $ancestors ), $comp_ids ) ) );
		}
	}
	wp_set_object_terms( $match_id, $comp_ids, 'uss_competition', false );
	wp_set_object_terms( $match_id, ( ! empty( $m['season_id'] ) && $m['season_id'] > 0 ) ? array( (int) $m['season_id'] ) : array(), 'uss_season', false );
	wp_set_object_terms( $match_id, ( ! empty( $m['venue_id'] ) && $m['venue_id'] > 0 ) ? array( (int) $m['venue_id'] ) : array(), 'uss_venue', false );

	if ( ! isset( $m['write_rosters'] ) || $m['write_rosters'] ) {
		$all_rows = array();
		$seq      = 0;
		foreach ( array( 'roster_home' => $m['home_team_id'], 'roster_away' => $m['away_team_id'] ) as $rk => $tid ) {
			if ( empty( $m[ $rk ] ) || ! is_array( $m[ $rk ] ) ) {
				continue;
			}
			foreach ( $m[ $rk ] as $row ) {
				$s_order = isset( $row['_sort_order'] ) && null !== $row['_sort_order'] ? (int) $row['_sort_order'] : $seq;
				$seq++;
				$all_rows[] = array(
					'team_id'         => (int) $tid,
					'player_id'       => (int) $row['player_id'],
					'jersey_number'   => $row['jersey_number'],
					'role_group'      => $row['role_group'],
					'played'          => $row['played'],
					'goals'           => $row['goals'],
					'penalty_goals'   => $row['penalty_goals'],
					'is_captain'      => $row['is_captain'],
					'is_vice_captain' => $row['is_vice_captain'],
					'sort_order'      => $s_order,
				);
			}
		}
		uss_sport_replace_match_players( $match_id, $all_rows );
	}
}

/* ==========================================================================
   5. INTERFACCIA WP ADMIN (IMPORTA / ESPORTA JSON)
   ========================================================================== */

/**
 * Renderizza la pagina admin "Importa / Esporta JSON".
 *
 * @return void
 */
function uss_sport_render_json_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Permessi insufficienti.' );
	}

	$seasons = get_terms( array( 'taxonomy' => 'uss_season', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'DESC' ) );
	$seasons = is_wp_error( $seasons ) ? array() : $seasons;
	$comps   = get_terms( array( 'taxonomy' => 'uss_competition', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ) );
	$comps   = is_wp_error( $comps ) ? array() : $comps;

	$stage_token   = '';
	$dry_result    = null;
	$exec_result   = null;
	$raw_textarea  = '';
	$missing_mode  = 'strict';
	$upload_error  = '';

	// Step A: Dry-Run (da file caricato oppure textarea).
	if ( isset( $_POST['uss_json_action'] ) && 'dry_run' === $_POST['uss_json_action'] ) {
		check_admin_referer( 'uss_sport_json_dry_run', 'uss_json_nonce' );
		$missing_mode = ( isset( $_POST['missing_mode'] ) && 'auto_create' === $_POST['missing_mode'] ) ? 'auto_create' : 'strict';
		$raw_textarea = isset( $_POST['json_payload'] ) ? (string) wp_unslash( $_POST['json_payload'] ) : '';

		$source_json = '';
		if ( isset( $_FILES['json_file'] ) && ! empty( $_FILES['json_file']['name'] ) ) {
			$file = $_FILES['json_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( ! empty( $file['error'] ) && UPLOAD_ERR_NO_FILE !== (int) $file['error'] ) {
				$upload_error = 'Errore durante il caricamento del file JSON (codice ' . (int) $file['error'] . ').';
			} elseif ( isset( $file['size'] ) && (int) $file['size'] > 5 * 1024 * 1024 ) {
				$upload_error = 'Il file JSON supera il limite massimo consentito (5 MB).';
			} elseif ( isset( $file['tmp_name'] ) && is_uploaded_file( $file['tmp_name'] ) ) {
				$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
				if ( 'json' !== $ext && 'txt' !== $ext ) {
					$upload_error = 'Formato file non valido. Caricare un file .json.';
				} else {
					$content     = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$source_json = ( false !== $content ) ? $content : '';
					$raw_textarea = $source_json;
				}
			}
		} else {
			$source_json = $raw_textarea;
		}

		if ( '' === $upload_error ) {
			$dry_result = uss_sport_json_import_dry_run( $source_json, array( 'missing_mode' => $missing_mode ) );
			if ( $dry_result['ok'] && empty( $dry_result['blocking_errors'] ) ) {
				$stage_token   = wp_generate_password( 16, false, false );
				$transient_key = 'uss_sport_jimp_' . get_current_user_id() . '_' . $stage_token;
				set_transient(
					$transient_key,
					array(
						'raw_json'     => $source_json,
						'missing_mode' => $missing_mode,
					),
					HOUR_IN_SECONDS
				);
			}
		}
	} elseif ( isset( $_POST['uss_json_action'] ) && 'execute' === $_POST['uss_json_action'] ) {
		// Step B: Esecuzione confermata dal Dry-Run.
		check_admin_referer( 'uss_sport_json_execute', 'uss_json_exec_nonce' );
		$token = isset( $_POST['uss_stage_token'] ) ? sanitize_text_field( wp_unslash( $_POST['uss_stage_token'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9]{16}$/', $token ) ) {
			$upload_error = 'Token di sessione non valido o scaduto. Ripeti il Dry-Run prima di eseguire.';
		} else {
			$transient_key = 'uss_sport_jimp_' . get_current_user_id() . '_' . $token;
			$staged        = get_transient( $transient_key );
			if ( ! is_array( $staged ) || empty( $staged['raw_json'] ) ) {
				$upload_error = 'Anteprima scaduta. Rilancia il Dry-Run per verificare i dati prima di importare.';
			} else {
				delete_transient( $transient_key );
				$missing_mode = isset( $staged['missing_mode'] ) ? $staged['missing_mode'] : 'strict';
				$raw_textarea = $staged['raw_json'];
				$exec_result  = uss_sport_json_import_execute( $staged['raw_json'], array( 'missing_mode' => $missing_mode ) );
			}
		}
	}

	$active_result = $exec_result ? $exec_result : $dry_result;
	?>
	<div class="wrap">
		<h1>Importa / Esporta JSON — Calcio Universale</h1>
		<p>
			Schema v<?php echo esc_html( USS_SPORT_JSON_SCHEMA_VERSION ); ?> speculare per importare referti, interi tornei o classifiche manuali (con anteprima Dry-Run obbligatoria) ed esportare l'archivio in JSON.
			Documentazione completa e prompt AI pronti in <code>inc/sport/SCHEMA-JSON.md</code>.
		</p>

		<?php if ( '' !== $upload_error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $upload_error ); ?></p></div>
		<?php endif; ?>

		<?php if ( $exec_result ) : ?>
			<?php if ( $exec_result['ok'] ) : ?>
				<div class="notice notice-success">
					<p>
						<strong>Importazione completata!</strong>
						Creati: <strong><?php echo esc_html( $exec_result['counts']['create'] ); ?></strong> ·
						Aggiornati: <strong><?php echo esc_html( $exec_result['counts']['update'] ); ?></strong> ·
						Invariati: <strong><?php echo esc_html( $exec_result['counts']['unchanged'] ); ?></strong> ·
						Versione cache O(1): <code><?php echo esc_html( $exec_result['cache_version'] ); ?></code>.
					</p>
				</div>
			<?php else : ?>
				<div class="notice notice-error">
					<p><strong>Importazione interrotta per errori bloccanti.</strong> Nessun dato è stato modificato in modo incompleto.</p>
				</div>
			<?php endif; ?>
		<?php endif; ?>

		<div class="uss-json-layout">
			<!-- COLONNA SINISTRA: IMPORTATORE -->
			<div class="uss-json-card">
				<h2>1. Importa JSON (Dry-Run → Conferma)</h2>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( 'uss_sport_json_dry_run', 'uss_json_nonce' ); ?>
					<input type="hidden" name="uss_json_action" value="dry_run">

					<div class="uss-admin-field" style="margin-bottom:14px;">
						<label for="uss-json-file">Carica file <code>.json</code> (max 5 MB)</label>
						<input type="file" id="uss-json-file" name="json_file" accept=".json,application/json">
					</div>

					<div class="uss-admin-field" style="margin-bottom:14px;">
						<label for="uss-json-payload">Oppure incolla qui il JSON (ha priorità il file se caricato)</label>
						<textarea id="uss-json-payload" name="json_payload" rows="12" class="large-text code" placeholder='{"schema_version": "1.0", "matches": [ ... ]}'><?php echo esc_textarea( $raw_textarea ); ?></textarea>
					</div>

					<fieldset style="margin-bottom:16px;padding:10px 12px;border:1px solid #dcdcde;border-radius:4px;background:#f9f9fa;">
						<legend style="font-weight:600;padding:0 6px;">Gestione entità mancanti (squadre, giocatori, campi, competizioni)</legend>
						<label style="display:block;margin-bottom:6px;">
							<input type="radio" name="missing_mode" value="strict" <?php checked( $missing_mode, 'strict' ); ?>>
							<strong>Modalità rigorosa</strong> — Blocca con errore se un'entità referenziata non esiste già (o non è definita nel JSON).
						</label>
						<label style="display:block;">
							<input type="radio" name="missing_mode" value="auto_create" <?php checked( $missing_mode, 'auto_create' ); ?>>
							<strong>Crea automaticamente entità mancanti</strong> — Crea al volo squadre avversarie, nuovi giocatori (inferendo il ruolo dalla maglia), campi o stagioni mancanti.
						</label>
					</fieldset>

					<p style="margin:0;">
						<button type="submit" class="button button-primary button-large">Analizza JSON (Dry-Run senza scritture)</button>
					</p>
				</form>
			</div>

			<!-- COLONNA DESTRA: ESPORTATORE -->
			<div class="uss-json-card">
				<h2>2. Esporta JSON (Backup &amp; Template)</h2>
				<p style="margin-top:0;color:#50575e;">
					Genera un file <code>.json</code> formattato secondo lo schema v<?php echo esc_html( USS_SPORT_JSON_SCHEMA_VERSION ); ?>, compatibile al 100% per il re-import idempotente.
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="uss_sport_export_json">
					<?php wp_nonce_field( 'uss_sport_json_export', 'uss_export_nonce' ); ?>

					<div class="uss-admin-field" style="margin-bottom:12px;">
						<label for="uss-export-scope">Ambito esportazione</label>
						<select name="export_scope" id="uss-export-scope">
							<option value="all">Tutto l'archivio Calcio Universale</option>
							<option value="season">Solo una Stagione</option>
							<option value="competition">Solo una Competizione (e relativi gironi)</option>
						</select>
					</div>

					<div class="uss-admin-field" style="margin-bottom:12px;">
						<label for="uss-export-season">Stagione (se selezionata "Solo una Stagione")</label>
						<select name="export_season_id" id="uss-export-season">
							<option value="0">— Seleziona stagione —</option>
							<?php foreach ( $seasons as $s ) : ?>
								<option value="<?php echo esc_attr( $s->term_id ); ?>"><?php echo esc_html( $s->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="uss-admin-field" style="margin-bottom:16px;">
						<label for="uss-export-comp">Competizione (se selezionata "Solo una Competizione")</label>
						<select name="export_competition_id" id="uss-export-comp">
							<option value="0">— Seleziona competizione —</option>
							<?php foreach ( $comps as $c ) : ?>
								<?php $prefix = $c->parent ? '— ' : ''; ?>
								<option value="<?php echo esc_attr( $c->term_id ); ?>"><?php echo esc_html( $prefix . $c->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<p style="margin:0;">
						<button type="submit" class="button button-secondary button-large">Scarica file .json</button>
					</p>
				</form>

				<hr style="margin:22px 0;">
				<h3 style="margin-top:0;font-size:14px;">File di esempio inclusi nel tema</h3>
				<ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.6;">
					<li><code>inc/sport/examples/01-singola-partita-referto.json</code> — Singola gara da referto</li>
					<li><code>inc/sport/examples/02-torneo-multi-partita-nuove-squadre.json</code> — Torneo multi-partita</li>
					<li><code>inc/sport/examples/03-aggiornamento-calendario-scheduled-played.json</code> — Update calendario</li>
					<li><code>inc/sport/examples/04-classifica-manuale.json</code> — Classifica manuale + rettifiche</li>
				</ul>
			</div>
		</div>

		<?php if ( $active_result ) : ?>
			<div class="uss-json-card" style="margin-top:20px;">
				<h2><?php echo $exec_result ? 'Log Esecuzione Importazione' : 'Anteprima Dry-Run (nessuna scrittura effettuata)'; ?></h2>

				<div class="uss-json-kpis">
					<div class="uss-json-kpi"><strong><?php echo esc_html( $active_result['counts']['create'] ); ?></strong><span>Da creare / Creati</span></div>
					<div class="uss-json-kpi"><strong><?php echo esc_html( $active_result['counts']['update'] ); ?></strong><span>Da aggiornare / Aggiornati</span></div>
					<div class="uss-json-kpi"><strong><?php echo esc_html( $active_result['counts']['unchanged'] ); ?></strong><span>Invariati</span></div>
					<div class="uss-json-kpi is-err"><strong><?php echo esc_html( count( $active_result['blocking_errors'] ) ); ?></strong><span>Errori bloccanti</span></div>
					<div class="uss-json-kpi is-warn"><strong><?php echo esc_html( count( $active_result['warnings'] ) ); ?></strong><span>Avvisi regolamentari</span></div>
				</div>

				<?php if ( ! empty( $active_result['blocking_errors'] ) ) : ?>
					<div class="uss-json-alert is-err">
						<strong>Errori bloccanti (risolvere prima di poter eseguire):</strong>
						<ul>
							<?php foreach ( $active_result['blocking_errors'] as $err ) : ?>
								<li><?php echo esc_html( $err ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $active_result['warnings'] ) ) : ?>
					<div class="uss-json-alert is-warn">
						<strong>Avvisi regolamentari non bloccanti:</strong>
						<ul>
							<?php foreach ( $active_result['warnings'] as $warn ) : ?>
								<li><?php echo esc_html( $warn ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ( $dry_result && $dry_result['ok'] && '' !== $stage_token ) : ?>
					<form method="post" style="margin:16px 0;padding:14px;background:#f0f9f1;border:1px solid #00a32a;border-radius:4px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
						<?php wp_nonce_field( 'uss_sport_json_execute', 'uss_json_exec_nonce' ); ?>
						<input type="hidden" name="uss_json_action" value="execute">
						<input type="hidden" name="uss_stage_token" value="<?php echo esc_attr( $stage_token ); ?>">
						<div>
							<strong>Dry-Run superato con 0 errori bloccanti.</strong><br>
							<span class="description">Modalità: <code><?php echo esc_html( $missing_mode ); ?></code>. Clicca per scrivere le modifiche nel database e invalidare la cache O(1).</span>
						</div>
						<button type="submit" class="button button-primary button-hero">Conferma ed Esegui Importazione</button>
					</form>
				<?php endif; ?>

				<?php if ( ! empty( $active_result['plan'] ) ) : ?>
					<table class="widefat striped">
						<thead>
							<tr>
								<th>Sezione</th>
								<th>Elemento</th>
								<th>Azione</th>
								<th>ID DB</th>
								<th>Campi interessati / Note</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $active_result['plan'] as $row ) : ?>
								<?php
								$badge_cls = 'is-unchanged';
								$badge_lbl = 'INVARIATO';
								if ( 'create' === $row['action'] ) {
									$badge_cls = 'is-create';
									$badge_lbl = $exec_result ? 'CREATO' : 'CREA';
								} elseif ( 'update' === $row['action'] ) {
									$badge_cls = 'is-update';
									$badge_lbl = $exec_result ? 'AGGIORNATO' : 'AGGIORNA';
								}
								?>
								<tr>
									<td><code><?php echo esc_html( $row['section'] ); ?></code></td>
									<td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
									<td><span class="uss-json-badge <?php echo esc_attr( $badge_cls ); ?>"><?php echo esc_html( $badge_lbl ); ?></span></td>
									<td><?php echo $row['existing_id'] > 0 ? esc_html( '#' . $row['existing_id'] ) : '—'; ?></td>
									<td>
										<?php
										if ( ! empty( $row['changed_fields'] ) ) {
											echo esc_html( implode( ', ', array_unique( $row['changed_fields'] ) ) );
										} else {
											echo '<span class="description">—</span>';
										}
										if ( ! empty( $row['warnings'] ) ) {
											echo '<br><span style="color:#8a5600;font-size:12px;">⚠ ' . esc_html( implode( ' | ', $row['warnings'] ) ) . '</span>';
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}
