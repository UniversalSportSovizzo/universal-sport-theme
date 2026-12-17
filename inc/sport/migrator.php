<?php
/**
 * Universal Sport Sovizzo - Migratore Idempotente da SportsPress
 *
 * Legge in sola lettura i dati legacy di SportsPress (anche qualora il plugin
 * fosse già disattivato) e li migra nei nuovi CPT, tassonomie e tabella
 * wp_uss_match_players in modo 100% idempotente e non distruttivo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra la voce di sottomenu "Migrazione SportsPress" sotto "Calcio Universale".
 *
 * @return void
 */
function uss_sport_register_migrator_page() {
	add_submenu_page(
		'uss-sport',
		'Migrazione da SportsPress',
		'Migrazione SportsPress',
		'manage_options',
		'uss-sport-migrator',
		'uss_sport_render_migrator_page'
	);
}
add_action( 'admin_menu', 'uss_sport_register_migrator_page', 40 );

/* ==========================================================================
   HELPER DI LETTURA LEGACY (IN SOLA LETTURA, INDIPENDENTI DAL PLUGIN SP)
   ========================================================================== */

/**
 * Legge tutti i termini di una tassonomia legacy direttamente da wp_terms/wp_term_taxonomy.
 * Funziona anche se SportsPress è disattivato.
 *
 * @param string $taxonomy Nome tassonomia legacy (es. sp_league, sp_season, sp_venue).
 * @return array<int, object>
 */
function uss_sport_migrator_get_legacy_terms( $taxonomy ) {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT t.term_id, t.name, t.slug, tt.parent, tt.description, tt.count
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
			 WHERE tt.taxonomy = %s
			 ORDER BY tt.parent ASC, t.term_id ASC",
			$taxonomy
		)
	);
	return is_array( $rows ) ? $rows : array();
}

/**
 * Legge gli ID termine di una tassonomia legacy associati a un post legacy.
 *
 * @param int    $post_id  ID del post legacy.
 * @param string $taxonomy Nome tassonomia legacy.
 * @return int[]
 */
function uss_sport_migrator_get_legacy_post_term_ids( $post_id, $taxonomy ) {
	global $wpdb;
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT tt.term_id
			 FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 WHERE tr.object_id = %d AND tt.taxonomy = %s
			 ORDER BY tt.term_id ASC",
			absint( $post_id ),
			$taxonomy
		)
	);
	return array_values( array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) ) );
}

/**
 * Legge i post legacy di un determinato post_type e stati.
 *
 * @param string   $post_type CPT legacy (es. sp_team, sp_event).
 * @param string[] $statuses  Stati post da includere.
 * @return array<int, WP_Post>
 */
function uss_sport_migrator_get_legacy_posts( $post_type, array $statuses = array( 'publish' ) ) {
	global $wpdb;
	$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	$params       = array_merge( array( $post_type ), $statuses );
	$sql          = $wpdb->prepare(
		"SELECT * FROM {$wpdb->posts}
		 WHERE post_type = %s AND post_status IN ({$placeholders})
		 ORDER BY post_date ASC, ID ASC",
		$params
	);
	$rows = $wpdb->get_results( $sql );
	return is_array( $rows ) ? $rows : array();
}

/**
 * Trova un termine già migrato nella tassonomia target tramite _uss_legacy_sp_id o slug.
 *
 * @param string $taxonomy     Tassonomia target (es. uss_competition).
 * @param int    $legacy_id    ID termine SportsPress.
 * @param string $fallback_slug Slug di fallback.
 * @return int Term ID esistente oppure 0.
 */
function uss_sport_migrator_find_existing_term( $taxonomy, $legacy_id, $fallback_slug = '' ) {
	$found = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => 1,
			'fields'     => 'ids',
			'meta_query' => array(
				array(
					'key'   => '_uss_legacy_sp_id',
					'value' => (string) absint( $legacy_id ),
				),
			),
		)
	);

	if ( ! is_wp_error( $found ) && ! empty( $found ) ) {
		return absint( $found[0] );
	}

	if ( '' !== $fallback_slug ) {
		$by_slug = get_term_by( 'slug', $fallback_slug, $taxonomy );
		if ( $by_slug && ! is_wp_error( $by_slug ) ) {
			return absint( $by_slug->term_id );
		}
	}

	return 0;
}

/**
 * Trova un post già migrato nel CPT target tramite _uss_legacy_sp_id o post_name.
 *
 * @param string $post_type     CPT target (es. uss_team, uss_match).
 * @param int    $legacy_id     ID post SportsPress.
 * @param string $fallback_slug Slug di fallback opzionale.
 * @return int Post ID esistente oppure 0.
 */
function uss_sport_migrator_find_existing_post( $post_type, $legacy_id, $fallback_slug = '' ) {
	global $wpdb;

	$by_meta = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE p.post_type = %s
			   AND p.post_status NOT IN ('trash', 'auto-draft')
			   AND pm.meta_key = '_uss_legacy_sp_id'
			   AND pm.meta_value = %s
			 LIMIT 1",
			$post_type,
			(string) absint( $legacy_id )
		)
	);

	if ( $by_meta ) {
		return absint( $by_meta );
	}

	if ( '' !== $fallback_slug ) {
		$by_slug = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID
				 FROM {$wpdb->posts}
				 WHERE post_type = %s
				   AND post_status NOT IN ('trash', 'auto-draft')
				   AND post_name = %s
				 LIMIT 1",
				$post_type,
				$fallback_slug
			)
		);
		if ( $by_slug ) {
			return absint( $by_slug );
		}
	}

	return 0;
}

/**
 * Costruisce una mappa dei tribe_venue esistenti (nome normalizzato => info + iframe sanitizzato).
 *
 * @return array<string, array<string, mixed>>
 */
function uss_sport_migrator_index_tec_venues() {
	$tec_venues = uss_sport_migrator_get_legacy_posts( 'tribe_venue', array( 'publish' ) );
	$index      = array();

	foreach ( $tec_venues as $tv ) {
		$iframe = uss_sport_sanitize_map_iframe( $tv->post_content, 'Mappa: ' . $tv->post_title );
		if ( '' === $iframe ) {
			continue;
		}
		$key = uss_sport_normalize_key( $tv->post_title, true );
		if ( '' !== $key && ! isset( $index[ $key ] ) ) {
			$index[ $key ] = array(
				'id'     => absint( $tv->ID ),
				'title'  => $tv->post_title,
				'iframe' => $iframe,
			);
		}
	}

	return $index;
}

/**
 * Scansiona tutti gli eventi sp_event legacy e costruisce una mappa
 * legacy_player_id => ['role' => 1..5, 'sample_number' => '51']
 * deducendo il ruolo base dalla prima cifra del numero maglia (regola EISI).
 *
 * @param array<int, object> $legacy_events Elenco eventi sp_event.
 * @return array<int, array<string, mixed>>
 */
