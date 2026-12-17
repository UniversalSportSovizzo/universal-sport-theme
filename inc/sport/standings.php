<?php
/**
 * Universal Sport Sovizzo - Motore Classifiche (Auto / Manuale / Nessuna)
 *
 * Calcola classifiche automatiche da uss_match (stati 'played' e 'forfeit', 3-1-0)
 * con supporto a classifica avulsa (2 o 3+ squadre a pari punti), differenza reti,
 * penalizzazioni/rettifiche, gironi multipli e cache transient O(1).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restituisce le tabelle classifica da mostrare per una competizione.
 * Se la competizione padre ha gironi figli con classifica attiva, restituisce
 * un elenco ordinato di tabelle (una per ciascun girone figlio) evitando doppi conteggi
 * con le eventuali partite di fase finale associate solo al padre.
 *
 * @param WP_Term $comp_term Termine competizione selezionato.
 * @return array<int, array<string, mixed>> Elenco gruppi classifica.
 */
function uss_sport_get_competition_standings_groups( $comp_term ) {
	if ( ! $comp_term || is_wp_error( $comp_term ) ) {
		return array();
	}

	$children = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'parent'     => (int) $comp_term->term_id,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);

	if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
		usort(
			$children,
			function ( $a, $b ) {
				$oa = (int) get_term_meta( $a->term_id, 'comp_sort_order', true );
				$ob = (int) get_term_meta( $b->term_id, 'comp_sort_order', true );
				if ( $oa !== $ob ) {
					return $oa - $ob;
				}
				return strcasecmp( $a->name, $b->name );
			}
		);

		$child_tables = array();
		foreach ( $children as $child ) {
			$mode = get_term_meta( $child->term_id, 'comp_standings_mode', true ) ?: 'auto';
			if ( 'none' === $mode ) {
				continue;
			}
			$tbl = uss_sport_get_term_standings( $child );
			if ( ! empty( $tbl['rows'] ) || 'manual' === $tbl['mode'] || 'auto' === $tbl['mode'] ) {
				$child_tables[] = $tbl;
			}
		}

		if ( ! empty( $child_tables ) ) {
			return $child_tables;
		}
	}

	return array( uss_sport_get_term_standings( $comp_term ) );
}

/**
 * Restituisce la classifica completa (cachata O(1)) per un singolo termine uss_competition.
 *
 * @param WP_Term $term Termine competizione o girone.
 * @return array<string, mixed>
 */