function uss_sport_migrator_infer_player_roles_from_events( array $legacy_events ) {
	$counts  = array();
	$samples = array();

	foreach ( $legacy_events as $ev ) {
		$sp_players = get_post_meta( $ev->ID, 'sp_players', true );
		if ( ! is_array( $sp_players ) ) {
			continue;
		}

		foreach ( $sp_players as $team_id => $team_rows ) {
			if ( ! is_array( $team_rows ) ) {
				continue;
			}
			foreach ( $team_rows as $player_id => $pdata ) {
				$pid = absint( $player_id );
				if ( $pid <= 0 || ! is_array( $pdata ) ) {
					continue;
				}
				$num  = isset( $pdata['number'] ) ? trim( (string) $pdata['number'] ) : '';
				$role = uss_sport_infer_role_from_number( $num );
				if ( $role >= 1 && $role <= 5 ) {
					if ( ! isset( $counts[ $pid ] ) ) {
						$counts[ $pid ] = array();
					}
					$counts[ $pid ][ $role ] = isset( $counts[ $pid ][ $role ] ) ? ( $counts[ $pid ][ $role ] + 1 ) : 1;
					if ( ! isset( $samples[ $pid ][ $role ] ) ) {
						$samples[ $pid ][ $role ] = $num;
					}
				}
			}
		}
	}

	$inferred = array();
	foreach ( $counts as $pid => $role_counts ) {
		arsort( $role_counts );
		$best_role        = (int) array_key_first( $role_counts );
		$inferred[ $pid ] = array(
			'role'          => $best_role,
			'sample_number' => isset( $samples[ $pid ][ $best_role ] ) ? $samples[ $pid ][ $best_role ] : '',
		);
	}

	return $inferred;
}

/**
 * Estrae lo staff Casa e Ospite dal formato SportsPress (array piatto con separatore "0").
 * Esempio SP: ["0","993","994","0","995","996"] => Home: [993,994], Away: [995,996].
 *
 * @param array $raw_staff Array restituito da get_post_meta($event_id, 'sp_staff', false).
 * @return array{home: int[], away: int[]}
 */
function uss_sport_migrator_split_sp_staff( array $raw_staff ) {
	$groups  = array();
	$current = array();
	$started = false;

	foreach ( $raw_staff as $val ) {
		$id = absint( $val );
		if ( 0 === $id ) {
			if ( $started ) {
				$groups[] = $current;
				$current  = array();
			}
			$started = true;
			continue;
		}
		$started   = true;
		$current[] = $id;
	}

	if ( $started ) {
		$groups[] = $current;
	}

	return array(
		'home' => isset( $groups[0] ) ? array_values( array_unique( $groups[0] ) ) : array(),
		'away' => isset( $groups[1] ) ? array_values( array_unique( $groups[1] ) ) : array(),
	);
}

/**
 * Estrae il punteggio numerico di una squadra da sp_results (coerente con single-sp_event.php).
 *
 * @param array $team_res Sotto-array sp_results[$team_id].
 * @return string Numero come stringa oppure '' se partita non giocata.
 */
function uss_sport_migrator_extract_team_score( $team_res ) {
	if ( ! is_array( $team_res ) ) {
		return '';
	}
	if ( isset( $team_res['goals'] ) && '' !== $team_res['goals'] && is_numeric( $team_res['goals'] ) ) {
		return (string) intval( $team_res['goals'] );
	}
	$nums = array_filter( $team_res, 'is_numeric' );
	if ( ! empty( $nums ) ) {
		return (string) intval( end( $nums ) );
	}
	return '';
}

/**
 * Mappa eventuali slug storici con refusi verso il nuovo slug corretto (+ redirect 301).
 *
 * @param string $legacy_slug Slug originale sp_event.
 * @return array{slug: string, redirected_from: string}
 */
function uss_sport_migrator_resolve_match_slug( $legacy_slug ) {
	$typo_map = array(
		'univesal-sport-sovizzo-vs-atletico-vicentino' => 'universal-sport-sovizzo-vs-atletico-vicentino',
	);

	if ( isset( $typo_map[ $legacy_slug ] ) ) {
		return array(
			'slug'            => $typo_map[ $legacy_slug ],
			'redirected_from' => $legacy_slug,
		);
	}

	return array(
		'slug'            => $legacy_slug,
		'redirected_from' => '',
	);
}

/**
 * Determina il ruolo base (1..5) da un elenco di sp_position legacy.
 *
 * @param int[]              $pos_ids       ID termini sp_position.
 * @param array<int, object> $pos_by_id     Mappa id => termine sp_position.
 * @return int 1..5 oppure 0.
 */
function uss_sport_migrator_role_from_sp_positions( array $pos_ids, array $pos_by_id ) {
	foreach ( $pos_ids as $pid ) {
		if ( ! isset( $pos_by_id[ $pid ] ) ) {
			continue;
		}
		$term = $pos_by_id[ $pid ];
		if ( preg_match( '/([1-5])/', $term->slug . ' ' . $term->name, $m ) ) {
			return (int) $m[1];
		}
	}
	return 0;
}

/* ==========================================================================
   MOTORE DI MIGRAZIONE (DRY-RUN + ESECUZIONE IDEMPOTENTE)
   ========================================================================== */

/**
 * Esegue la migrazione da SportsPress in modalità Dry-Run (sola analisi) oppure reale.
 *
 * @param bool $dry_run True = anteprima senza modifiche DB; False = esegue upsert idempotente.
 * @return array<string, mixed> Report strutturato completo.
 */
function uss_sport_run_migration( $dry_run = true ) {
	$report = array(
		'dry_run'          => (bool) $dry_run,
		'counts'           => array(
			'seasons'      => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'competitions' => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'venues'       => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'teams'        => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'players'      => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'staff'        => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'matches'      => array( 'total' => 0, 'create' => 0, 'update' => 0 ),
			'roster_rows'  => 0,
			'tables'       => 0,
		),
		'venues_detail'    => array(),
		'inferred_roles'   => array(),
		'unknown_roles'    => array(),
		'slug_redirects'   => array(),
		'matches_detail'   => array(),
		'warnings'         => array(),
		'settings_updated' => array(),
	);

	// Carica tutte le sorgenti legacy in sola lettura.
	$sp_seasons   = uss_sport_migrator_get_legacy_terms( 'sp_season' );
	$sp_leagues   = uss_sport_migrator_get_legacy_terms( 'sp_league' );
	$sp_venues    = uss_sport_migrator_get_legacy_terms( 'sp_venue' );
	$sp_positions = uss_sport_migrator_get_legacy_terms( 'sp_position' );
	$sp_roles     = uss_sport_migrator_get_legacy_terms( 'sp_role' );
	$sp_teams     = uss_sport_migrator_get_legacy_posts( 'sp_team', array( 'publish' ) );
	$sp_players   = uss_sport_migrator_get_legacy_posts( 'sp_player', array( 'publish' ) );
	$sp_staffs    = uss_sport_migrator_get_legacy_posts( 'sp_staff', array( 'publish' ) );
	$sp_events    = uss_sport_migrator_get_legacy_posts( 'sp_event', array( 'publish', 'future' ) );
	$sp_tables    = uss_sport_migrator_get_legacy_posts( 'sp_table', array( 'publish' ) );

	$pos_by_id = array();
	foreach ( $sp_positions as $p ) {
		$pos_by_id[ absint( $p->term_id ) ] = $p;
	}
	$staff_role_by_id = array();
	foreach ( $sp_roles as $r ) {
		$staff_role_by_id[ absint( $r->term_id ) ] = $r;
	}
	$team_titles_by_legacy_id = array();
	foreach ( $sp_teams as $t ) {
		$team_titles_by_legacy_id[ absint( $t->ID ) ] = $t->post_title;
	}

	// Indici ausiliari: iframe tribe_venue e inferenza ruoli dai numeri maglia nelle partite.
	$tec_venue_index      = uss_sport_migrator_index_tec_venues();
	$inferred_roles_map   = uss_sport_migrator_infer_player_roles_from_events( $sp_events );
	$default_tiebreaker   = uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' );

	// Mappa stagioni per lega (dedotta dagli eventi/tabelle legacy).
	$league_to_legacy_season = array();
	foreach ( array_merge( $sp_tables, $sp_events ) as $item ) {
		$l_ids = uss_sport_migrator_get_legacy_post_term_ids( $item->ID, 'sp_league' );
		$s_ids = uss_sport_migrator_get_legacy_post_term_ids( $item->ID, 'sp_season' );
		if ( ! empty( $l_ids ) && ! empty( $s_ids ) ) {
			foreach ( $l_ids as $lid ) {
				$league_to_legacy_season[ $lid ] = $s_ids[0];
			}
		}
	}

	// Mappa figli per lega (per distinguere tornei a gironi da campionati singoli).
	$league_has_children = array();
	foreach ( $sp_leagues as $lg ) {
		if ( absint( $lg->parent ) > 0 ) {
			$league_has_children[ absint( $lg->parent ) ] = true;
		}
	}

	// Mappe ID legacy -> ID nuovo.
	$season_map = array();
	$comp_map   = array();
	$venue_map  = array();
	$team_map   = array();
	$player_map = array();
	$staff_map  = array();

	// 1. STAGIONI (sp_season -> uss_season)
	$report['counts']['seasons']['total'] = count( $sp_seasons );
	foreach ( $sp_seasons as $season ) {
		$legacy_id   = absint( $season->term_id );
		$existing_id = uss_sport_migrator_find_existing_term( 'uss_season', $legacy_id, $season->slug );

		if ( $existing_id ) {
			$report['counts']['seasons']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_term( $new_id, 'uss_season', array( 'name' => $season->name ) );
				update_term_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			}
		} else {
			$report['counts']['seasons']['create']++;
			if ( ! $dry_run ) {
				$res = wp_insert_term( $season->name, 'uss_season', array( 'slug' => $season->slug ) );
				if ( is_wp_error( $res ) ) {
					$report['warnings'][] = 'Errore creazione stagione ' . $season->name . ': ' . $res->get_error_message();
					continue;
				}
				$new_id = absint( $res['term_id'] );
				update_term_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			} else {
				$new_id = $legacy_id;
			}
		}
		$season_map[ $legacy_id ] = $new_id;
	}

	// 2. COMPETIZIONI (sp_league -> uss_competition, padri prima dei figli)
	$report['counts']['competitions']['total'] = count( $sp_leagues );
	$pending_leagues                           = $sp_leagues;
	$max_passes                                = 5;
	$pass                                      = 0;

	while ( ! empty( $pending_leagues ) && $pass < $max_passes ) {
		$pass++;
		$next_pending = array();

		foreach ( $pending_leagues as $league ) {
			$legacy_id        = absint( $league->term_id );
			$legacy_parent_id = absint( $league->parent );

			if ( $legacy_parent_id > 0 && ! isset( $comp_map[ $legacy_parent_id ] ) && $pass < $max_passes ) {
				$next_pending[] = $league;
				continue;
			}

			$new_parent_id = ( $legacy_parent_id > 0 && isset( $comp_map[ $legacy_parent_id ] ) ) ? $comp_map[ $legacy_parent_id ] : 0;
			$existing_id   = uss_sport_migrator_find_existing_term( 'uss_competition', $legacy_id, $league->slug );

			$legacy_status = get_term_meta( $legacy_id, 'league_status', true );
			$status        = in_array( $legacy_status, array( 'in_corso', 'non_iniziata', 'finita' ), true ) ? $legacy_status : 'in_corso';
			$hidden        = '1' === (string) get_term_meta( $legacy_id, 'league_hide', true ) ? '1' : '0';

			if ( ! empty( $league_has_children[ $legacy_id ] ) ) {
				$comp_type = 'torneo_gironi';
			} elseif ( preg_match( '/amichevol|triangolar|rassegna/i', $league->name . ' ' . $league->slug ) ) {
				$comp_type = 'rassegna_amichevole';
			} else {
				$comp_type = 'campionato';
			}

			$mapped_season_id = 0;
			if ( isset( $league_to_legacy_season[ $legacy_id ] ) && isset( $season_map[ $league_to_legacy_season[ $legacy_id ] ] ) ) {
				$mapped_season_id = $season_map[ $league_to_legacy_season[ $legacy_id ] ];
			} elseif ( $legacy_parent_id > 0 && isset( $league_to_legacy_season[ $legacy_parent_id ] ) && isset( $season_map[ $league_to_legacy_season[ $legacy_parent_id ] ] ) ) {
				$mapped_season_id = $season_map[ $league_to_legacy_season[ $legacy_parent_id ] ];
			}

			if ( $existing_id ) {
				$report['counts']['competitions']['update']++;
				$new_id = $existing_id;
				if ( ! $dry_run ) {
					wp_update_term(
						$new_id,
						'uss_competition',
						array(
							'name'   => $league->name,
							'parent' => $new_parent_id,
						)
					);
				}
			} else {
				$report['counts']['competitions']['create']++;
				if ( ! $dry_run ) {
					$res = wp_insert_term(
						$league->name,
						'uss_competition',
						array(
							'slug'   => $league->slug,
							'parent' => $new_parent_id,
						)
					);
					if ( is_wp_error( $res ) ) {
						$report['warnings'][] = 'Errore creazione competizione ' . $league->name . ': ' . $res->get_error_message();
						continue;
					}
					$new_id = absint( $res['term_id'] );
				} else {
					$new_id = $legacy_id;
				}
			}

			if ( ! $dry_run ) {
				update_term_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
				update_term_meta( $new_id, 'comp_status', $status );
				update_term_meta( $new_id, 'comp_hidden', $hidden );
				if ( '' === (string) get_term_meta( $new_id, 'comp_type', true ) ) {
					update_term_meta( $new_id, 'comp_type', $comp_type );
				}
				if ( '' === (string) get_term_meta( $new_id, 'comp_has_standings', true ) ) {
					update_term_meta( $new_id, 'comp_has_standings', '1' );
				}
				if ( '' === (string) get_term_meta( $new_id, 'comp_standings_mode', true ) ) {
					update_term_meta( $new_id, 'comp_standings_mode', 'auto' );
				}
				if ( '' === (string) get_term_meta( $new_id, 'comp_tiebreaker', true ) ) {
					update_term_meta( $new_id, 'comp_tiebreaker', $default_tiebreaker );
				}
				if ( $mapped_season_id > 0 ) {
					update_term_meta( $new_id, 'comp_season_id', $mapped_season_id );
				}
			}

			$comp_map[ $legacy_id ] = $new_id;
		}

		$pending_leagues = $next_pending;
	}

	// 3. CAMPI / PALESTRE (sp_venue -> uss_venue + copia iframe da tribe_venue)
	$report['counts']['venues']['total'] = count( $sp_venues );
	foreach ( $sp_venues as $venue ) {
		$legacy_id   = absint( $venue->term_id );
		$existing_id = uss_sport_migrator_find_existing_term( 'uss_venue', $legacy_id, $venue->slug );
		$sp_meta     = get_option( 'taxonomy_' . $legacy_id, array() );
		$address     = ( is_array( $sp_meta ) && isset( $sp_meta['sp_address'] ) ) ? sanitize_text_field( $sp_meta['sp_address'] ) : '';
		$lat         = ( is_array( $sp_meta ) && isset( $sp_meta['sp_latitude'] ) ) ? preg_replace( '/[^0-9.\-]/', '', (string) $sp_meta['sp_latitude'] ) : '';
		$lng         = ( is_array( $sp_meta ) && isset( $sp_meta['sp_longitude'] ) ) ? preg_replace( '/[^0-9.\-]/', '', (string) $sp_meta['sp_longitude'] ) : '';

		// Match automatico con tribe_venue per copiare l'iframe Google Maps già pronto e compatibile Complianz.
		$norm_key      = uss_sport_normalize_key( $venue->name, true );
		$matched_tec   = isset( $tec_venue_index[ $norm_key ] ) ? $tec_venue_index[ $norm_key ] : null;
		$iframe_clean  = $matched_tec ? $matched_tec['iframe'] : '';

		$report['venues_detail'][] = array(
			'name'         => $venue->name,
			'address'      => $address,
			'action'       => $existing_id ? 'update' : 'create',
			'tec_match'    => $matched_tec ? $matched_tec['title'] : '',
			'has_iframe'   => ( '' !== $iframe_clean ),
		);

		if ( $existing_id ) {
			$report['counts']['venues']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_term( $new_id, 'uss_venue', array( 'name' => $venue->name ) );
			}
		} else {
			$report['counts']['venues']['create']++;
			if ( ! $dry_run ) {
				$res = wp_insert_term( $venue->name, 'uss_venue', array( 'slug' => $venue->slug ) );
				if ( is_wp_error( $res ) ) {
					$report['warnings'][] = 'Errore creazione campo ' . $venue->name . ': ' . $res->get_error_message();
					continue;
				}
				$new_id = absint( $res['term_id'] );
			} else {
				$new_id = $legacy_id;
			}
		}

		if ( ! $dry_run ) {
			update_term_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			if ( '' !== $address ) {
				update_term_meta( $new_id, 'venue_address', $address );
			}
			if ( '' !== $lat ) {
				update_term_meta( $new_id, 'venue_lat', $lat );
			}
			if ( '' !== $lng ) {
				update_term_meta( $new_id, 'venue_lng', $lng );
			}
			if ( '' !== $iframe_clean && '' === (string) get_term_meta( $new_id, 'venue_map_iframe', true ) ) {
				update_term_meta( $new_id, 'venue_map_iframe', $iframe_clean );
			}
		}

		$venue_map[ $legacy_id ] = $new_id;
	}

	// 4. SQUADRE (sp_team -> uss_team, riutilizzo _thumbnail_id Media Library)
	$report['counts']['teams']['total'] = count( $sp_teams );
	foreach ( $sp_teams as $team ) {
		$legacy_id   = absint( $team->ID );
		$existing_id = uss_sport_migrator_find_existing_post( 'uss_team', $legacy_id, $team->post_name );
		$thumb_id    = absint( get_post_thumbnail_id( $legacy_id ) );
		$legacy_lgs  = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_league' );
		$new_comp_ids = array();
		foreach ( $legacy_lgs as $lid ) {
			if ( isset( $comp_map[ $lid ] ) ) {
				$new_comp_ids[] = $comp_map[ $lid ];
			}
		}

		if ( $existing_id ) {
			$report['counts']['teams']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_post(
					array(
						'ID'         => $new_id,
						'post_title' => $team->post_title,
					)
				);
			}
		} else {
			$report['counts']['teams']['create']++;
			if ( ! $dry_run ) {
				$new_id = wp_insert_post(
					array(
						'post_type'   => 'uss_team',
						'post_status' => 'publish',
						'post_title'  => $team->post_title,
						'post_name'   => $team->post_name,
					),
					true
				);
				if ( is_wp_error( $new_id ) ) {
					$report['warnings'][] = 'Errore creazione squadra ' . $team->post_title . ': ' . $new_id->get_error_message();
					continue;
				}
				$new_id = absint( $new_id );
			} else {
				$new_id = $legacy_id;
			}
		}

		if ( ! $dry_run ) {
			update_post_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			if ( $thumb_id > 0 ) {
				set_post_thumbnail( $new_id, $thumb_id );
			}
			if ( ! empty( $new_comp_ids ) ) {
				wp_set_object_terms( $new_id, $new_comp_ids, 'uss_competition', false );
			}
		}

		$team_map[ $legacy_id ] = $new_id;
	}

	// 5. GIOCATORI (sp_player -> uss_player + inferenza ruolo base 1..5 da numero maglia per avversari)
	$report['counts']['players']['total'] = count( $sp_players );
	$player_role_map                      = array();

	foreach ( $sp_players as $player ) {
		$legacy_id   = absint( $player->ID );
		$existing_id = uss_sport_migrator_find_existing_post( 'uss_player', $legacy_id, $player->post_name );

		$raw_teams = get_post_meta( $legacy_id, 'sp_team', false );
		$new_tids  = array();
		foreach ( (array) $raw_teams as $rt ) {
			$rt_id = absint( $rt );
			if ( $rt_id > 0 && isset( $team_map[ $rt_id ] ) ) {
				$new_tids[] = $team_map[ $rt_id ];
			}
		}
		$new_tids = array_values( array_unique( $new_tids ) );

		$pos_ids = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_position' );
		$role    = uss_sport_migrator_role_from_sp_positions( $pos_ids, $pos_by_id );

		if ( 0 === $role ) {
			if ( isset( $inferred_roles_map[ $legacy_id ] ) ) {
				$role = (int) $inferred_roles_map[ $legacy_id ]['role'];
				$report['inferred_roles'][] = array(
					'name'          => $player->post_title,
					'role'          => $role,
					'sample_number' => $inferred_roles_map[ $legacy_id ]['sample_number'],
				);
			} else {
				$report['unknown_roles'][] = $player->post_title;
			}
		}

		$player_role_map[ $legacy_id ] = $role;

		if ( $existing_id ) {
			$report['counts']['players']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_post(
					array(
						'ID'         => $new_id,
						'post_title' => $player->post_title,
					)
				);
			}
		} else {
			$report['counts']['players']['create']++;
			if ( ! $dry_run ) {
				$new_id = wp_insert_post(
					array(
						'post_type'   => 'uss_player',
						'post_status' => 'publish',
						'post_title'  => $player->post_title,
						'post_name'   => $player->post_name,
					),
					true
				);
				if ( is_wp_error( $new_id ) ) {
					$report['warnings'][] = 'Errore creazione giocatore ' . $player->post_title . ': ' . $new_id->get_error_message();
					continue;
				}
				$new_id = absint( $new_id );
			} else {
				$new_id = $legacy_id;
			}
		}

		if ( ! $dry_run ) {
			update_post_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			update_post_meta( $new_id, '_uss_role', $role );
			update_post_meta( $new_id, '_uss_team_ids', $new_tids );
		}

		$player_map[ $legacy_id ] = $new_id;
	}

	// 6. STAFF TECNICO (sp_staff -> uss_staff)
	$report['counts']['staff']['total'] = count( $sp_staffs );
	foreach ( $sp_staffs as $staff ) {
		$legacy_id   = absint( $staff->ID );
		$existing_id = uss_sport_migrator_find_existing_post( 'uss_staff', $legacy_id, $staff->post_name );

		$raw_teams = get_post_meta( $legacy_id, 'sp_team', false );
		$new_tids  = array();
		foreach ( (array) $raw_teams as $rt ) {
			$rt_id = absint( $rt );
			if ( $rt_id > 0 && isset( $team_map[ $rt_id ] ) ) {
				$new_tids[] = $team_map[ $rt_id ];
			}
		}
		$new_tids = array_values( array_unique( $new_tids ) );

		$r_ids      = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_role' );
		$staff_role = 'allenatore';
		if ( ! empty( $r_ids ) && isset( $staff_role_by_id[ $r_ids[0] ] ) ) {
			$r_slug = strtolower( $staff_role_by_id[ $r_ids[0] ]->slug );
			if ( strpos( $r_slug, 'dirigent' ) !== false ) {
				$staff_role = 'dirigente';
			} elseif ( strpos( $r_slug, 'vice' ) !== false ) {
				$staff_role = 'vice_allenatore';
			} else {
				$staff_role = 'allenatore';
			}
		}

		if ( $existing_id ) {
			$report['counts']['staff']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_post(
					array(
						'ID'         => $new_id,
						'post_title' => $staff->post_title,
					)
				);
			}
		} else {
			$report['counts']['staff']['create']++;
			if ( ! $dry_run ) {
				$new_id = wp_insert_post(
					array(
						'post_type'   => 'uss_staff',
						'post_status' => 'publish',
						'post_title'  => $staff->post_title,
						'post_name'   => $staff->post_name,
					),
					true
				);
				if ( is_wp_error( $new_id ) ) {
					$report['warnings'][] = 'Errore creazione staff ' . $staff->post_title . ': ' . $new_id->get_error_message();
					continue;
				}
				$new_id = absint( $new_id );
			} else {
				$new_id = $legacy_id;
			}
		}

		if ( ! $dry_run ) {
			update_post_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			update_post_meta( $new_id, '_uss_staff_role', $staff_role );
			update_post_meta( $new_id, '_uss_team_ids', $new_tids );
		}

		$staff_map[ $legacy_id ] = $new_id;
	}

	// 7. PARTITE (sp_event -> uss_match + righe wp_uss_match_players)
	$report['counts']['matches']['total'] = count( $sp_events );
	$redirects_to_save                    = get_option( 'uss_sport_slug_redirects', array() );
	if ( ! is_array( $redirects_to_save ) ) {
		$redirects_to_save = array();
	}

	foreach ( $sp_events as $event ) {
		$legacy_id     = absint( $event->ID );
		$slug_resolved = uss_sport_migrator_resolve_match_slug( $event->post_name );
		$target_slug   = $slug_resolved['slug'];

		if ( '' !== $slug_resolved['redirected_from'] ) {
			$report['slug_redirects'][ $slug_resolved['redirected_from'] ] = $target_slug;
			$redirects_to_save[ $slug_resolved['redirected_from'] ]        = $target_slug;
		}

		$existing_id = uss_sport_migrator_find_existing_post( 'uss_match', $legacy_id, $target_slug );

		$raw_teams = array_values( array_filter( array_map( 'absint', (array) get_post_meta( $legacy_id, 'sp_team', false ) ) ) );
		$old_home  = isset( $raw_teams[0] ) ? $raw_teams[0] : 0;
		$old_away  = isset( $raw_teams[1] ) ? $raw_teams[1] : 0;
		$new_home  = ( $old_home && isset( $team_map[ $old_home ] ) ) ? $team_map[ $old_home ] : 0;
		$new_away  = ( $old_away && isset( $team_map[ $old_away ] ) ) ? $team_map[ $old_away ] : 0;

		$sp_results = get_post_meta( $legacy_id, 'sp_results', true );
		$home_res   = ( is_array( $sp_results ) && $old_home && isset( $sp_results[ $old_home ] ) ) ? $sp_results[ $old_home ] : array();
		$away_res   = ( is_array( $sp_results ) && $old_away && isset( $sp_results[ $old_away ] ) ) ? $sp_results[ $old_away ] : array();

		$home_score = uss_sport_migrator_extract_team_score( $home_res );
		$away_score = uss_sport_migrator_extract_team_score( $away_res );
		$is_played  = ( '' !== $home_score && '' !== $away_score );
		$status     = $is_played ? 'played' : 'scheduled';

		$periods = array(
			'q1_home'        => ( isset( $home_res['firsthalf'] ) && '' !== $home_res['firsthalf'] ) ? (string) intval( $home_res['firsthalf'] ) : '',
			'q1_away'        => ( isset( $away_res['firsthalf'] ) && '' !== $away_res['firsthalf'] ) ? (string) intval( $away_res['firsthalf'] ) : '',
			'q2_home'        => ( isset( $home_res['secondhalf'] ) && '' !== $home_res['secondhalf'] ) ? (string) intval( $home_res['secondhalf'] ) : '',
			'q2_away'        => ( isset( $away_res['secondhalf'] ) && '' !== $away_res['secondhalf'] ) ? (string) intval( $away_res['secondhalf'] ) : '',
			'q3_home'        => ( isset( $home_res['tempo'] ) && '' !== $home_res['tempo'] ) ? (string) intval( $home_res['tempo'] ) : '',
			'q3_away'        => ( isset( $away_res['tempo'] ) && '' !== $away_res['tempo'] ) ? (string) intval( $away_res['tempo'] ) : '',
			'q4_home'        => ( isset( $home_res['fourt'] ) && '' !== $home_res['fourt'] ) ? (string) intval( $home_res['fourt'] ) : '',
			'q4_away'        => ( isset( $away_res['fourt'] ) && '' !== $away_res['fourt'] ) ? (string) intval( $away_res['fourt'] ) : '',
			'ot1_home'       => '',
			'ot1_away'       => '',
			'ot2_home'       => '',
			'ot2_away'       => '',
			'pens_home'      => '',
			'pens_away'      => '',
			'decided_by'     => 'regular',
			'own_goals_home' => 0,
			'own_goals_away' => 0,
		);

		// Staff Casa / Ospite dal formato SportsPress con separatore "0".
		$sp_staff_raw = (array) get_post_meta( $legacy_id, 'sp_staff', false );
		$split_staff  = uss_sport_migrator_split_sp_staff( $sp_staff_raw );
		$staff_home   = array();
		$staff_away   = array();
		foreach ( $split_staff['home'] as $old_sid ) {
			if ( isset( $staff_map[ $old_sid ] ) ) {
				$staff_home[] = $staff_map[ $old_sid ];
			}
		}
		foreach ( $split_staff['away'] as $old_sid ) {
			if ( isset( $staff_map[ $old_sid ] ) ) {
				$staff_away[] = $staff_map[ $old_sid ];
			}
		}

		// Distinta giocatori (sp_players -> wp_uss_match_players).
		$sp_players_meta  = get_post_meta( $legacy_id, 'sp_players', true );
		$roster_rows      = array();
		$home_roster_cnt  = 0;
		$away_roster_cnt  = 0;
		$home_goals_sum   = 0;
		$away_goals_sum   = 0;
		$sort_idx         = 0;

		if ( is_array( $sp_players_meta ) ) {
			$ordered_team_pairs = array(
				array( 'old' => $old_home, 'new' => $new_home, 'side' => 'home' ),
				array( 'old' => $old_away, 'new' => $new_away, 'side' => 'away' ),
			);

			foreach ( $ordered_team_pairs as $pair ) {
				$old_tid = $pair['old'];
				$new_tid = $pair['new'];
				if ( ! $old_tid || ! $new_tid || ! isset( $sp_players_meta[ $old_tid ] ) || ! is_array( $sp_players_meta[ $old_tid ] ) ) {
					continue;
				}

				foreach ( $sp_players_meta[ $old_tid ] as $old_pid => $pdata ) {
					$old_pid = absint( $old_pid );
					if ( $old_pid <= 0 || ! is_array( $pdata ) || ! isset( $player_map[ $old_pid ] ) ) {
						continue;
					}

					$p_status = isset( $pdata['status'] ) ? (string) $pdata['status'] : 'lineup';
					$p_sub    = isset( $pdata['sub'] ) ? intval( $pdata['sub'] ) : 0;
					$p_goals  = ( isset( $pdata['goals'] ) && is_numeric( $pdata['goals'] ) ) ? max( 0, intval( $pdata['goals'] ) ) : 0;
					$played   = ( 'sub' === $p_status && $p_sub <= 0 && 0 === $p_goals ) ? 0 : 1;
					$number   = isset( $pdata['number'] ) ? trim( (string) $pdata['number'] ) : '';

					// Priorità ruolo: posizione sulla riga gara -> profilo giocatore migrato -> prima cifra maglia.
					$role_group = 0;
					if ( ! empty( $pdata['position'] ) ) {
						$row_pos_ids = array_map( 'absint', (array) $pdata['position'] );
						$role_group  = uss_sport_migrator_role_from_sp_positions( $row_pos_ids, $pos_by_id );
					}
					if ( 0 === $role_group && ! empty( $player_role_map[ $old_pid ] ) ) {
						$role_group = (int) $player_role_map[ $old_pid ];
					}
					if ( 0 === $role_group ) {
						$role_group = uss_sport_infer_role_from_number( $number );
					}

					$roster_rows[] = array(
						'team_id'         => $new_tid,
						'player_id'       => $player_map[ $old_pid ],
						'jersey_number'   => $number,
						'role_group'      => $role_group,
						'played'          => $played,
						'goals'           => $p_goals,
						'penalty_goals'   => 0,
						'is_captain'      => 0,
						'is_vice_captain' => 0,
						'sort_order'      => $sort_idx++,
					);

					if ( 'home' === $pair['side'] ) {
						$home_roster_cnt++;
						$home_goals_sum += $p_goals;
					} else {
						$away_roster_cnt++;
						$away_goals_sum += $p_goals;
					}
				}
			}
		}

		$report['counts']['roster_rows'] += count( $roster_rows );

		// Verifica quadratura gol distinta vs punteggio (solo informativa se la distinta è compilata).
		$match_note = '';
		if ( $is_played ) {
			$notes = array();
			if ( $home_roster_cnt > 0 && $home_goals_sum !== intval( $home_score ) ) {
				$notes[] = sprintf( 'Casa: somma gol distinta (%d) ≠ punteggio (%d)', $home_goals_sum, intval( $home_score ) );
			}
			if ( $away_roster_cnt > 0 && $away_goals_sum !== intval( $away_score ) ) {
				$notes[] = sprintf( 'Ospite: somma gol distinta (%d) ≠ punteggio (%d)', $away_goals_sum, intval( $away_score ) );
			}
			$match_note = implode( ' | ', $notes );
		}

		// Tassonomie della partita.
		$old_lgs      = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_league' );
		$old_seasons  = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_season' );
		$old_venues   = uss_sport_migrator_get_legacy_post_term_ids( $legacy_id, 'sp_venue' );
		$new_comp_ids = array();
		foreach ( $old_lgs as $lid ) {
			if ( isset( $comp_map[ $lid ] ) ) {
				$new_comp_ids[] = $comp_map[ $lid ];
			}
		}
		$new_season_ids = array();
		foreach ( $old_seasons as $sid ) {
			if ( isset( $season_map[ $sid ] ) ) {
				$new_season_ids[] = $season_map[ $sid ];
			}
		}
		$new_venue_ids = array();
		foreach ( $old_venues as $vid ) {
			if ( isset( $venue_map[ $vid ] ) ) {
				$new_venue_ids[] = $venue_map[ $vid ];
			}
		}

		$report['matches_detail'][] = array(
			'legacy_id'  => $legacy_id,
			'title'      => $event->post_title,
			'date'       => $event->post_date,
			'slug'       => $target_slug,
			'action'     => $existing_id ? 'update' : 'create',
			'home_name'  => isset( $team_titles_by_legacy_id[ $old_home ] ) ? $team_titles_by_legacy_id[ $old_home ] : '#' . $old_home,
			'away_name'  => isset( $team_titles_by_legacy_id[ $old_away ] ) ? $team_titles_by_legacy_id[ $old_away ] : '#' . $old_away,
			'score'      => $is_played ? ( $home_score . ' - ' . $away_score ) : 'Programmata',
			'rosters'    => $home_roster_cnt . ' / ' . $away_roster_cnt,
			'staff'      => count( $staff_home ) . ' / ' . count( $staff_away ),
			'note'       => $match_note,
		);

		if ( $existing_id ) {
			$report['counts']['matches']['update']++;
			$new_id = $existing_id;
			if ( ! $dry_run ) {
				wp_update_post(
					array(
						'ID'            => $new_id,
						'post_title'    => $event->post_title,
						'post_name'     => $target_slug,
						'post_status'   => 'publish',
						'post_date'     => $event->post_date,
						'post_date_gmt' => $event->post_date_gmt,
					)
				);
			}
		} else {
			$report['counts']['matches']['create']++;
			if ( ! $dry_run ) {
				$new_id = wp_insert_post(
					array(
						'post_type'     => 'uss_match',
						'post_status'   => 'publish',
						'post_title'    => $event->post_title,
						'post_name'     => $target_slug,
						'post_date'     => $event->post_date,
						'post_date_gmt' => $event->post_date_gmt,
					),
					true
				);
				if ( is_wp_error( $new_id ) ) {
					$report['warnings'][] = 'Errore creazione partita ' . $event->post_title . ': ' . $new_id->get_error_message();
					continue;
				}
				$new_id = absint( $new_id );
			} else {
				$new_id = $legacy_id;
			}
		}

		if ( ! $dry_run ) {
			update_post_meta( $new_id, '_uss_legacy_sp_id', $legacy_id );
			update_post_meta( $new_id, '_uss_home_team_id', $new_home );
			update_post_meta( $new_id, '_uss_away_team_id', $new_away );
			update_post_meta( $new_id, '_uss_status', $status );
			update_post_meta( $new_id, '_uss_match_date', $event->post_date );
			update_post_meta( $new_id, '_uss_round_label', sanitize_text_field( trim( (string) $event->post_excerpt ) ) );
			update_post_meta( $new_id, '_uss_home_score', $home_score );
			update_post_meta( $new_id, '_uss_away_score', $away_score );
			update_post_meta( $new_id, '_uss_periods', $periods );
			update_post_meta( $new_id, '_uss_staff_home', $staff_home );
			update_post_meta( $new_id, '_uss_staff_away', $staff_away );

			if ( ! metadata_exists( 'post', $new_id, '_uss_links' ) ) {
				update_post_meta(
					$new_id,
					'_uss_links',
					array(
						'news_id'      => 0,
						'gallery_id'   => 0,
						'tec_event_id' => 0,
						'youtube_url'  => '',
					)
				);
			}

			wp_set_object_terms( $new_id, $new_comp_ids, 'uss_competition', false );
			wp_set_object_terms( $new_id, $new_season_ids, 'uss_season', false );
			wp_set_object_terms( $new_id, $new_venue_ids, 'uss_venue', false );

			uss_sport_replace_match_players( $new_id, $roster_rows );
		}
	}

	// 8. TABELLE CLASSIFICA (sp_table -> rettifiche/penalizzazioni su uss_competition)
	$report['counts']['tables'] = count( $sp_tables );
	foreach ( $sp_tables as $tbl ) {
		$tbl_leagues = uss_sport_migrator_get_legacy_post_term_ids( $tbl->ID, 'sp_league' );
		$sp_adj      = get_post_meta( $tbl->ID, 'sp_adjustments', true );
		if ( empty( $tbl_leagues ) || ! is_array( $sp_adj ) || empty( $sp_adj ) ) {
			continue;
		}

		$clean_adj = array();
		foreach ( $sp_adj as $old_tid => $adj_cols ) {
			$old_tid = absint( $old_tid );
			if ( ! $old_tid || ! isset( $team_map[ $old_tid ] ) || ! is_array( $adj_cols ) ) {
				continue;
			}
			$pts_adj = isset( $adj_cols['pts'] ) && is_numeric( $adj_cols['pts'] ) ? intval( $adj_cols['pts'] ) : 0;
			if ( 0 !== $pts_adj ) {
				$clean_adj[ $team_map[ $old_tid ] ] = array(
					'pts_adj' => $pts_adj,
					'note'    => 'Migrato da SportsPress',
				);
			}
		}

		if ( ! $dry_run && ! empty( $clean_adj ) ) {
			foreach ( $tbl_leagues as $lid ) {
				if ( isset( $comp_map[ $lid ] ) ) {
					update_term_meta( $comp_map[ $lid ], 'comp_adjustments', $clean_adj );
				}
			}
		}
	}

	// 9. Salvataggio redirect 301, auto-inizializzazione squadra principale e invalidazione cache O(1).
	if ( ! $dry_run ) {
		if ( ! empty( $redirects_to_save ) ) {
			update_option( 'uss_sport_slug_redirects', $redirects_to_save, true );
		}

		$settings = uss_sport_get_settings();
		$changed  = false;

		if ( empty( $settings['primary_team_id'] ) ) {
			$primary_new_id = 0;
			if ( isset( $team_map[377] ) ) {
				$primary_new_id = $team_map[377];
			} else {
				foreach ( $sp_teams as $t ) {
					if ( 'asd-universal-sport-sovizzo' === $t->post_name && isset( $team_map[ absint( $t->ID ) ] ) ) {
						$primary_new_id = $team_map[ absint( $t->ID ) ];
						break;
					}
				}
			}
			if ( $primary_new_id > 0 ) {
				$settings['primary_team_id']  = $primary_new_id;
				$changed                      = true;
				$report['settings_updated'][] = 'Squadra principale impostata automaticamente su Universal Sport Sovizzo (ID #' . $primary_new_id . ').';
			}
		}

		if ( $changed ) {
			update_option( 'uss_sport_settings', $settings, true );
		}

		uss_sport_bump_cache();
	}

	return $report;
}