function uss_sport_get_term_standings( $term ) {
	$term_id   = (int) $term->term_id;
	$cache_key = uss_sport_cache_key( 'standings', array( 'term_id' => $term_id ) );
	$cached    = get_transient( $cache_key );
	if ( false !== $cached && is_array( $cached ) ) {
		return $cached;
	}

	$mode        = get_term_meta( $term_id, 'comp_standings_mode', true ) ?: 'auto';
	$tiebreaker  = get_term_meta( $term_id, 'comp_tiebreaker', true ) ?: uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' );
	$adjustments = get_term_meta( $term_id, 'comp_adjustments', true );
	if ( ! is_array( $adjustments ) ) {
		$adjustments = array();
	}

	$primary_team_id = uss_sport_get_primary_team_id();

	$result = array(
		'term_id'     => $term_id,
		'title'       => $term->name,
		'slug'        => $term->slug,
		'mode'        => $mode,
		'tiebreaker'  => $tiebreaker,
		'rows'        => array(),
		'adjustments' => array(),
	);

	if ( 'none' === $mode ) {
		set_transient( $cache_key, $result, 12 * HOUR_IN_SECONDS );
		return $result;
	}

	if ( 'manual' === $mode ) {
		$manual = get_term_meta( $term_id, 'comp_manual_standings', true );
		if ( ! is_array( $manual ) ) {
			$manual = array();
		}

		$rows = array();
		foreach ( $manual as $mr ) {
			$tid = isset( $mr['team_id'] ) ? absint( $mr['team_id'] ) : 0;
			if ( ! $tid || 'uss_team' !== get_post_type( $tid ) ) {
				continue;
			}
			$gf      = isset( $mr['gf'] ) ? intval( $mr['gf'] ) : 0;
			$gs      = isset( $mr['gs'] ) ? intval( $mr['gs'] ) : 0;
			$pts     = isset( $mr['pts'] ) ? intval( $mr['pts'] ) : 0;
			$pts_adj = isset( $adjustments[ $tid ]['pts_adj'] ) ? intval( $adjustments[ $tid ]['pts_adj'] ) : 0;
			$note    = isset( $adjustments[ $tid ]['note'] ) ? (string) $adjustments[ $tid ]['note'] : '';

			if ( 0 !== $pts_adj || '' !== $note ) {
				$result['adjustments'][] = array(
					'team_id'   => $tid,
					'team_name' => get_the_title( $tid ),
					'pts_adj'   => $pts_adj,
					'note'      => $note,
				);
			}

			$rows[] = array(
				'team_id'    => $tid,
				'name'       => get_the_title( $tid ),
				'p'          => isset( $mr['p'] ) ? intval( $mr['p'] ) : 0,
				'w'          => isset( $mr['w'] ) ? intval( $mr['w'] ) : 0,
				'd'          => isset( $mr['d'] ) ? intval( $mr['d'] ) : 0,
				'l'          => isset( $mr['l'] ) ? intval( $mr['l'] ) : 0,
				'gf'         => $gf,
				'gs'         => $gs,
				'gd'         => $gf - $gs,
				'pts'        => $pts,
				'pts_adj'    => $pts_adj,
				'is_primary' => ( $primary_team_id > 0 && $tid === $primary_team_id ),
			);
		}

		usort(
			$rows,
			function ( $a, $b ) {
				if ( $b['pts'] !== $a['pts'] ) {
					return $b['pts'] - $a['pts'];
				}
				if ( $b['gd'] !== $a['gd'] ) {
					return $b['gd'] - $a['gd'];
				}
				if ( $b['gf'] !== $a['gf'] ) {
					return $b['gf'] - $a['gf'];
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		foreach ( $rows as $idx => &$r ) {
			$r['pos'] = $idx + 1;
		}
		unset( $r );

		$result['rows'] = $rows;
		set_transient( $cache_key, $result, 12 * HOUR_IN_SECONDS );
		return $result;
	}

	// MODALITÀ AUTOMATICA: legge le partite pubblicate ('played' e 'forfeit') direttamente associate a questo termine.
	$match_ids = get_posts(
		array(
			'post_type'              => 'uss_match',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'tax_query'              => array(
				array(
					'taxonomy'         => 'uss_competition',
					'field'            => 'term_id',
					'terms'            => $term_id,
					'include_children' => false,
				),
			),
			'meta_query'             => array(
				array(
					'key'     => '_uss_status',
					'value'   => array( 'played', 'forfeit' ),
					'compare' => 'IN',
				),
			),
		)
	);

	$table       = array();
	$h2h_matches = array();

	foreach ( $match_ids as $mid ) {
		$home_id = absint( get_post_meta( $mid, '_uss_home_team_id', true ) );
		$away_id = absint( get_post_meta( $mid, '_uss_away_team_id', true ) );
		$h_raw   = get_post_meta( $mid, '_uss_home_score', true );
		$a_raw   = get_post_meta( $mid, '_uss_away_score', true );

		if ( ! $home_id || ! $away_id || $home_id === $away_id ) {
			continue;
		}
		if ( '' === (string) $h_raw || '' === (string) $a_raw || ! is_numeric( $h_raw ) || ! is_numeric( $a_raw ) ) {
			continue;
		}

		$h_score = intval( $h_raw );
		$a_score = intval( $a_raw );

		foreach ( array( $home_id, $away_id ) as $tid ) {
			if ( ! isset( $table[ $tid ] ) ) {
				$table[ $tid ] = array(
					'team_id'    => $tid,
					'name'       => get_the_title( $tid ),
					'p'          => 0,
					'w'          => 0,
					'd'          => 0,
					'l'          => 0,
					'gf'         => 0,
					'gs'         => 0,
					'gd'         => 0,
					'pts'        => 0,
					'pts_adj'    => 0,
					'is_primary' => ( $primary_team_id > 0 && $tid === $primary_team_id ),
				);
			}
		}

		$table[ $home_id ]['p']  += 1;
		$table[ $away_id ]['p']  += 1;
		$table[ $home_id ]['gf'] += $h_score;
		$table[ $home_id ]['gs'] += $a_score;
		$table[ $away_id ]['gf'] += $a_score;
		$table[ $away_id ]['gs'] += $h_score;

		if ( $h_score > $a_score ) {
			$table[ $home_id ]['w']   += 1;
			$table[ $home_id ]['pts'] += 3;
			$table[ $away_id ]['l']   += 1;
		} elseif ( $h_score < $a_score ) {
			$table[ $away_id ]['w']   += 1;
			$table[ $away_id ]['pts'] += 3;
			$table[ $home_id ]['l']   += 1;
		} else {
			$table[ $home_id ]['d']   += 1;
			$table[ $home_id ]['pts'] += 1;
			$table[ $away_id ]['d']   += 1;
			$table[ $away_id ]['pts'] += 1;
		}

		$h2h_matches[] = array(
			'home'    => $home_id,
			'away'    => $away_id,
			'h_score' => $h_score,
			'a_score' => $a_score,
		);
	}

	// Applica Differenza Reti e eventuali Penalizzazioni / Rettifiche punti.
	foreach ( $table as $tid => &$row ) {
		$row['gd'] = $row['gf'] - $row['gs'];
		if ( isset( $adjustments[ $tid ] ) && is_array( $adjustments[ $tid ] ) ) {
			$pts_adj = isset( $adjustments[ $tid ]['pts_adj'] ) ? intval( $adjustments[ $tid ]['pts_adj'] ) : 0;
			$note    = isset( $adjustments[ $tid ]['note'] ) ? (string) $adjustments[ $tid ]['note'] : '';
			$row['pts_adj'] = $pts_adj;
			$row['pts']    += $pts_adj;
			if ( 0 !== $pts_adj || '' !== $note ) {
				$result['adjustments'][] = array(
					'team_id'   => $tid,
					'team_name' => $row['name'],
					'pts_adj'   => $pts_adj,
					'note'      => $note,
				);
			}
		}
	}
	unset( $row );

	$sorted_rows    = uss_sport_sort_standings_rows( array_values( $table ), $h2h_matches, $tiebreaker );
	$result['rows'] = $sorted_rows;

	set_transient( $cache_key, $result, 12 * HOUR_IN_SECONDS );
	return $result;
}

/**
 * Calcola la classifica avulsa (scontri diretti) limitata a un sottoinsieme di squadre a pari punti.
 * Supporta correttamente sia 2 squadre sia 3+ squadre in classifica avulsa.
 *
 * @param int[] $team_ids    ID delle squadre a pari punti.
 * @param array $h2h_matches Elenco partite del girone.
 * @return array<int, array{pts: int, gd: int, gf: int}>
 */
function uss_sport_compute_head_to_head( array $team_ids, array $h2h_matches ) {
	$lookup = array_flip( $team_ids );
	$mini   = array();

	foreach ( $team_ids as $tid ) {
		$mini[ $tid ] = array(
			'pts' => 0,
			'gd'  => 0,
			'gf'  => 0,
		);
	}

	foreach ( $h2h_matches as $m ) {
		$h = $m['home'];
		$a = $m['away'];
		if ( ! isset( $lookup[ $h ], $lookup[ $a ] ) ) {
			continue;
		}
		$hs = $m['h_score'];
		$as = $m['a_score'];

		$mini[ $h ]['gf'] += $hs;
		$mini[ $h ]['gd'] += ( $hs - $as );
		$mini[ $a ]['gf'] += $as;
		$mini[ $a ]['gd'] += ( $as - $hs );

		if ( $hs > $as ) {
			$mini[ $h ]['pts'] += 3;
		} elseif ( $hs < $as ) {
			$mini[ $a ]['pts'] += 3;
		} else {
			$mini[ $h ]['pts'] += 1;
			$mini[ $a ]['pts'] += 1;
		}
	}

	return $mini;
}

/**
 * Ordina le righe di classifica applicando il criterio di spareggio configurato.
 *
 * @param array  $rows        Righe classifica non ordinate.
 * @param array  $h2h_matches Partite del girone per scontri diretti.
 * @param string $tiebreaker  'h2h_gd_gf' oppure 'gd_gf_h2h'.
 * @return array Righe ordinate con campo 'pos'.
 */
function uss_sport_sort_standings_rows( array $rows, array $h2h_matches, $tiebreaker = 'h2h_gd_gf' ) {
	if ( empty( $rows ) ) {
		return array();
	}

	// Raggruppa per punteggio totale (decrescente).
	$buckets = array();
	foreach ( $rows as $row ) {
		$buckets[ $row['pts'] ][] = $row;
	}
	krsort( $buckets, SORT_NUMERIC );

	$final = array();

	foreach ( $buckets as $group ) {
		if ( count( $group ) === 1 ) {
			$final[] = $group[0];
			continue;
		}

		$tied_ids = wp_list_pluck( $group, 'team_id' );
		$mini     = uss_sport_compute_head_to_head( $tied_ids, $h2h_matches );

		usort(
			$group,
			function ( $a, $b ) use ( $mini, $tiebreaker ) {
				$ha = $mini[ $a['team_id'] ];
				$hb = $mini[ $b['team_id'] ];

				if ( 'gd_gf_h2h' === $tiebreaker ) {
					// Punti -> DR generale -> GF generali -> Scontri diretti -> Minor GS -> Nome
					if ( $b['gd'] !== $a['gd'] ) {
						return $b['gd'] - $a['gd'];
					}
					if ( $b['gf'] !== $a['gf'] ) {
						return $b['gf'] - $a['gf'];
					}
					if ( $hb['pts'] !== $ha['pts'] ) {
						return $hb['pts'] - $ha['pts'];
					}
					if ( $hb['gd'] !== $ha['gd'] ) {
						return $hb['gd'] - $ha['gd'];
					}
					if ( $hb['gf'] !== $ha['gf'] ) {
						return $hb['gf'] - $ha['gf'];
					}
				} else {
					// Default 'h2h_gd_gf': Punti -> Classifica avulsa (PT, DR, GF) -> DR generale -> GF generali -> Minor GS -> Nome
					if ( $hb['pts'] !== $ha['pts'] ) {
						return $hb['pts'] - $ha['pts'];
					}
					if ( $hb['gd'] !== $ha['gd'] ) {
						return $hb['gd'] - $ha['gd'];
					}
					if ( $hb['gf'] !== $ha['gf'] ) {
						return $hb['gf'] - $ha['gf'];
					}
					if ( $b['gd'] !== $a['gd'] ) {
						return $b['gd'] - $a['gd'];
					}
					if ( $b['gf'] !== $a['gf'] ) {
						return $b['gf'] - $a['gf'];
					}
				}

				if ( $a['gs'] !== $b['gs'] ) {
					return $a['gs'] - $b['gs'];
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		foreach ( $group as $item ) {
			$final[] = $item;
		}
	}

	foreach ( $final as $index => &$item ) {
		$item['pos'] = $index + 1;
	}
	unset( $item );

	return $final;
}