/* ==========================================================================
   INTERFACCIA WP ADMIN (DRY-RUN + ESECUZIONE)
   ========================================================================== */

/**
 * Renderizza la schermata WP Admin del Migratore SportsPress.
 *
 * @return void
 */
function uss_sport_render_migrator_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Permessi insufficienti.' );
	}

	$report = null;
	$mode   = '';

	if ( isset( $_POST['uss_migrator_action'] ) ) {
		check_admin_referer( 'uss_sport_migrator_nonce_action', 'uss_sport_migrator_nonce' );
		$mode = sanitize_key( wp_unslash( $_POST['uss_migrator_action'] ) );
		if ( 'dry_run' === $mode ) {
			$report = uss_sport_run_migration( true );
		} elseif ( 'execute' === $mode ) {
			$report = uss_sport_run_migration( false );
		}
	}
	?>
	<div class="wrap">
		<h1>Migrazione da SportsPress — Calcio Universale</h1>

		<div class="notice notice-info">
			<p>
				<strong>Sicuro, non distruttivo e idempotente:</strong> questo strumento legge i dati SportsPress esistenti
				senza modificare né cancellare alcun record di SportsPress. Puoi eseguire prima un <strong>Dry-Run</strong>
				(nessuna scrittura nel database) e ripetere la migrazione più volte senza creare duplicati.
			</p>
		</div>

		<form method="post" style="margin:20px 0;display:flex;gap:12px;align-items:center;">
			<?php wp_nonce_field( 'uss_sport_migrator_nonce_action', 'uss_sport_migrator_nonce' ); ?>
			<button type="submit" name="uss_migrator_action" value="dry_run" class="button button-secondary button-hero">
				1. Esegui Dry-Run (Anteprima senza scrittura)
			</button>
			<button type="submit" name="uss_migrator_action" value="execute" class="button button-primary button-hero" onclick="return confirm('Avviare la migrazione idempotente da SportsPress nei nuovi contenuti Calcio Universale? I dati SportsPress originali resteranno intatti.');">
				2. Esegui Migrazione Reale
			</button>
		</form>

		<?php if ( is_array( $report ) ) : ?>
			<?php if ( $report['dry_run'] ) : ?>
				<div class="notice notice-warning">
					<p><strong>MODALITÀ DRY-RUN (Anteprima):</strong> nessuna modifica è stata scritta nel database. Verifica i conteggi e i dettagli qui sotto prima di lanciare la migrazione reale.</p>
				</div>
			<?php else : ?>
				<div class="notice notice-success">
					<p><strong>MIGRAZIONE COMPLETATA CON SUCCESSO!</strong> Cache O(1) invalidata automaticamente. I dati originali SportsPress sono rimasti intatti.</p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $report['settings_updated'] ) ) : ?>
				<div class="notice notice-info">
					<ul style="margin:6px 0;">
						<?php foreach ( $report['settings_updated'] as $msg ) : ?>
							<li><?php echo esc_html( $msg ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $report['warnings'] ) ) : ?>
				<div class="notice notice-error">
					<p><strong>Avvisi / Errori:</strong></p>
					<ul>
						<?php foreach ( $report['warnings'] as $w ) : ?>
							<li><?php echo esc_html( $w ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<h2>Riepilogo Entità</h2>
			<table class="widefat striped" style="max-width:750px;margin-bottom:24px;">
				<thead>
					<tr>
						<th>Entità</th>
						<th>Trovate in SportsPress</th>
						<th><?php echo $report['dry_run'] ? 'Da creare' : 'Create'; ?></th>
						<th><?php echo $report['dry_run'] ? 'Da aggiornare' : 'Aggiornate'; ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$entity_labels = array(
						'seasons'      => 'Stagioni (uss_season)',
						'competitions' => 'Competizioni / Gironi (uss_competition)',
						'venues'       => 'Campi / Palestre (uss_venue)',
						'teams'        => 'Squadre (uss_team)',
						'players'      => 'Giocatori (uss_player)',
						'staff'        => 'Staff Tecnico (uss_staff)',
						'matches'      => 'Partite (uss_match)',
					);
					foreach ( $entity_labels as $ekey => $elabel ) :
						$c = $report['counts'][ $ekey ];
						?>
						<tr>
							<td><strong><?php echo esc_html( $elabel ); ?></strong></td>
							<td><?php echo esc_html( $c['total'] ); ?></td>
							<td style="color:#00a32a;font-weight:bold;"><?php echo esc_html( $c['create'] ); ?></td>
							<td style="color:#2271b1;font-weight:bold;"><?php echo esc_html( $c['update'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<td><strong>Righe distinta (<code>wp_uss_match_players</code>)</strong></td>
						<td colspan="3"><strong><?php echo esc_html( $report['counts']['roster_rows'] ); ?></strong> righe giocatori in distinta</td>
					</tr>
					<tr>
						<td><strong>Tabelle classifica analizzate (<code>sp_table</code>)</strong></td>
						<td colspan="3"><?php echo esc_html( $report['counts']['tables'] ); ?></td>
					</tr>
				</tbody>
			</table>

			<?php if ( ! empty( $report['slug_redirects'] ) ) : ?>
				<h2>Correzioni Slug &amp; Redirect 301</h2>
				<table class="widefat striped" style="max-width:850px;margin-bottom:24px;">
					<thead>
						<tr>
							<th>Vecchio slug (SportsPress)</th>
							<th>Nuovo slug corretto (<code>uss_match</code>)</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $report['slug_redirects'] as $old_s => $new_s ) : ?>
							<tr>
								<td><code>/partita/<?php echo esc_html( $old_s ); ?>/</code></td>
								<td><code>/partita/<?php echo esc_html( $new_s ); ?>/</code> <em>(redirect 301 automatico allo switch)</em></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>Campi &amp; Copia Iframe Google Maps da The Events Calendar</h2>
			<table class="widefat striped" style="max-width:950px;margin-bottom:24px;">
				<thead>
					<tr>
						<th>Campo (<code>sp_venue</code>)</th>
						<th>Indirizzo</th>
						<th>Match <code>tribe_venue</code></th>
						<th>Iframe Google Maps</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['venues_detail'] as $vd ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $vd['name'] ); ?></strong></td>
							<td><?php echo esc_html( $vd['address'] ?: '—' ); ?></td>
							<td><?php echo esc_html( $vd['tec_match'] ?: 'Nessun match' ); ?></td>
							<td>
								<?php if ( $vd['has_iframe'] ) : ?>
									<span style="color:#00a32a;font-weight:bold;">Iframe sanitizzato pronto</span>
								<?php else : ?>
									<span style="color:#999;">Assente</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Inferenza Ruolo Base (1..5) per Giocatori Avversari</h2>
			<p>
				Ruoli dedotti automaticamente dalla prima cifra del numero maglia: <strong><?php echo esc_html( count( $report['inferred_roles'] ) ); ?></strong>.
				Giocatori senza ruolo determinabile (mai scesi a referto con numero): <strong><?php echo esc_html( count( $report['unknown_roles'] ) ); ?></strong>.
			</p>
			<?php if ( ! empty( $report['inferred_roles'] ) ) : ?>
				<details style="margin-bottom:16px;">
					<summary style="cursor:pointer;font-weight:bold;">Mostra dettaglio dei <?php echo esc_html( count( $report['inferred_roles'] ) ); ?> ruoli dedotti</summary>
					<table class="widefat striped" style="max-width:650px;margin-top:10px;">
						<thead>
							<tr>
								<th>Giocatore</th>
								<th>Numero maglia rilevato</th>
								<th>Ruolo dedotto</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $report['inferred_roles'] as $ir ) : ?>
								<tr>
									<td><?php echo esc_html( $ir['name'] ); ?></td>
									<td><code><?php echo esc_html( $ir['sample_number'] ); ?></code></td>
									<td><strong>Ruolo <?php echo esc_html( $ir['role'] ); ?></strong></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>

			<?php if ( ! empty( $report['unknown_roles'] ) ) : ?>
				<details style="margin-bottom:24px;">
					<summary style="cursor:pointer;font-weight:bold;">Mostra i <?php echo esc_html( count( $report['unknown_roles'] ) ); ?> giocatori con ruolo non determinato</summary>
					<p style="margin-top:8px;"><?php echo esc_html( implode( ', ', $report['unknown_roles'] ) ); ?></p>
				</details>
			<?php endif; ?>

			<h2>Dettaglio Partite</h2>
			<table class="widefat striped" style="margin-bottom:24px;">
				<thead>
					<tr>
						<th>Legacy ID</th>
						<th>Data</th>
						<th>Titolo</th>
						<th>Squadre</th>
						<th>Risultato</th>
						<th>Distinta (C/O)</th>
						<th>Staff (C/O)</th>
						<th>Slug target</th>
						<th>Verifica gol</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['matches_detail'] as $md ) : ?>
						<tr>
							<td>#<?php echo esc_html( $md['legacy_id'] ); ?></td>
							<td><?php echo esc_html( $md['date'] ); ?></td>
							<td><strong><?php echo esc_html( $md['title'] ); ?></strong></td>
							<td><?php echo esc_html( $md['home_name'] . ' vs ' . $md['away_name'] ); ?></td>
							<td><strong><?php echo esc_html( $md['score'] ); ?></strong></td>
							<td><?php echo esc_html( $md['rosters'] ); ?></td>
							<td><?php echo esc_html( $md['staff'] ); ?></td>
							<td><code><?php echo esc_html( $md['slug'] ); ?></code></td>
							<td>
								<?php if ( '' !== $md['note'] ) : ?>
									<span style="color:#b26200;"><?php echo esc_html( $md['note'] ); ?></span>
								<?php else : ?>
									<span style="color:#00a32a;">OK</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
