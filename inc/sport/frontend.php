<?php
/**
 * Universal Sport Sovizzo - Frontend Views, Adaptive Selector & Widgets
 *
 * Renderer unificato per le 4 viste sportive (Partite Giocate, Prossime Partite,
 * Classifica, Marcatori), widget Homepage, box collegamenti bidirezionali su News/Gallerie
 * e risoluzione dinamica URL dei Page Template sportivi.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ==========================================================================
   1. RISOLUZIONE DINAMICA URL PAGINE SPORTIVE
   ========================================================================== */

/**
 * Mappa delle 4 viste sportive ai rispettivi file Page Template e slug fallback.
 *
 * @return array<string, array{template: string, fallback_slug: string, label_it: string, label_en: string}>
 */
function uss_sport_get_views_map() {
	return array(
		'results'   => array(
			'template'      => 'page-sport-results.php',
			'fallback_slug' => 'partite-giocate',
			'label_it'      => 'Partite Giocate',
			'label_en'      => 'Results',
		),
		'fixtures'  => array(
			'template'      => 'page-sport-fixtures.php',
			'fallback_slug' => 'prossime-partite',
			'label_it'      => 'Prossime Partite',
			'label_en'      => 'Fixtures',
		),
		'standings' => array(
			'template'      => 'page-sport-standings.php',
			'fallback_slug' => 'classifica',
			'label_it'      => 'Classifica',
			'label_en'      => 'Table',
		),
		'scorers'   => array(
			'template'      => 'page-sport-scorers.php',
			'fallback_slug' => 'marcatori',
			'label_it'      => 'Marcatori',
			'label_en'      => 'Top Scorers',
		),
	);
}

/**
 * Restituisce l'URL della pagina WordPress a cui è assegnato il Page Template della vista.
 * Se nessuna pagina usa ancora quel template, effettua fallback allo slug canonico.
 *
 * @param string $view Vista: 'results', 'fixtures', 'standings', 'scorers'.
 * @param array  $args Eventuali parametri query string da aggiungere.
 * @return string
 */
function uss_sport_get_view_url( $view, array $args = array() ) {
	static $base_urls = array();

	$views = uss_sport_get_views_map();
	if ( ! isset( $views[ $view ] ) ) {
		return home_url( '/' );
	}

	if ( ! isset( $base_urls[ $view ] ) ) {
		$tpl   = $views[ $view ]['template'];
		$pages = get_pages(
			array(
				'meta_key'    => '_wp_page_template',
				'meta_value'  => $tpl,
				'post_status' => 'publish',
				'number'      => 1,
				'sort_column' => 'ID',
				'sort_order'  => 'ASC',
			)
		);

		if ( ! empty( $pages ) && isset( $pages[0]->ID ) ) {
			$base_urls[ $view ] = get_permalink( $pages[0]->ID );
		} else {
			$base_urls[ $view ] = home_url( '/' . $views[ $view ]['fallback_slug'] . '/' );
		}
	}

	$url = $base_urls[ $view ];
	if ( ! empty( $args ) ) {
		$url = add_query_arg( $args, $url );
	}
	return $url;
}

/**
 * Verifica se la richiesta corrente è uno dei 4 nuovi Page Template sportivi.
 *
 * @return string Nome vista ('results'|'fixtures'|'standings'|'scorers') oppure ''.
 */
function uss_sport_get_current_template_view() {
	foreach ( uss_sport_get_views_map() as $view_key => $meta ) {
		if ( is_page_template( $meta['template'] ) ) {
			return $view_key;
		}
	}
	return '';
}

/**
 * Helper lingua coerente con TranslatePress e functions.php.
 *
 * @return bool
 */
function uss_sport_is_english() {
	return function_exists( 'uss_is_english' ) && uss_is_english();
}

/* ==========================================================================
   2. RISOLUZIONE CONTESTO STAGIONE + COMPETIZIONE + TOGGLE AVVERSARIE
   ========================================================================== */

/**
 * Restituisce tutte le competizioni padre visibili ordinate (sort_order ASC, term_id DESC).
 *
 * @return WP_Term[]
 */
function uss_sport_get_visible_parent_competitions() {
	static $cached = null;
	if ( null !== $cached ) {
		return $cached;
	}

	$terms = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'parent'     => 0,
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key'     => 'comp_hidden',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => 'comp_hidden',
					'value'   => '1',
					'compare' => '!=',
				),
			),
		)
	);

	if ( is_wp_error( $terms ) || empty( $terms ) ) {
		$cached = array();
		return $cached;
	}

	usort(
		$terms,
		function ( $a, $b ) {
			$oa = (int) get_term_meta( $a->term_id, 'comp_sort_order', true );
			$ob = (int) get_term_meta( $b->term_id, 'comp_sort_order', true );
			if ( $oa !== $ob ) {
				return $oa - $ob;
			}
			return $b->term_id - $a->term_id;
		}
	);

	$cached = $terms;
	return $cached;
}

/**
 * Risolve tutto il contesto della vista sportiva corrente (stagioni, competizioni filtrate,
 * competizione attiva, stato toggle avversarie, default).
 *
 * @param string $view Vista ('results'|'fixtures'|'standings'|'scorers').
 * @return array<string, mixed>
 */
function uss_sport_resolve_page_context( $view ) {
	$all_comps    = uss_sport_get_visible_parent_competitions();
	$default_comp = uss_sport_get_default_competition_slug();
	$primary_tid  = uss_sport_get_primary_team_id();

	// Mappa stagioni che possiedono almeno una competizione visibile.
	$comps_by_season_id = array();
	$comp_by_slug       = array();
	foreach ( $all_comps as $c ) {
		$comp_by_slug[ $c->slug ] = $c;
		$sid                      = absint( get_term_meta( $c->term_id, 'comp_season_id', true ) );
		if ( $sid > 0 ) {
			$comps_by_season_id[ $sid ][] = $c;
		}
	}

	$seasons_raw = get_terms(
		array(
			'taxonomy'   => 'uss_season',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'DESC',
		)
	);
	$visible_seasons = array();
	$season_by_slug  = array();
	if ( ! is_wp_error( $seasons_raw ) && ! empty( $seasons_raw ) ) {
		foreach ( $seasons_raw as $s ) {
			if ( ! empty( $comps_by_season_id[ (int) $s->term_id ] ) ) {
				$visible_seasons[]          = $s;
				$season_by_slug[ $s->slug ] = $s;
			}
		}
	}

	// Legge query param sanitizzati.
	$req_comp   = isset( $_GET['comp'] ) ? sanitize_title( wp_unslash( $_GET['comp'] ) ) : '';
	$req_season = isset( $_GET['stagione'] ) ? sanitize_title( wp_unslash( $_GET['stagione'] ) ) : '';
	$req_vista  = isset( $_GET['vista'] ) ? sanitize_key( wp_unslash( $_GET['vista'] ) ) : '';

	// Determina stagione di default.
	$default_season_opt = sanitize_title( (string) uss_sport_get_option( 'default_season', 'auto' ) );
	$default_season     = '';
	if ( '' !== $default_season_opt && 'auto' !== $default_season_opt && isset( $season_by_slug[ $default_season_opt ] ) ) {
		$default_season = $default_season_opt;
	} elseif ( ! empty( $visible_seasons ) ) {
		$default_season = $visible_seasons[0]->slug;
	}

	// Determina stagione attiva.
	$active_season_slug = '';
	$active_season_term = null;

	if ( 'tutte' === $req_season && 'standings' !== $view ) {
		$active_season_slug = 'tutte';
	} elseif ( '' !== $req_season && isset( $season_by_slug[ $req_season ] ) ) {
		$active_season_slug = $req_season;
		$active_season_term = $season_by_slug[ $req_season ];
	} elseif ( '' !== $req_comp && 'tutte' !== $req_comp && isset( $comp_by_slug[ $req_comp ] ) ) {
		// Se è passata una competizione specifica senza stagione, allinea la stagione a quella competizione.
		$c_sid = absint( get_term_meta( $comp_by_slug[ $req_comp ]->term_id, 'comp_season_id', true ) );
		if ( $c_sid > 0 ) {
			foreach ( $visible_seasons as $vs ) {
				if ( (int) $vs->term_id === $c_sid ) {
					$active_season_slug = $vs->slug;
					$active_season_term = $vs;
					break;
				}
			}
		}
	} elseif ( 'tutte' === $req_comp && 'standings' !== $view ) {
		$active_season_slug = 'tutte';
	}

	// Fallback stagione attiva: se ancora vuota, usa la stagione della competizione di default o la stagione default.
	if ( '' === $active_season_slug && ! empty( $visible_seasons ) ) {
		if ( '' !== $default_comp && isset( $comp_by_slug[ $default_comp ] ) ) {
			$def_sid = absint( get_term_meta( $comp_by_slug[ $default_comp ]->term_id, 'comp_season_id', true ) );
			foreach ( $visible_seasons as $vs ) {
				if ( (int) $vs->term_id === $def_sid ) {
					$active_season_slug = $vs->slug;
					$active_season_term = $vs;
					break;
				}
			}
		}
		if ( '' === $active_season_slug && '' !== $default_season && isset( $season_by_slug[ $default_season ] ) ) {
			$active_season_slug = $default_season;
			$active_season_term = $season_by_slug[ $default_season ];
		}
	}

	// Elenco competizioni visibili per la stagione attiva.
	if ( $active_season_term ) {
		$season_comps = isset( $comps_by_season_id[ (int) $active_season_term->term_id ] )
			? $comps_by_season_id[ (int) $active_season_term->term_id ]
			: array();
	} else {
		$season_comps = $all_comps;
	}

	// Mappa rapida delle competizioni ammesse nella stagione attiva.
	$season_comp_slugs = wp_list_pluck( $season_comps, 'slug' );

	// Determina la competizione attiva (evitando combinazioni vuote tra stagione e competizione).
	$active_comp_slug = '';
	$active_comp_term = null;

	if ( 'tutte' === $req_comp && 'standings' !== $view ) {
		$active_comp_slug = 'tutte';
	} elseif ( '' !== $req_comp && isset( $comp_by_slug[ $req_comp ] ) && ( empty( $season_comp_slugs ) || in_array( $req_comp, $season_comp_slugs, true ) ) ) {
		$active_comp_slug = $req_comp;
		$active_comp_term = $comp_by_slug[ $req_comp ];
	} elseif ( '' !== $req_season && '' === $req_comp ) {
		// Cambio stagione esplicito senza comp: sceglie la competizione principale della stagione scelta (o 'tutte' se stagione='tutte').
		if ( 'tutte' === $active_season_slug && 'standings' !== $view ) {
			$active_comp_slug = 'tutte';
		} elseif ( ! empty( $season_comps ) ) {
			$active_comp_term = uss_sport_pick_primary_comp_in_list( $season_comps, $view );
			$active_comp_slug = $active_comp_term ? $active_comp_term->slug : '';
		}
	} else {
		// Default della pagina o fallback pulito (es. arrivato su Classifica da 'tutte' o cambio stagione con comp incompatibile).
		if ( '' !== $default_comp && isset( $comp_by_slug[ $default_comp ] ) && in_array( $default_comp, $season_comp_slugs, true ) ) {
			$active_comp_term = $comp_by_slug[ $default_comp ];
			$active_comp_slug = $default_comp;
		} elseif ( ! empty( $season_comps ) ) {
			$active_comp_term = uss_sport_pick_primary_comp_in_list( $season_comps, $view );
			$active_comp_slug = $active_comp_term ? $active_comp_term->slug : '';
		} elseif ( ! empty( $all_comps ) ) {
			$active_comp_term = uss_sport_pick_primary_comp_in_list( $all_comps, $view );
			$active_comp_slug = $active_comp_term ? $active_comp_term->slug : '';
		}
	}

	// Protezione finale per Classifica: mai 'tutte'.
	if ( 'standings' === $view && ( '' === $active_comp_slug || 'tutte' === $active_comp_slug ) && ! empty( $season_comps ) ) {
		$active_comp_term = uss_sport_pick_primary_comp_in_list( $season_comps, 'standings' );
		$active_comp_slug = $active_comp_term ? $active_comp_term->slug : '';
	}

	// Verifica se esistono partite tra avversarie (solo per results / fixtures) per mostrare il toggle contestuale.
	$has_opponent_matches = false;
	$show_all_matches     = false;

	if ( in_array( $view, array( 'results', 'fixtures' ), true ) && $primary_tid > 0 ) {
		$has_opponent_matches = uss_sport_has_opponent_matches( $view, $active_comp_term, $active_season_term, $primary_tid );
		if ( $has_opponent_matches && 'tutte' === $req_vista ) {
			$show_all_matches = true;
		}
	}

	return array(
		'view'                 => $view,
		'default_comp'         => $default_comp,
		'default_season'       => $default_season,
		'primary_team_id'      => $primary_tid,
		'visible_seasons'      => $visible_seasons,
		'comps_by_season_id'   => $comps_by_season_id,
		'season_comps'         => $season_comps,
		'all_comps'            => $all_comps,
		'active_season_slug'   => $active_season_slug,
		'active_season_term'   => $active_season_term,
		'active_comp_slug'     => $active_comp_slug,
		'active_comp_term'     => $active_comp_term,
		'has_opponent_matches' => $has_opponent_matches,
		'show_all_matches'     => $show_all_matches,
	);
}

/**
 * Sceglie la competizione principale dentro un elenco (su Classifica preferisce la prima con classifica attiva).
 *
 * @param WP_Term[] $comps Elenco competizioni.
 * @param string    $view  Vista corrente.
 * @return WP_Term|null
 */
function uss_sport_pick_primary_comp_in_list( array $comps, $view ) {
	if ( empty( $comps ) ) {
		return null;
	}
	if ( 'standings' === $view ) {
		foreach ( $comps as $c ) {
			$mode = get_term_meta( $c->term_id, 'comp_standings_mode', true ) ?: 'auto';
			if ( 'none' !== $mode ) {
				return $c;
			}
		}
	}
	return $comps[0];
}

/**
 * Controlla (con cache O(1)) se nella vista e filtro attivi esiste almeno 1 partita
 * disputata tra due squadre diverse dalla squadra principale.
 *
 * @param string       $view        'results' o 'fixtures'.
 * @param WP_Term|null $comp_term   Competizione attiva (null = tutte).
 * @param WP_Term|null $season_term Stagione attiva (null = tutte).
 * @param int          $primary_tid ID squadra principale.
 * @return bool
 */
function uss_sport_has_opponent_matches( $view, $comp_term, $season_term, $primary_tid ) {
	$cache_key = uss_sport_cache_key(
		'has_opp',
		array(
			'v' => $view,
			'c' => $comp_term ? (int) $comp_term->term_id : 0,
			's' => $season_term ? (int) $season_term->term_id : 0,
			't' => (int) $primary_tid,
		)
	);
	$cached = get_transient( $cache_key );
	if ( false !== $cached ) {
		return (bool) $cached;
	}

	$statuses = ( 'results' === $view )
		? array( 'played', 'forfeit', 'cancelled' )
		: array( 'scheduled', 'postponed' );

	$q_args = array(
		'post_type'              => 'uss_match',
		'post_status'            => 'publish',
		'posts_per_page'         => 1,
		'fields'                 => 'ids',
		'no_found_rows'          => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
		'meta_query'             => array(
			'relation' => 'AND',
			array(
				'key'     => '_uss_status',
				'value'   => $statuses,
				'compare' => 'IN',
			),
			array(
				'key'     => '_uss_home_team_id',
				'value'   => $primary_tid,
				'compare' => '!=',
			),
			array(
				'key'     => '_uss_away_team_id',
				'value'   => $primary_tid,
				'compare' => '!=',
			),
		),
	);

	$tax_query = array();
	if ( $comp_term ) {
		$tax_query[] = array(
			'taxonomy'         => 'uss_competition',
			'field'            => 'term_id',
			'terms'            => (int) $comp_term->term_id,
			'include_children' => true,
		);
	}
	if ( $season_term ) {
		$tax_query[] = array(
			'taxonomy' => 'uss_season',
			'field'    => 'term_id',
			'terms'    => (int) $season_term->term_id,
		);
	}
	if ( ! empty( $tax_query ) ) {
		$q_args['tax_query'] = $tax_query;
	}

	$found = ! empty( get_posts( $q_args ) );
	set_transient( $cache_key, $found ? 1 : 0, 12 * HOUR_IN_SECONDS );
	return $found;
}

/* ==========================================================================
   3. HEADER SPORTIVO UNIFICATO, NAVIGAZIONE E SELETTORE ADATTIVO
   ========================================================================== */

/**
 * Renderizza l'intera pagina per una delle 4 viste sportive (header + intro opzionale + contenuto).
 *
 * @param string $view Vista: 'results', 'fixtures', 'standings', 'scorers'.
 * @return void
 */
function uss_sport_render_page( $view ) {
	$ctx = uss_sport_resolve_page_context( $view );

	echo uss_sport_render_header( $view, $ctx );

	// Contenuto Gutenberg introduttivo opzionale (stampato solo se presente e non vuoto).
	$raw_content = trim( wp_strip_all_tags( get_the_content() ) );
	if ( '' !== $raw_content ) {
		echo '<div class="entry-content uss-sport-intro">';
		the_content();
		echo '</div>';
	}

	echo '<div class="uss-sport-body">';
	if ( 'results' === $view || 'fixtures' === $view ) {
		echo uss_sport_render_matches_view( $view, $ctx );
	} elseif ( 'standings' === $view ) {
		echo uss_sport_render_standings_view( $ctx );
	} elseif ( 'scorers' === $view ) {
		echo uss_sport_render_scorers_view( $ctx );
	}
	echo '</div>';
}

/**
 * Renderizza testata H1 + badge stato competizione + tab navigazione + selettore adattivo + toggle avversarie.
 *
 * @param string $view Vista corrente.
 * @param array  $ctx  Contesto risolto.
 * @return string
 */
function uss_sport_render_header( $view, array $ctx ) {
	$is_en      = uss_sport_is_english();
	$page_title = get_the_title();
	$comp_term  = $ctx['active_comp_term'];

	$out = '<header class="page-header uss-sport-header">';

	if ( ! $comp_term || 'tutte' === $ctx['active_comp_slug'] ) {
		$out .= '<h1 class="page-title">' . esc_html( $page_title ) . '</h1>';
		$out .= '<div class="title-underline"></div>';
	} else {
		$status = get_term_meta( $comp_term->term_id, 'comp_status', true ) ?: 'in_corso';
		$badge  = '';
		if ( 'in_corso' === $status ) {
			$lbl   = $is_en ? 'In progress' : 'In corso';
			$aria  = $is_en ? 'Competition status: In progress' : 'Stato della competizione: In corso';
			$badge = '<span class="uss-status-badge uss-badge-corso" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-play" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
		} elseif ( 'finita' === $status ) {
			$lbl   = $is_en ? 'Finished' : 'Conclusa';
			$aria  = $is_en ? 'Competition status: Finished' : 'Stato della competizione: Conclusa';
			$badge = '<span class="uss-status-badge uss-badge-finita" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-check" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
		} elseif ( 'non_iniziata' === $status ) {
			$lbl   = $is_en ? 'Upcoming' : 'In arrivo';
			$aria  = $is_en ? 'Competition status: Upcoming' : 'Stato della competizione: In arrivo';
			$badge = '<span class="uss-status-badge uss-badge-attesa" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
		}

		$out .= '<h1 class="page-title uss-sport-h1"><span class="uss-subtitle-comp">' . esc_html( $page_title ) . '</span><br>' . esc_html( $comp_term->name ) . '</h1>';
		$out .= '<div class="uss-badge-wrapper">' . $badge . '</div>';
		$out .= '<div class="title-underline"></div>';
	}
	$out .= '</header>';

	// 1. Sub-navigazione sportiva (4 viste con risoluzione dinamica URL template)
	$views_map = uss_sport_get_views_map();
	$nav_aria  = $is_en ? 'Sports sections navigation' : 'Navigazione sezione sportiva';
	$out      .= '<nav class="uss-sport-nav" aria-label="' . esc_attr( $nav_aria ) . '"><ul>';

	foreach ( $views_map as $v_key => $v_meta ) {
		$label  = $is_en ? $v_meta['label_en'] : $v_meta['label_it'];
		$q_args = array();

		if ( 'standings' === $v_key ) {
			if ( '' !== $ctx['active_comp_slug'] && 'tutte' !== $ctx['active_comp_slug'] && $ctx['active_comp_slug'] !== $ctx['default_comp'] ) {
				$q_args['comp'] = $ctx['active_comp_slug'];
			}
		} else {
			if ( '' !== $ctx['active_comp_slug'] && $ctx['active_comp_slug'] !== $ctx['default_comp'] ) {
				$q_args['comp'] = $ctx['active_comp_slug'];
			}
			if ( '' !== $ctx['active_season_slug'] && 'tutte' !== $ctx['active_season_slug'] && $ctx['active_season_slug'] !== $ctx['default_season'] && empty( $q_args['comp'] ) ) {
				$q_args['stagione'] = $ctx['active_season_slug'];
			}
		}

		if ( $v_key === $view ) {
			$out .= '<li><span class="uss-nav-active" aria-current="page">' . esc_html( $label ) . '</span></li>';
		} else {
			$url  = uss_sport_get_view_url( $v_key, $q_args );
			$out .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>';
		}
	}
	$out .= '</ul></nav>';

	// 2. Barra filtri unificata a dropdown (Stagione + Competizione sempre visibile + Toggle avversarie contestuale)
	$visible_seasons = $ctx['visible_seasons'];
	$season_comps    = $ctx['season_comps'];
	$show_seasons    = count( $visible_seasons ) >= 2;

	// Costruisce le opzioni del dropdown Competizione (esclude "Tutte" su Classifica e quando la stagione ha 1 sola competizione)
	$comp_items = array();
	if ( 'standings' !== $view && ( count( $season_comps ) > 1 || 'tutte' === $ctx['active_season_slug'] ) ) {
		$comp_items[] = array(
			'slug' => 'tutte',
			'name' => $is_en ? 'All competitions' : 'Tutte le competizioni',
			'url'  => uss_sport_get_view_url(
				$view,
				array_filter(
					array(
						'stagione' => ( '' !== $ctx['active_season_slug'] && 'tutte' !== $ctx['active_season_slug'] ) ? $ctx['active_season_slug'] : '',
						'comp'     => 'tutte',
					)
				)
			),
		);
	}
	foreach ( $season_comps as $c_term ) {
		$c_args = array();
		if ( '' !== $ctx['active_season_slug'] && 'tutte' !== $ctx['active_season_slug'] && $ctx['active_season_slug'] !== $ctx['default_season'] ) {
			$c_args['stagione'] = $ctx['active_season_slug'];
		}
		if ( $c_term->slug !== $ctx['default_comp'] || ! empty( $c_args['stagione'] ) ) {
			$c_args['comp'] = $c_term->slug;
		}
		$comp_items[] = array(
			'slug' => $c_term->slug,
			'name' => $c_term->name,
			'url'  => uss_sport_get_view_url( $view, $c_args ),
		);
	}

	$show_comp_select = ! empty( $comp_items );

	if ( $show_seasons || $show_comp_select || $ctx['has_opponent_matches'] ) {
		$toolbar_aria = $is_en ? 'Competition and season filters' : 'Filtri stagione e competizione';
		$out         .= '<div class="uss-sport-controls">';
		$out         .= '<div class="uss-sport-toolbar" role="region" aria-label="' . esc_attr( $toolbar_aria ) . '">';

		// 2A. Dropdown Stagione (visibile se >= 2 stagioni pubbliche)
		if ( $show_seasons ) {
			$lbl_season = $is_en ? 'Season' : 'Stagione';
			$out       .= '<div class="uss-toolbar-group uss-toolbar-group--season">';
			$out       .= '<label class="uss-toolbar-label" for="uss-season-select"><i class="fa-regular fa-calendar" aria-hidden="true"></i> ' . esc_html( $lbl_season ) . '</label>';
			$out       .= '<select id="uss-season-select" class="uss-sport-select" aria-label="' . esc_attr( $is_en ? 'Select season' : 'Seleziona stagione' ) . '">';

			foreach ( $visible_seasons as $s_term ) {
				// Al cambio stagione resetta ?comp= alla competizione principale della stagione scelta (zero combinazioni vuote).
				$target_comps = isset( $ctx['comps_by_season_id'][ (int) $s_term->term_id ] ) ? $ctx['comps_by_season_id'][ (int) $s_term->term_id ] : array();
				$first_c      = uss_sport_pick_primary_comp_in_list( $target_comps, $view );
				$s_args       = array( 'stagione' => $s_term->slug );
				if ( $first_c ) {
					$s_args['comp'] = $first_c->slug;
				}
				$s_url = uss_sport_get_view_url( $view, $s_args );
				$out  .= '<option value="' . esc_url( $s_url ) . '"' . selected( $s_term->slug, $ctx['active_season_slug'], false ) . '>' . esc_html( $s_term->name ) . '</option>';
			}

			if ( 'standings' !== $view ) {
				$all_s_lbl = $is_en ? 'All seasons' : 'Tutte le stagioni';
				$url_all_s = uss_sport_get_view_url( $view, array( 'stagione' => 'tutte', 'comp' => 'tutte' ) );
				$out      .= '<option value="' . esc_url( $url_all_s ) . '"' . selected( 'tutte', $ctx['active_season_slug'], false ) . '>' . esc_html( $all_s_lbl ) . '</option>';
			}

			$out .= '</select>';
			$out .= '</div>';
		}

		// 2B. Dropdown Competizione (sempre visibile anche con 1 sola competizione nella stagione)
		if ( $show_comp_select ) {
			$lbl_comp = $is_en ? 'Competition' : 'Competizione';
			$out     .= '<div class="uss-toolbar-group uss-toolbar-group--comp">';
			$out     .= '<label class="uss-toolbar-label" for="uss-comp-select"><i class="fa-solid fa-trophy" aria-hidden="true"></i> ' . esc_html( $lbl_comp ) . '</label>';
			$out     .= '<select id="uss-comp-select" class="uss-sport-select" aria-label="' . esc_attr( $is_en ? 'Select competition' : 'Seleziona competizione' ) . '">';
			foreach ( $comp_items as $ci ) {
				$out .= '<option value="' . esc_url( $ci['url'] ) . '"' . selected( $ci['slug'], $ctx['active_comp_slug'], false ) . '>' . esc_html( $ci['name'] ) . '</option>';
			}
			$out .= '</select>';
			$out .= '</div>';
		}

		// 2C. Toggle contestuale squadre avversarie (appare SOLO se nella competizione esistono gare tra terzi)
		if ( $ctx['has_opponent_matches'] ) {
			$primary_name = $ctx['primary_team_id'] ? get_the_title( $ctx['primary_team_id'] ) : 'Universal Sport Sovizzo';
			$lbl_group    = $is_en ? 'Matches' : 'Partite';
			$lbl_only     = $is_en ? 'Only us' : 'Solo noi';
			$lbl_all      = $is_en ? 'All' : 'Tutte';
			$aria_only    = ( $is_en ? 'Only ' : 'Solo ' ) . $primary_name;
			$aria_all     = $is_en ? 'All tournament matches' : 'Tutte le partite del torneo';

			$base_args = array();
			if ( '' !== $ctx['active_comp_slug'] && $ctx['active_comp_slug'] !== $ctx['default_comp'] ) {
				$base_args['comp'] = $ctx['active_comp_slug'];
			}
			if ( '' !== $ctx['active_season_slug'] && 'tutte' !== $ctx['active_season_slug'] && empty( $base_args['comp'] ) ) {
				$base_args['stagione'] = $ctx['active_season_slug'];
			}

			$url_only = uss_sport_get_view_url( $view, $base_args );
			$url_all  = uss_sport_get_view_url( $view, array_merge( $base_args, array( 'vista' => 'tutte' ) ) );

			$out .= '<div class="uss-toolbar-group uss-toolbar-group--toggle">';
			$out .= '<span class="uss-toolbar-label"><i class="fa-solid fa-filter" aria-hidden="true"></i> ' . esc_html( $lbl_group ) . '</span>';
			$out .= '<div class="uss-view-toggle" role="group" aria-label="' . esc_attr( $is_en ? 'Filter matches' : 'Filtra partite' ) . '">';
			if ( ! $ctx['show_all_matches'] ) {
				$out .= '<span class="uss-toggle-btn is-active" title="' . esc_attr( $aria_only ) . '" aria-label="' . esc_attr( $aria_only ) . '">' . esc_html( $lbl_only ) . '</span>';
				$out .= '<a href="' . esc_url( $url_all ) . '" class="uss-toggle-btn" title="' . esc_attr( $aria_all ) . '" aria-label="' . esc_attr( $aria_all ) . '">' . esc_html( $lbl_all ) . '</a>';
			} else {
				$out .= '<a href="' . esc_url( $url_only ) . '" class="uss-toggle-btn" title="' . esc_attr( $aria_only ) . '" aria-label="' . esc_attr( $aria_only ) . '">' . esc_html( $lbl_only ) . '</a>';
				$out .= '<span class="uss-toggle-btn is-active" title="' . esc_attr( $aria_all ) . '" aria-label="' . esc_attr( $aria_all ) . '">' . esc_html( $lbl_all ) . '</span>';
			}
			$out .= '</div>';
			$out .= '</div>';
		}

		$out .= '</div>';

		if ( $show_seasons || $show_comp_select ) {
			$out .= '<noscript><p class="uss-noscript-note">' . esc_html( $is_en ? 'Enable JavaScript to switch season or competition from the dropdown menu.' : 'Attiva JavaScript per cambiare stagione o competizione dal menu a tendina.' ) . '</p></noscript>';
			$out .= '<script>document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(".uss-sport-select").forEach(function(sel){sel.addEventListener("change",function(){if(this.value){window.location.href=this.value;}});});});</script>';
		}

		$out .= '</div>';
	}

	return $out;
}

/* ==========================================================================
   4. RENDERER PARTITE (PARTITE GIOCATE / PROSSIME PARTITE / RIGHE MATCH)
   ========================================================================== */

/**
 * Renderizza una singola riga partita stile ManCity (riutilizzata da archivi e widget Home).
 *
 * @param int   $match_id ID del post uss_match.
 * @param array $opts     Opzioni: 'primary_team_id', 'is_past', 'show_comp_label'.
 * @return string
 */
function uss_sport_render_match_row( $match_id, array $opts = array() ) {
	$is_en       = uss_sport_is_english();
	$primary_tid = isset( $opts['primary_team_id'] ) ? absint( $opts['primary_team_id'] ) : uss_sport_get_primary_team_id();
	$show_comp   = ! empty( $opts['show_comp_label'] );

	$home_id = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
	$away_id = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
	if ( ! $home_id || ! $away_id ) {
		return '';
	}

	$home_name = get_the_title( $home_id );
	$away_name = get_the_title( $away_id );
	$home_logo = get_the_post_thumbnail( $home_id, 'thumbnail', array( 'loading' => 'lazy', 'decoding' => 'async' ) );
	$away_logo = get_the_post_thumbnail( $away_id, 'thumbnail', array( 'loading' => 'lazy', 'decoding' => 'async' ) );

	$status     = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';
	$home_score = (string) get_post_meta( $match_id, '_uss_home_score', true );
	$away_score = (string) get_post_meta( $match_id, '_uss_away_score', true );
	$periods    = get_post_meta( $match_id, '_uss_periods', true );
	$periods    = is_array( $periods ) ? $periods : array();
	$round_lbl  = trim( (string) get_post_meta( $match_id, '_uss_round_label', true ) );

	$dt_raw = (string) get_post_meta( $match_id, '_uss_match_date', true );
	if ( '' === $dt_raw ) {
		$dt_raw = get_post_field( 'post_date', $match_id );
	}
	$ts         = strtotime( $dt_raw );
	$event_day  = $ts ? date_i18n( 'D d M', $ts ) : '';
	$event_time = $ts ? date_i18n( 'H:i', $ts ) : '';
	$permalink  = get_permalink( $match_id );

	$is_completed = in_array( $status, array( 'played', 'forfeit' ), true ) && '' !== $home_score && '' !== $away_score;
	$involves_uss = ( $primary_tid > 0 && ( $home_id === $primary_tid || $away_id === $primary_tid ) );

	// Badge W / D / L (solo su partite giocate/a tavolino che coinvolgono la squadra principale)
	$wdl       = '';
	$wdl_class = '';
	if ( $is_completed && $involves_uss ) {
		$my_score  = ( $primary_tid === $home_id ) ? intval( $home_score ) : intval( $away_score );
		$opp_score = ( $primary_tid === $home_id ) ? intval( $away_score ) : intval( $home_score );

		// Se decisa ai rigori (d.c.r.), usa l'esito dei rigori per determinare W/L.
		if ( $my_score === $opp_score && isset( $periods['decided_by'] ) && 'pens' === $periods['decided_by'] && '' !== (string) ( $periods['pens_home'] ?? '' ) && '' !== (string) ( $periods['pens_away'] ?? '' ) ) {
			$my_p  = ( $primary_tid === $home_id ) ? intval( $periods['pens_home'] ) : intval( $periods['pens_away'] );
			$opp_p = ( $primary_tid === $home_id ) ? intval( $periods['pens_away'] ) : intval( $periods['pens_home'] );
			if ( $my_p > $opp_p ) {
				$wdl       = 'W';
				$wdl_class = 'win';
			} elseif ( $my_p < $opp_p ) {
				$wdl       = 'L';
				$wdl_class = 'loss';
			}
		} else {
			if ( $my_score > $opp_score ) {
				$wdl       = 'W';
				$wdl_class = 'win';
			} elseif ( $my_score < $opp_score ) {
				$wdl       = 'L';
				$wdl_class = 'loss';
			} else {
				$wdl       = 'D';
				$wdl_class = 'draw';
			}
		}
	}

	// Etichetta superiore (Turno o Competizione)
	$top_label = $round_lbl;
	if ( '' === $top_label && $show_comp ) {
		$comps = wp_get_object_terms( $match_id, 'uss_competition' );
		if ( ! is_wp_error( $comps ) && ! empty( $comps ) ) {
			foreach ( $comps as $ct ) {
				if ( 0 === (int) $ct->parent ) {
					$top_label = $ct->name;
					break;
				}
			}
			if ( '' === $top_label ) {
				$top_label = $comps[0]->name;
			}
		}
	}

	// Eventuale pillola stato speciale
	$state_pill = '';
	if ( 'postponed' === $status ) {
		$p_lbl      = $is_en ? 'Postponed' : 'Rimandata';
		$state_pill = '<span class="uss-match-state-pill uss-match-state-pill--postponed"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> ' . esc_html( $p_lbl ) . '</span>';
	} elseif ( 'cancelled' === $status ) {
		$c_lbl      = $is_en ? 'Cancelled' : 'Annullata';
		$state_pill = '<span class="uss-match-state-pill uss-match-state-pill--cancelled">' . esc_html( $c_lbl ) . '</span>';
	} elseif ( 'forfeit' === $status ) {
		$f_lbl      = $is_en ? 'Forfeit' : 'A tavolino';
		$state_pill = '<span class="uss-match-state-pill uss-match-state-pill--forfeit">' . esc_html( $f_lbl ) . '</span>';
	}

	// Micro-suffisso d.t.s. / d.c.r.
	$extra_tag = '';
	if ( 'played' === $status && ! empty( $periods['decided_by'] ) ) {
		if ( 'ot' === $periods['decided_by'] ) {
			$extra_tag = '<span class="uss-score-extra">' . esc_html( $is_en ? 'AET' : 'd.t.s.' ) . '</span>';
		} elseif ( 'pens' === $periods['decided_by'] && '' !== (string) ( $periods['pens_home'] ?? '' ) && '' !== (string) ( $periods['pens_away'] ?? '' ) ) {
			$p_str     = intval( $periods['pens_home'] ) . '-' . intval( $periods['pens_away'] ) . ' ' . ( $is_en ? 'pens' : 'd.c.r.' );
			$extra_tag = '<span class="uss-score-extra">(' . esc_html( $p_str ) . ')</span>';
		}
	}

	$row_classes = 'uss-mancity' . ( 'postponed' === $status ? ' is-postponed' : '' ) . ( 'cancelled' === $status ? ' is-cancelled' : '' );

	$out = '<div class="' . esc_attr( $row_classes ) . '">';
	if ( '' !== $top_label || '' !== $state_pill ) {
		$out .= '<div class="uss-mc-excerpt">';
		if ( '' !== $state_pill ) {
			$out .= $state_pill . ' ';
		}
		if ( '' !== $top_label ) {
			$out .= '<span>' . esc_html( $top_label ) . '</span>';
		}
		$out .= '</div>';
	}

	$out .= '<div class="uss-mancity-row">';
	$out .= '<div class="uss-mc-date"><strong>' . esc_html( $event_day ) . '</strong><br><small>' . esc_html( $event_time ) . '</small></div>';

	if ( '' !== $wdl ) {
		$out .= '<div class="uss-mc-badge"><span class="uss-badge-' . esc_attr( $wdl_class ) . '">' . esc_html( $wdl ) . '</span></div>';
	} else {
		$out .= '<div class="uss-mc-badge" aria-hidden="true"></div>';
	}

	$out .= '<div class="uss-mc-match">';
	$out .= '<div class="uss-mc-team uss-mc-home"><span class="uss-sr-only-mobile">' . esc_html( $home_name ) . '</span> ' . $home_logo . '</div>';

	if ( $is_completed ) {
		$out .= '<div class="uss-mc-score-wrap"><div class="uss-mc-score">' . esc_html( $home_score ) . ' <span>-</span> ' . esc_html( $away_score ) . '</div>' . $extra_tag . '</div>';
	} elseif ( 'cancelled' === $status ) {
		$out .= '<div class="uss-mc-score uss-mc-score--time">—</div>';
	} else {
		$out .= '<div class="uss-mc-score uss-mc-score--time">' . esc_html( $event_time ) . '</div>';
	}

	$out .= '<div class="uss-mc-team uss-mc-away">' . $away_logo . ' <span class="uss-sr-only-mobile">' . esc_html( $away_name ) . '</span></div>';
	$out .= '</div>';

	$link_label = $is_completed
		? ( $is_en ? 'REPORT' : 'REPORT' )
		: ( $is_en ? 'DETAILS' : 'DETTAGLI' );
	$out       .= '<div class="uss-mc-links"><a href="' . esc_url( $permalink ) . '">' . esc_html( $link_label ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></div>';
	$out       .= '</div></div>';

	return $out;
}

/**
 * Renderizza la vista Partite Giocate o Prossime Partite.
 *
 * @param string $view 'results' o 'fixtures'.
 * @param array  $ctx  Contesto risolto.
 * @return string
 */
function uss_sport_render_matches_view( $view, array $ctx ) {
	$is_en    = uss_sport_is_english();
	$is_past  = ( 'results' === $view );
	$statuses = $is_past ? array( 'played', 'forfeit', 'cancelled' ) : array( 'scheduled', 'postponed' );

	$q_args = array(
		'post_type'      => 'uss_match',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'meta_key'       => '_uss_match_date',
		'orderby'        => 'meta_value',
		'order'          => $is_past ? 'DESC' : 'ASC',
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'     => '_uss_status',
				'value'   => $statuses,
				'compare' => 'IN',
			),
		),
	);

	if ( ! $ctx['show_all_matches'] && $ctx['primary_team_id'] > 0 ) {
		$q_args['meta_query'][] = array(
			'relation' => 'OR',
			array(
				'key'   => '_uss_home_team_id',
				'value' => $ctx['primary_team_id'],
			),
			array(
				'key'   => '_uss_away_team_id',
				'value' => $ctx['primary_team_id'],
			),
		);
	}

	$tax_query = array();
	if ( $ctx['active_comp_term'] ) {
		$tax_query[] = array(
			'taxonomy'         => 'uss_competition',
			'field'            => 'term_id',
			'terms'            => (int) $ctx['active_comp_term']->term_id,
			'include_children' => true,
		);
	}
	if ( $ctx['active_season_term'] && ! $ctx['active_comp_term'] ) {
		$tax_query[] = array(
			'taxonomy' => 'uss_season',
			'field'    => 'term_id',
			'terms'    => (int) $ctx['active_season_term']->term_id,
		);
	}
	if ( ! empty( $tax_query ) ) {
		$q_args['tax_query'] = $tax_query;
	}

	$match_ids = get_posts( $q_args );
	$out       = '<div class="uss-mancity-fixtures">';

	if ( empty( $match_ids ) ) {
		if ( $is_past ) {
			$empty_msg = $is_en ? 'No played matches available for this competition yet.' : 'Non ci sono partite giocate per questa competizione.';
		} else {
			$empty_msg = $is_en ? 'No scheduled matches for this competition at the moment.' : 'Non ci sono partite programmate per questa competizione.';
		}
		$out .= '<p class="text-center uss-no-matches">' . esc_html( $empty_msg ) . '</p>';
		$out .= '</div>';
		return $out;
	}

	$current_month = '';
	foreach ( $match_ids as $mid ) {
		$dt_raw = (string) get_post_meta( $mid, '_uss_match_date', true );
		if ( '' === $dt_raw ) {
			$dt_raw = get_post_field( 'post_date', $mid );
		}
		$ts    = strtotime( $dt_raw );
		$month = $ts ? date_i18n( 'F Y', $ts ) : '';

		if ( '' !== $month && $month !== $current_month ) {
			$out          .= '<h2 class="uss-mancity-month">' . esc_html( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $month, 'UTF-8' ) : strtoupper( $month ) ) . '</h2>';
			$current_month = $month;
		}

		$out .= uss_sport_render_match_row(
			$mid,
			array(
				'primary_team_id' => $ctx['primary_team_id'],
				'is_past'         => $is_past,
				'show_comp_label' => ( 'tutte' === $ctx['active_comp_slug'] ),
			)
		);
	}

	// Quick win: pulsante .ics "Aggiungi le partite al tuo calendario" sulle Prossime Partite
	if ( ! $is_past ) {
		$ics_url = uss_sport_get_fixtures_ics_url(
			$ctx['active_comp_slug'],
			$ctx['active_season_slug'],
			$ctx['show_all_matches']
		);
		$btn_lbl = $is_en ? 'Add matches to your calendar (.ics)' : 'Aggiungi le partite al tuo calendario';
		$out    .= '<div class="uss-calendar-wrap">';
		$out    .= '<a href="' . esc_url( $ics_url ) . '" class="uss-calendar-btn"><i class="fa-regular fa-calendar-plus" aria-hidden="true"></i> ' . esc_html( $btn_lbl ) . '</a>';
		$out    .= '</div>';
	}

	$out .= '</div>';
	return $out;
}

/* ==========================================================================
   5. RENDERER CLASSIFICA
   ========================================================================== */

/**
 * Renderizza la vista Classifica (supporta gironi multipli, modalità auto/manual/none,
 * evidenziazione squadra principale, note rettifiche e legenda IT/EN).
 *
 * @param array $ctx Contesto risolto.
 * @return string
 */
function uss_sport_render_standings_view( array $ctx ) {
	$is_en     = uss_sport_is_english();
	$comp_term = $ctx['active_comp_term'];

	if ( ! $comp_term ) {
		$msg = $is_en ? 'No standings available at the moment.' : 'Non è ancora disponibile una classifica per questa competizione.';
		return '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">' . esc_html( $msg ) . '</p></div>';
	}

	$groups = uss_sport_get_competition_standings_groups( $comp_term );
	if ( empty( $groups ) ) {
		$msg = $is_en ? 'No standings available for this competition.' : 'Non è ancora disponibile una classifica per questa competizione.';
		return '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">' . esc_html( $msg ) . '</p></div>';
	}

	$out = '<div class="uss-standings-container">';

	$has_any_table = false;

	foreach ( $groups as $group ) {
		if ( 'none' === $group['mode'] ) {
			$msg  = $is_en ? 'This competition does not include a standings table.' : 'Questa competizione non prevede una classifica.';
			$out .= '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">' . esc_html( $msg ) . '</p></div>';
			continue;
		}

		if ( empty( $group['rows'] ) ) {
			$msg  = $is_en ? 'No standings available for this competition yet.' : 'Non è ancora disponibile una classifica per questa competizione.';
			$out .= '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">' . esc_html( $msg ) . '</p></div>';
			continue;
		}

		$has_any_table = true;
		$out          .= '<section class="uss-standings-block">';
		$out          .= '<h2 class="uss-table-caption">' . esc_html( $group['title'] ) . '</h2>';
		$out          .= '<div class="uss-table-wrapper">';
		$out          .= '<table class="uss-data-table uss-league-table">';
		$out          .= '<thead><tr>';
		$out          .= '<th class="data-rank" aria-label="' . esc_attr( $is_en ? 'Rank' : 'Posizione in classifica' ) . '">Pos</th>';
		$out          .= '<th class="data-name" aria-label="' . esc_attr( $is_en ? 'Team name' : 'Nome della squadra' ) . '">' . esc_html( $is_en ? 'Team' : 'Squadra' ) . '</th>';
		$out          .= '<th class="data-p" aria-label="' . esc_attr( $is_en ? 'Games played' : 'Partite giocate' ) . '">' . esc_html( $is_en ? 'GP' : 'PG' ) . '</th>';
		$out          .= '<th class="data-w" aria-label="' . esc_attr( $is_en ? 'Wins' : 'Vittorie' ) . '">' . esc_html( $is_en ? 'W' : 'V' ) . '</th>';
		$out          .= '<th class="data-d" aria-label="' . esc_attr( $is_en ? 'Draws' : 'Pareggi' ) . '">' . esc_html( $is_en ? 'D' : 'N' ) . '</th>';
		$out          .= '<th class="data-l" aria-label="' . esc_attr( $is_en ? 'Losses' : 'Sconfitte' ) . '">' . esc_html( $is_en ? 'L' : 'P' ) . '</th>';
		$out          .= '<th class="data-f" aria-label="' . esc_attr( $is_en ? 'Goals For' : 'Gol Fatti' ) . '">GF</th>';
		$out          .= '<th class="data-a" aria-label="' . esc_attr( $is_en ? 'Goals Against' : 'Gol Subiti' ) . '">' . esc_html( $is_en ? 'GA' : 'GS' ) . '</th>';
		$out          .= '<th class="data-gd" aria-label="' . esc_attr( $is_en ? 'Goal Difference' : 'Differenza Reti' ) . '">' . esc_html( $is_en ? 'GD' : 'DR' ) . '</th>';
		$out          .= '<th class="data-pts" aria-label="' . esc_attr( $is_en ? 'Points' : 'Punti' ) . '">' . esc_html( $is_en ? 'PTS' : 'PT' ) . '</th>';
		$out          .= '</tr></thead><tbody>';

		foreach ( $group['rows'] as $idx => $row ) {
			$tr_cls = ( $idx % 2 === 0 ? 'odd' : 'even' ) . ( ! empty( $row['is_primary'] ) ? ' uss-highlight' : '' );
			$logo   = has_post_thumbnail( $row['team_id'] ) ? get_the_post_thumbnail( $row['team_id'], 'thumbnail', array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';
			$gd_str = ( $row['gd'] > 0 ? '+' : '' ) . $row['gd'];

			$out .= '<tr class="' . esc_attr( $tr_cls ) . '">';
			$out .= '<td class="data-rank">' . esc_html( $row['pos'] ) . '</td>';
			$out .= '<td class="data-name">' . $logo . '<span>' . esc_html( $row['name'] ) . '</span></td>';
			$out .= '<td class="data-p">' . esc_html( $row['p'] ) . '</td>';
			$out .= '<td class="data-w">' . esc_html( $row['w'] ) . '</td>';
			$out .= '<td class="data-d">' . esc_html( $row['d'] ) . '</td>';
			$out .= '<td class="data-l">' . esc_html( $row['l'] ) . '</td>';
			$out .= '<td class="data-f">' . esc_html( $row['gf'] ) . '</td>';
			$out .= '<td class="data-a">' . esc_html( $row['gs'] ) . '</td>';
			$out .= '<td class="data-gd">' . esc_html( $gd_str ) . '</td>';
			$out .= '<td class="data-pts">' . esc_html( $row['pts'] ) . '</td>';
			$out .= '</tr>';
		}

		$out .= '</tbody></table></div>';

		if ( ! empty( $group['adjustments'] ) ) {
			$out .= '<ul class="uss-standings-notes">';
			foreach ( $group['adjustments'] as $adj ) {
				$sign = $adj['pts_adj'] > 0 ? '+' : '';
				$txt  = $adj['team_name'] . ': ' . $sign . $adj['pts_adj'] . ' pt' . ( '' !== $adj['note'] ? ' (' . $adj['note'] . ')' : '' );
				$out .= '<li>' . esc_html( $txt ) . '</li>';
			}
			$out .= '</ul>';
		}

		$out .= '</section>';
	}

	if ( $has_any_table ) {
		if ( $is_en ) {
			$out .= '<p class="uss-table-legend"><strong>Legend:</strong> POS = Position | GP = Games Played | W = Wins | D = Draws | L = Losses | GF = Goals For | GA = Goals Against | GD = Goal Difference | PTS = Points</p>';
		} else {
			$out .= '<p class="uss-table-legend"><strong>Legenda:</strong> POS = Posizione in classifica | PG = Partite Giocate | V = Vittorie | N = Pareggi | P = Sconfitte | GF = Gol Fatti | GS = Gol Subiti | DR = Differenza Reti | PT = Punti</p>';
		}
	}

	$out .= '</div>';
	return $out;
}

/* ==========================================================================
   6. RENDERER MARCATORI (SQL SU wp_uss_match_players + CACHE O(1))
   ========================================================================== */

/**
 * Renderizza la classifica Marcatori (con pari merito 1, 2, 2, 4, medaglie podio e Ruolo 1..5).
 *
 * @param array $ctx Contesto risolto.
 * @return string
 */
function uss_sport_render_scorers_view( array $ctx ) {
	$is_en       = uss_sport_is_english();
	$primary_tid = $ctx['primary_team_id'];
	$comp_term   = $ctx['active_comp_term'];
	$season_term = $ctx['active_season_term'];

	$cache_key = uss_sport_cache_key(
		'scorers_html',
		array(
			'c'  => $comp_term ? (int) $comp_term->term_id : 0,
			's'  => ( ! $comp_term && $season_term ) ? (int) $season_term->term_id : 0,
			't'  => $primary_tid,
			'en' => $is_en ? 1 : 0,
		)
	);
	$cached = get_transient( $cache_key );
	if ( false !== $cached ) {
		return $cached;
	}

	$comp_ids = array();
	if ( $comp_term ) {
		$comp_ids[] = (int) $comp_term->term_id;
		$children   = get_term_children( (int) $comp_term->term_id, 'uss_competition' );
		if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
			$comp_ids = array_values( array_unique( array_merge( $comp_ids, array_map( 'intval', $children ) ) ) );
		}
	}

	$scorers = uss_sport_query_scorers(
		array(
			'team_id'              => $primary_tid,
			'competition_term_ids' => $comp_ids,
			'season_term_id'       => ( ! $comp_term && $season_term ) ? (int) $season_term->term_id : 0,
			'min_goals'            => 1,
			'limit'                => 100,
		)
	);

	if ( empty( $scorers ) ) {
		$no_msg = $is_en
			? '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">No goalscorers available for this competition yet.</p></div>'
			: '<div class="uss-mancity-fixtures"><p class="text-center uss-no-matches">Non ci sono ancora marcatori per questa competizione.</p></div>';
		set_transient( $cache_key, $no_msg, 12 * HOUR_IN_SECONDS );
		return $no_msg;
	}

	$roles = uss_sport_get_roles( $is_en );

	if ( $comp_term ) {
		$caption = ( $is_en ? 'Top Scorers ' : 'Classifica Marcatori ' ) . $comp_term->name;
	} elseif ( $season_term ) {
		$caption = ( $is_en ? 'Top Scorers ' : 'Classifica Marcatori ' ) . $season_term->name;
	} else {
		$caption = $is_en ? 'All-Time Top Scorers' : 'Classifica Marcatori di sempre';
	}

	$th_pos_aria   = $is_en ? 'Rank' : 'Posizione in classifica';
	$th_name_aria  = $is_en ? 'Player name' : 'Nome del giocatore';
	$th_name_lbl   = $is_en ? 'Player' : 'Giocatore';
	$th_role_aria  = $is_en ? 'Player role' : 'Ruolo del giocatore';
	$th_goals_aria = $is_en ? 'Goals scored' : 'Gol segnati';
	$th_goals_lbl  = $is_en ? 'Goals' : 'Gol';
	$th_pg_aria    = $is_en ? 'Matches played' : 'Numero di partite giocate';
	$th_pg_lbl     = $is_en ? 'GP' : 'PG';

	$out  = '<div class="uss-scorers-block">';
	$out .= '<h2 class="uss-table-caption">' . esc_html( $caption ) . '</h2>';
	$out .= '<div class="uss-table-wrapper">';
	$out .= '<table class="uss-data-table uss-player-list">';
	$out .= '<thead><tr>';
	$out .= '<th class="data-rank" aria-label="' . esc_attr( $th_pos_aria ) . '">Pos</th>';
	$out .= '<th class="data-name" aria-label="' . esc_attr( $th_name_aria ) . '">' . esc_html( $th_name_lbl ) . '</th>';
	$out .= '<th class="data-position" aria-label="' . esc_attr( $th_role_aria ) . '"><span class="sr-only">' . esc_html( $th_role_aria ) . '</span></th>';
	$out .= '<th class="data-goals" aria-label="' . esc_attr( $th_goals_aria ) . '">' . esc_html( $th_goals_lbl ) . '</th>';
	$out .= '<th class="data-appearances" aria-label="' . esc_attr( $th_pg_aria ) . '">' . esc_html( $th_pg_lbl ) . '</th>';
	$out .= '</tr></thead><tbody>';

	$prev_goals   = null;
	$display_rank = 1;

	foreach ( $scorers as $index => $sc ) {
		$goals    = intval( $sc['total_goals'] );
		$apps     = intval( $sc['appearances'] );
		$real_pos = $index + 1;

		if ( null === $prev_goals || $goals < $prev_goals ) {
			$display_rank = $real_pos;
		}
		$prev_goals = $goals;

		$role_num = absint( get_post_meta( (int) $sc['player_id'], '_uss_role', true ) );
		if ( 0 === $role_num ) {
			$role_num = absint( $sc['latest_role'] );
		}
		$role_lbl = isset( $roles[ $role_num ] ) ? $roles[ $role_num ] : '';

		$row_cls  = ( $index % 2 === 0 ) ? 'odd' : 'even';
		$rank_cls = ( $display_rank <= 3 ) ? ' rank-' . $display_rank : '';

		$out .= '<tr class="' . esc_attr( $row_cls ) . '">';
		$out .= '<td class="data-rank' . esc_attr( $rank_cls ) . '">' . esc_html( $display_rank ) . '</td>';
		$out .= '<td class="data-name"><span>' . esc_html( $sc['player_name'] ) . '</span></td>';
		$out .= '<td class="data-position">' . esc_html( $role_lbl ) . '</td>';
		$out .= '<td class="data-goals">' . esc_html( $goals ) . '</td>';
		$out .= '<td class="data-appearances">' . esc_html( $apps ) . '</td>';
		$out .= '</tr>';
	}

	$out .= '</tbody></table></div>';
	if ( $is_en ) {
		$out .= '<p class="uss-table-legend"><strong>Legend:</strong> POS = Position | GP = Games Played</p>';
	} else {
		$out .= '<p class="uss-table-legend"><strong>Legenda:</strong> POS = Posizione in classifica | PG = Partite Giocate</p>';
	}
	$out .= '</div>';

	set_transient( $cache_key, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

/* ==========================================================================
   7. WIDGET HOMEPAGE (ATTIVABILE DA IMPOSTAZIONI CON CACHE O(1))
   ========================================================================== */

/**
 * Renderizza il widget "Ultimo Risultato" e "Prossima Partita" in Homepage.
 *
 * @return string
 */
function uss_sport_render_home_matches() {
	$is_en       = uss_sport_is_english();
	$primary_tid = uss_sport_get_primary_team_id();

	$cache_key = uss_sport_cache_key(
		'home_widget',
		array(
			't'  => $primary_tid,
			'en' => $is_en ? 1 : 0,
		)
	);
	$cached = get_transient( $cache_key );
	if ( false !== $cached ) {
		return $cached;
	}

	$team_meta_query = array();
	if ( $primary_tid > 0 ) {
		$team_meta_query = array(
			'relation' => 'OR',
			array( 'key' => '_uss_home_team_id', 'value' => $primary_tid ),
			array( 'key' => '_uss_away_team_id', 'value' => $primary_tid ),
		);
	}

	// Ultimo risultato (played / forfeit)
	$last_args = array(
		'post_type'      => 'uss_match',
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'meta_key'       => '_uss_match_date',
		'orderby'        => 'meta_value',
		'order'          => 'DESC',
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'     => '_uss_status',
				'value'   => array( 'played', 'forfeit' ),
				'compare' => 'IN',
			),
		),
	);
	if ( ! empty( $team_meta_query ) ) {
		$last_args['meta_query'][] = $team_meta_query;
	}
	$last_ids = get_posts( $last_args );

	// Prossima partita (scheduled / postponed)
	$next_args = array(
		'post_type'      => 'uss_match',
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'meta_key'       => '_uss_match_date',
		'orderby'        => 'meta_value',
		'order'          => 'ASC',
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'     => '_uss_status',
				'value'   => array( 'scheduled', 'postponed' ),
				'compare' => 'IN',
			),
		),
	);
	if ( ! empty( $team_meta_query ) ) {
		$next_args['meta_query'][] = $team_meta_query;
	}
	$next_ids = get_posts( $next_args );

	$lbl_last = $is_en ? 'Latest Result' : 'Ultimo Risultato';
	$lbl_next = $is_en ? 'Next Match' : 'Prossima Partita';

	$out  = '<div class="vicenza-match-section">';
	$out .= '<h2 class="vicenza-widget-title"><span>' . esc_html( $lbl_last ) . '</span></h2>';
	$out .= '<div class="uss-mancity-fixtures">';
	if ( ! empty( $last_ids ) ) {
		$out .= uss_sport_render_match_row( $last_ids[0], array( 'primary_team_id' => $primary_tid, 'is_past' => true, 'show_comp_label' => true ) );
	} else {
		$out .= '<p class="text-center uss-no-matches">' . esc_html( $is_en ? 'No matches to display yet.' : 'Nessuna partita da mostrare al momento.' ) . '</p>';
	}
	$out .= '</div></div>';

	$out .= '<div class="vicenza-match-section home-match-spacing">';
	$out .= '<h2 class="vicenza-widget-title"><span>' . esc_html( $lbl_next ) . '</span></h2>';
	$out .= '<div class="uss-mancity-fixtures">';
	if ( ! empty( $next_ids ) ) {
		$out .= uss_sport_render_match_row( $next_ids[0], array( 'primary_team_id' => $primary_tid, 'is_past' => false, 'show_comp_label' => true ) );
	} else {
		$out .= '<p class="text-center uss-no-matches">' . esc_html( $is_en ? 'No upcoming matches scheduled.' : 'Non ci sono partite in programma.' ) . '</p>';
	}
	$out .= '</div></div>';

	set_transient( $cache_key, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

/* ==========================================================================
   8. COLLEGAMENTI BIDIREZIONALI (NEWS / GALLERIE -> PARTITA COLLEGATA)
   ========================================================================== */

/**
 * Trova gli ID delle partite uss_match pubblicate collegate a una News (post) o Galleria (gallerie).
 *
 * @param int $post_id ID della News o Galleria.
 * @return int[]
 */
function uss_sport_get_related_match_ids( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return array();
	}

	$pt = get_post_type( $post_id );
	if ( ! in_array( $pt, array( 'post', 'gallerie' ), true ) ) {
		return array();
	}

	$cache_key = uss_sport_cache_key( 'rel_ids', array( 'p' => $post_id, 'pt' => $pt ) );
	$cached    = get_transient( $cache_key );
	if ( false !== $cached && is_array( $cached ) ) {
		return $cached;
	}

	$key_name = ( 'post' === $pt ) ? 'news_id' : 'gallery_id';
	$needle   = '"' . $key_name . '";i:' . $post_id . ';';

	$candidates = get_posts(
		array(
			'post_type'              => 'uss_match',
			'post_status'            => 'publish',
			'posts_per_page'         => 5,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				array(
					'key'     => '_uss_links',
					'value'   => $needle,
					'compare' => 'LIKE',
				),
			),
		)
	);

	// Verifica esatta deserializzata per sicurezza assoluta.
	$matched = array();
	foreach ( $candidates as $mid ) {
		$links = get_post_meta( $mid, '_uss_links', true );
		if ( is_array( $links ) && isset( $links[ $key_name ] ) && absint( $links[ $key_name ] ) === $post_id ) {
			$matched[] = (int) $mid;
		}
	}

	set_transient( $cache_key, $matched, 12 * HOUR_IN_SECONDS );
	return $matched;
}

/**
 * Verifica rapidamente se un articolo News o una Galleria ha una partita collegata.
 * Usato per l'enqueue condizionale di assets/css/sport.css su single.php.
 *
 * @param int $post_id ID del post.
 * @return bool
 */
function uss_sport_has_related_match( $post_id ) {
	return ! empty( uss_sport_get_related_match_ids( $post_id ) );
}

/**
 * Renderizza la sezione video YouTube responsive:
 * - Video singoli e Playlist (?list=...) incorporabili: 1 player = piena larghezza 16:9,
 *   2 player = 2 colonne affiancate su desktop (> 768px) e 1 colonna su mobile (<= 768px),
 *   compatibili con Complianz GDPR. Le playlist includono un link diretto alla playlist su YouTube.
 * - Link non incorporabili (es. canale youtube.com/@...): sempre mostrati sotto eventuali player
 *   come fascia CTA pulita a larghezza piena, mai affiancati in colonna a un player 16:9.
 *
 * @param string    $livestream_url URL YouTube Livestream / Partita intera.
 * @param string    $highlights_url URL YouTube Highlights.
 * @param bool|null $is_en          Lingua inglese opzionale (auto se null).
 * @return string
 */
function uss_sport_render_videos_section( $livestream_url, $highlights_url, $is_en = null ) {
	if ( null === $is_en ) {
		$is_en = uss_sport_is_english();
	}

	$raw_items = array(
		array(
			'url'   => (string) $livestream_url,
			'icon'  => 'fa-solid fa-video',
			'title' => $is_en ? 'Livestream / Full Match' : 'Diretta / Partita intera',
		),
		array(
			'url'   => (string) $highlights_url,
			'icon'  => 'fa-solid fa-film',
			'title' => 'Highlights',
		),
	);

	$embeddables = array();
	$externals   = array();

	foreach ( $raw_items as $item ) {
		$media = uss_sport_parse_youtube_media( $item['url'] );
		if ( ! $media ) {
			continue;
		}
		$item['media'] = $media;
		if ( $media['embeddable'] ) {
			$embeddables[] = $item;
		} else {
			$externals[] = $item;
		}
	}

	if ( empty( $embeddables ) && empty( $externals ) ) {
		return '';
	}

	$out = '';

	if ( ! empty( $embeddables ) ) {
		$grid_mod = ( 2 === count( $embeddables ) ) ? 'uss-videos-grid--two' : 'uss-videos-grid--single';
		$out     .= '<div class="uss-videos-grid ' . esc_attr( $grid_mod ) . '">';

		foreach ( $embeddables as $v ) {
			$media = $v['media'];
			$out  .= '<div class="uss-video-item">';
			$out  .= '<div class="uss-video-item-head">';
			$out  .= '<h3 class="uss-video-title"><i class="' . esc_attr( $v['icon'] ) . '" aria-hidden="true"></i> ' . esc_html( $v['title'] ) . '</h3>';
			if ( 'playlist' === $media['kind'] && '' !== $media['playlist_url'] ) {
				$pl_lbl = $is_en ? 'Open playlist on YouTube' : 'Apri playlist su YouTube';
				$out   .= '<a href="' . esc_url( $media['playlist_url'] ) . '" target="_blank" rel="noopener noreferrer" class="uss-playlist-link">' . esc_html( $pl_lbl ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
			}
			$out .= '</div>';

			$out .= '<div class="wp-block-embed-youtube uss-match-youtube">';
			$out .= '<div class="wp-block-embed__wrapper">';
			$out .= apply_filters( 'the_content', $media['embed_html'] );
			$out .= '</div></div>';
			$out .= '</div>';
		}

		$out .= '</div>';
	}

	if ( ! empty( $externals ) ) {
		$out .= '<div class="uss-video-external-list">';
		foreach ( $externals as $ext ) {
			$media   = $ext['media'];
			$cta_lbl = $media['is_channel']
				? ( $is_en ? 'Open YouTube channel' : 'Apri il canale YouTube' )
				: ( $is_en ? 'Watch on YouTube' : 'Guarda su YouTube' );

			$out .= '<a href="' . esc_url( $media['url'] ) . '" target="_blank" rel="noopener noreferrer" class="uss-video-external-cta">';
			$out .= '<span class="uss-video-external-label"><i class="fa-brands fa-youtube" aria-hidden="true"></i> <strong>' . esc_html( $ext['title'] ) . '</strong></span>';
			$out .= '<span class="uss-video-external-action">' . esc_html( $cta_lbl ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>';
			$out .= '</a>';
		}
		$out .= '</div>';
	}

	return $out;
}

/**
 * Restituisce i collegamenti sportivi normalizzati salvati su un articolo News (post).
 *
 * @param int $post_id ID articolo.
 * @return array{competition_id:int, gallery_id:int, youtube_url:string, youtube_highlights_url:string}
 */
function uss_sport_get_article_links( $post_id ) {
	$defaults = array(
		'competition_id'         => 0,
		'gallery_id'             => 0,
		'youtube_url'            => '',
		'youtube_highlights_url' => '',
	);

	$post_id = absint( $post_id );
	if ( ! $post_id || 'post' !== get_post_type( $post_id ) ) {
		return $defaults;
	}

	$saved = get_post_meta( $post_id, '_uss_article_links', true );
	if ( ! is_array( $saved ) ) {
		return $defaults;
	}

	$data    = wp_parse_args( $saved, $defaults );
	$comp_id = absint( $data['competition_id'] );
	if ( $comp_id > 0 ) {
		$term = get_term( $comp_id, 'uss_competition' );
		if ( ! $term || is_wp_error( $term ) ) {
			$comp_id = 0;
		}
	}

	$gallery_id = absint( $data['gallery_id'] );
	if ( $gallery_id > 0 && ( 'gallerie' !== get_post_type( $gallery_id ) || 'publish' !== get_post_status( $gallery_id ) ) ) {
		$gallery_id = 0;
	}

	return array(
		'competition_id'         => $comp_id,
		'gallery_id'             => $gallery_id,
		'youtube_url'            => uss_sport_sanitize_youtube_url( (string) $data['youtube_url'] ),
		'youtube_highlights_url' => uss_sport_sanitize_youtube_url( (string) $data['youtube_highlights_url'] ),
	);
}

/**
 * Verifica rapidamente se un articolo News ha almeno un elemento Hub Torneo/Media attivo.
 * Usato per l'enqueue condizionale di assets/css/sport.css su single.php.
 *
 * @param int $post_id ID articolo.
 * @return bool
 */
function uss_sport_has_article_hub( $post_id ) {
	if ( ! $post_id || 'post' !== get_post_type( $post_id ) ) {
		return false;
	}
	$hub = uss_sport_get_article_links( $post_id );
	return (
		$hub['competition_id'] > 0
		|| $hub['gallery_id'] > 0
		|| '' !== $hub['youtube_url']
		|| '' !== $hub['youtube_highlights_url']
	);
}

/**
 * Fallback intelligente per il Match Center: dato un elenco ordinato di term ID uss_competition
 * (es. girone figlio -> torneo padre), restituisce l'ID dell'articolo News pubblicato più recente
 * collegato a quella competizione, oppure 0.
 *
 * @param int[] $comp_term_ids Elenco ordinato di term ID uss_competition.
 * @return int
 */
function uss_sport_get_competition_news_id( array $comp_term_ids ) {
	$clean_ids = array_values( array_unique( array_filter( array_map( 'absint', $comp_term_ids ) ) ) );
	if ( empty( $clean_ids ) ) {
		return 0;
	}

	$cache_key = uss_sport_cache_key( 'comp_news', array( 'c' => $clean_ids ) );
	$cached    = get_transient( $cache_key );
	if ( false !== $cached ) {
		return absint( $cached );
	}

	$found_id = 0;
	foreach ( $clean_ids as $cid ) {
		$posts = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'meta_key'               => '_uss_linked_competition_id',
				'meta_value'             => $cid,
			)
		);
		if ( ! empty( $posts ) ) {
			$found_id = absint( $posts[0] );
			break;
		}
	}

	set_transient( $cache_key, $found_id, 12 * HOUR_IN_SECONDS );
	return $found_id;
}

/**
 * Restituisce i collegamenti sportivi normalizzati salvati su una Galleria (gallerie).
 *
 * @param int $post_id ID galleria.
 * @return array{competition_id:int, news_id:int}
 */
function uss_sport_get_gallery_links( $post_id ) {
	$defaults = array(
		'competition_id' => 0,
		'news_id'        => 0,
	);

	$post_id = absint( $post_id );
	if ( ! $post_id || 'gallerie' !== get_post_type( $post_id ) ) {
		return $defaults;
	}

	$saved = get_post_meta( $post_id, '_uss_gallery_links', true );
	if ( ! is_array( $saved ) ) {
		return $defaults;
	}

	$data    = wp_parse_args( $saved, $defaults );
	$comp_id = absint( $data['competition_id'] );
	if ( $comp_id > 0 ) {
		$term = get_term( $comp_id, 'uss_competition' );
		if ( ! $term || is_wp_error( $term ) ) {
			$comp_id = 0;
		}
	}

	$news_id = absint( $data['news_id'] );
	if ( $news_id > 0 && ( 'post' !== get_post_type( $news_id ) || 'publish' !== get_post_status( $news_id ) ) ) {
		$news_id = 0;
	}

	return array(
		'competition_id' => $comp_id,
		'news_id'        => $news_id,
	);
}

/**
 * Verifica rapidamente se una Galleria ha almeno un collegamento sportivo attivo
 * (competizione, articolo News o partita collegata).
 * Usato per l'enqueue condizionale di assets/css/sport.css su single.php.
 *
 * @param int $post_id ID galleria.
 * @return bool
 */
function uss_sport_has_gallery_hub( $post_id ) {
	if ( ! $post_id || 'gallerie' !== get_post_type( $post_id ) ) {
		return false;
	}
	$links = uss_sport_get_gallery_links( $post_id );
	if ( $links['competition_id'] > 0 || $links['news_id'] > 0 ) {
		return true;
	}
	return uss_sport_has_related_match( $post_id );
}

/**
 * Renderizza la card verticale "Competizione collegata" con testata blu compatta e link rapidi.
 * Riutilizzata su articoli News e pagine Galleria.
 *
 * @param int       $competition_id Term ID uss_competition.
 * @param bool|null $is_en          Lingua inglese opzionale (auto se null).
 * @return string
 */
function uss_sport_render_competition_card( $competition_id, $is_en = null ) {
	$competition_id = absint( $competition_id );
	if ( ! $competition_id ) {
		return '';
	}

	$comp_term = get_term( $competition_id, 'uss_competition' );
	if ( ! $comp_term || is_wp_error( $comp_term ) ) {
		return '';
	}

	if ( null === $is_en ) {
		$is_en = uss_sport_is_english();
	}

	$parent_term  = null;
	$filter_slug  = $comp_term->slug;
	$comp_display = $comp_term->name;

	if ( (int) $comp_term->parent > 0 ) {
		$maybe_parent = get_term( (int) $comp_term->parent, 'uss_competition' );
		if ( $maybe_parent && ! is_wp_error( $maybe_parent ) ) {
			$parent_term  = $maybe_parent;
			$filter_slug  = $parent_term->slug;
			$comp_display = $parent_term->name . ' — ' . $comp_term->name;
		}
	}

	$season_id = absint( get_term_meta( $comp_term->term_id, 'comp_season_id', true ) );
	if ( 0 === $season_id && $parent_term ) {
		$season_id = absint( get_term_meta( $parent_term->term_id, 'comp_season_id', true ) );
	}
	$season_name = '';
	if ( $season_id > 0 ) {
		$season_term = get_term( $season_id, 'uss_season' );
		if ( $season_term && ! is_wp_error( $season_term ) ) {
			$season_name = $season_term->name;
		}
	}

	$status = (string) get_term_meta( $comp_term->term_id, 'comp_status', true );
	if ( '' === $status && $parent_term ) {
		$status = (string) get_term_meta( $parent_term->term_id, 'comp_status', true );
	}
	if ( '' === $status ) {
		$status = 'in_corso';
	}

	$badge_html = '';
	if ( 'in_corso' === $status ) {
		$lbl        = $is_en ? 'In progress' : 'In corso';
		$aria       = $is_en ? 'Competition status: In progress' : 'Stato della competizione: In corso';
		$badge_html = '<span class="uss-status-badge uss-status-badge--compact uss-badge-corso" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-play" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
	} elseif ( 'finita' === $status ) {
		$lbl        = $is_en ? 'Finished' : 'Conclusa';
		$aria       = $is_en ? 'Competition status: Finished' : 'Stato della competizione: Conclusa';
		$badge_html = '<span class="uss-status-badge uss-status-badge--compact uss-badge-finita" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-check" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
	} elseif ( 'non_iniziata' === $status ) {
		$lbl        = $is_en ? 'Upcoming' : 'In arrivo';
		$aria       = $is_en ? 'Competition status: Upcoming' : 'Stato della competizione: In arrivo';
		$badge_html = '<span class="uss-status-badge uss-status-badge--compact uss-badge-attesa" role="status" aria-label="' . esc_attr( $aria ) . '"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> ' . esc_html( $lbl ) . '</span>';
	}

	$standings_mode = (string) get_term_meta( $comp_term->term_id, 'comp_standings_mode', true );
	if ( '' === $standings_mode && $parent_term ) {
		$standings_mode = (string) get_term_meta( $parent_term->term_id, 'comp_standings_mode', true );
	}
	if ( '' === $standings_mode ) {
		$standings_mode = 'auto';
	}

	$default_comp = uss_sport_get_default_competition_slug();
	$q_args       = ( $filter_slug !== $default_comp ) ? array( 'comp' => $filter_slug ) : array();

	$out  = '<article class="uss-linked-card uss-hub-tournament-card">';
	$out .= '<div class="uss-hub-comp-header">';
	$out .= '<div class="uss-hub-tournament-top">';
	$out .= '<span class="uss-linked-card-kicker"><i class="fa-solid fa-trophy" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Linked Competition' : 'Competizione collegata' ) . '</span>';
	if ( '' !== $badge_html ) {
		$out .= $badge_html;
	}
	$out .= '</div>';

	$out .= '<div class="uss-hub-comp-identity">';
	$out .= '<h3>' . esc_html( $comp_display ) . '</h3>';
	if ( '' !== $season_name ) {
		$out .= '<p class="uss-hub-season-line"><i class="fa-regular fa-calendar" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Season ' . $season_name : 'Stagione ' . $season_name ) . '</p>';
	}
	$out .= '</div>';
	$out .= '</div>';

	$out .= '<div class="uss-linked-card-body uss-hub-comp-body">';
	$out .= '<div class="uss-hub-quick-links">';
	$out .= '<a href="' . esc_url( uss_sport_get_view_url( 'results', $q_args ) ) . '" class="uss-linked-card-cta uss-hub-quick-link"><span><i class="fa-solid fa-futbol" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Results' : 'Partite Giocate' ) . '</span> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
	if ( 'none' !== $standings_mode ) {
		$out .= '<a href="' . esc_url( uss_sport_get_view_url( 'standings', $q_args ) ) . '" class="uss-linked-card-cta uss-hub-quick-link"><span><i class="fa-solid fa-list-ol" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Table' : 'Classifica' ) . '</span> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
	}
	$out .= '<a href="' . esc_url( uss_sport_get_view_url( 'scorers', $q_args ) ) . '" class="uss-linked-card-cta uss-hub-quick-link"><span><i class="fa-solid fa-award" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Top Scorers' : 'Marcatori' ) . '</span> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
	$out .= '</div>';
	$out .= '</div>';
	$out .= '</article>';

	return $out;
}

/**
 * Renderizza la card verticale "Articolo News" identica a quella del Match Center.
 *
 * @param int       $news_id ID articolo News (post).
 * @param bool|null $is_en   Lingua inglese opzionale (auto se null).
 * @return string
 */
function uss_sport_render_news_card( $news_id, $is_en = null ) {
	$news_id = absint( $news_id );
	if ( ! $news_id || 'post' !== get_post_type( $news_id ) || 'publish' !== get_post_status( $news_id ) ) {
		return '';
	}

	if ( null === $is_en ) {
		$is_en = uss_sport_is_english();
	}

	$n_url   = get_permalink( $news_id );
	$n_title = get_the_title( $news_id );
	$n_thumb = has_post_thumbnail( $news_id ) ? get_the_post_thumbnail( $news_id, 'medium_large', array( 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';

	$out = '<article class="uss-linked-card uss-hub-news-card">';
	if ( '' !== $n_thumb ) {
		$out .= '<a href="' . esc_url( $n_url ) . '" class="uss-linked-card-thumb" aria-hidden="true" tabindex="-1">' . $n_thumb . '</a>';
	}
	$out .= '<div class="uss-linked-card-body">';
	$out .= '<span class="uss-linked-card-kicker"><i class="fa-solid fa-newspaper" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Match Report / News' : 'Articolo News' ) . '</span>';
	$out .= '<h3><a href="' . esc_url( $n_url ) . '">' . esc_html( $n_title ) . '</a></h3>';
	$out .= '<a href="' . esc_url( $n_url ) . '" class="uss-linked-card-cta">' . esc_html( $is_en ? 'Read article' : 'Leggi articolo' ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
	$out .= '</div>';
	$out .= '</article>';

	return $out;
}

/**
 * Renderizza la nuova card verticale "Partita collegata" coerente con .uss-linked-card e .uss-hub-tournament-card.
 *
 * @param int       $match_id ID partita uss_match.
 * @param bool|null $is_en    Lingua inglese opzionale (auto se null).
 * @return string
 */
function uss_sport_render_linked_match_card( $match_id, $is_en = null ) {
	$match_id = absint( $match_id );
	if ( ! $match_id || 'uss_match' !== get_post_type( $match_id ) || 'publish' !== get_post_status( $match_id ) ) {
		return '';
	}

	if ( null === $is_en ) {
		$is_en = uss_sport_is_english();
	}

	$home_id   = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
	$away_id   = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
	$home_name = $home_id ? get_the_title( $home_id ) : '';
	$away_name = $away_id ? get_the_title( $away_id ) : '';
	$home_logo = $home_id ? get_the_post_thumbnail( $home_id, 'thumbnail', array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';
	$away_logo = $away_id ? get_the_post_thumbnail( $away_id, 'thumbnail', array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';
	$h_score   = (string) get_post_meta( $match_id, '_uss_home_score', true );
	$a_score   = (string) get_post_meta( $match_id, '_uss_away_score', true );
	$status    = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';
	$dt_raw    = (string) get_post_meta( $match_id, '_uss_match_date', true ) ?: get_post_field( 'post_date', $match_id );
	$ts        = $dt_raw ? strtotime( $dt_raw ) : 0;
	$date_str  = $ts ? date_i18n( 'd M Y', $ts ) : '';
	$time_str  = $ts ? date_i18n( 'H:i', $ts ) : '';
	$has_score = in_array( $status, array( 'played', 'forfeit' ), true ) && '' !== $h_score && '' !== $a_score;
	$permalink = get_permalink( $match_id );

	$badge_lbl = $is_en ? 'Linked Match' : 'Partita collegata';
	$cta_lbl   = $is_en ? 'View match report' : 'Vedi tabellino';

	if ( $has_score ) {
		$center_html = '<span class="uss-linked-match-score">' . esc_html( $h_score . ' - ' . $a_score ) . '</span>';
	} elseif ( 'cancelled' === $status ) {
		$center_html = '<span class="uss-linked-match-score is-time">—</span>';
	} elseif ( '' !== $time_str && '00:00' !== $time_str ) {
		$center_html = '<span class="uss-linked-match-score is-time">' . esc_html( $time_str ) . '</span>';
	} else {
		$center_html = '<span class="uss-linked-match-score is-time">vs</span>';
	}

	$out  = '<article class="uss-linked-card uss-linked-match-card">';
	$out .= '<div class="uss-linked-match-header">';
	$out .= '<span class="uss-linked-card-kicker"><i class="fa-solid fa-futbol" aria-hidden="true"></i> ' . esc_html( $badge_lbl ) . '</span>';
	if ( '' !== $date_str ) {
		$out .= '<span class="uss-linked-match-date">' . esc_html( $date_str ) . '</span>';
	}
	$out .= '</div>';

	$out .= '<div class="uss-linked-match-body">';
	$out .= '<div class="uss-linked-match-teams">';
	$out .= '<div class="uss-linked-match-team">' . $home_logo . '<strong>' . esc_html( $home_name ) . '</strong></div>';
	$out .= $center_html;
	$out .= '<div class="uss-linked-match-team">' . $away_logo . '<strong>' . esc_html( $away_name ) . '</strong></div>';
	$out .= '</div>';
	$out .= '</div>';

	$out .= '<div class="uss-linked-match-footer">';
	$out .= '<a href="' . esc_url( $permalink ) . '" class="uss-linked-card-cta">' . esc_html( $cta_lbl ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
	$out .= '</div>';
	$out .= '</article>';

	return $out;
}

/**
 * Renderizza l'Hub Torneo e Media (card torneo con CTA dirette, galleria foto e video YouTube)
 * sugli articoli News che hanno collegamenti impostati.
 *
 * @param int $post_id ID articolo News.
 * @return string
 */
function uss_sport_render_article_sport_hub( $post_id ) {
	$hub = uss_sport_get_article_links( $post_id );
	if (
		0 === $hub['competition_id']
		&& 0 === $hub['gallery_id']
		&& '' === $hub['youtube_url']
		&& '' === $hub['youtube_highlights_url']
	) {
		return '';
	}

	$is_en = uss_sport_is_english();
	$out   = '<section class="uss-article-hub" aria-label="' . esc_attr( $is_en ? 'Related tournament and media' : 'Torneo e media collegati' ) . '">';

	$cards_html = '';

	// 1. Card Torneo collegato (stile coerente con le card verticali del Match Center)
	if ( $hub['competition_id'] > 0 ) {
		$cards_html .= uss_sport_render_competition_card( $hub['competition_id'], $is_en );
	}

	// 2. Card Galleria Foto collegata (identico layout verticale del Match Center)
	if ( $hub['gallery_id'] > 0 ) {
		$gid     = $hub['gallery_id'];
		$g_url   = get_permalink( $gid );
		$g_title = get_the_title( $gid );
		$g_thumb = has_post_thumbnail( $gid ) ? get_the_post_thumbnail( $gid, 'medium_large', array( 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';

		$cards_html .= '<article class="uss-linked-card uss-hub-gallery-card">';
		if ( '' !== $g_thumb ) {
			$cards_html .= '<a href="' . esc_url( $g_url ) . '" class="uss-linked-card-thumb" aria-hidden="true" tabindex="-1">' . $g_thumb . '</a>';
		}
		$cards_html .= '<div class="uss-linked-card-body">';
		$cards_html .= '<span class="uss-linked-card-kicker"><i class="fa-solid fa-images" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Photo Gallery' : 'Galleria Fotografica' ) . '</span>';
		$cards_html .= '<h3><a href="' . esc_url( $g_url ) . '">' . esc_html( $g_title ) . '</a></h3>';
		$cards_html .= '<a href="' . esc_url( $g_url ) . '" class="uss-linked-card-cta">' . esc_html( $is_en ? 'View gallery' : 'Guarda le foto' ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
		$cards_html .= '</div>';
		$cards_html .= '</article>';
	}

	if ( '' !== $cards_html ) {
		$out .= '<div class="uss-article-hub-cards">' . $cards_html . '</div>';
	}

	// 3. Sezione Video (Livestream e/o Highlights)
	$videos_html = uss_sport_render_videos_section( $hub['youtube_url'], $hub['youtube_highlights_url'], $is_en );
	if ( '' !== $videos_html ) {
		$out .= '<div class="uss-match-card uss-article-hub-videos">';
		$out .= '<h2><i class="fa-solid fa-circle-play" aria-hidden="true"></i> ' . esc_html( $is_en ? 'Video' : 'Video' ) . '</h2>';
		$out .= $videos_html;
		$out .= '</div>';
	}

	$out .= '</section>';
	return $out;
}

/**
 * Renderizza le barre compatte in cima alle gallerie singole (senza Competizione collegata),
 * subito sotto il testo descrittivo e sopra la griglia foto:
 * - Partita collegata (se presente dal lato uss_match);
 * - Articolo News collegato (se impostato nel metabox della galleria).
 * Non stampa nulla se la galleria è una galleria madre con Competizione collegata.
 *
 * @param int $post_id ID galleria corrente.
 * @return string
 */
function uss_sport_render_gallery_match_bar( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || 'gallerie' !== get_post_type( $post_id ) ) {
		return '';
	}

	$links = uss_sport_get_gallery_links( $post_id );
	if ( $links['competition_id'] > 0 ) {
		return '';
	}

	$match_ids = uss_sport_get_related_match_ids( $post_id );
	$news_id   = absint( $links['news_id'] );

	if ( empty( $match_ids ) && 0 === $news_id ) {
		return '';
	}

	$is_en = uss_sport_is_english();
	$bars  = '';

	foreach ( $match_ids as $mid ) {
		if ( 'uss_match' !== get_post_type( $mid ) || 'publish' !== get_post_status( $mid ) ) {
			continue;
		}

		$home_id   = absint( get_post_meta( $mid, '_uss_home_team_id', true ) );
		$away_id   = absint( get_post_meta( $mid, '_uss_away_team_id', true ) );
		$home_name = $home_id ? get_the_title( $home_id ) : '';
		$away_name = $away_id ? get_the_title( $away_id ) : '';
		$home_logo = $home_id ? get_the_post_thumbnail( $home_id, 'thumbnail', array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';
		$away_logo = $away_id ? get_the_post_thumbnail( $away_id, 'thumbnail', array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ) : '';
		$h_score   = (string) get_post_meta( $mid, '_uss_home_score', true );
		$a_score   = (string) get_post_meta( $mid, '_uss_away_score', true );
		$status    = (string) get_post_meta( $mid, '_uss_status', true ) ?: 'scheduled';
		$dt_raw    = (string) get_post_meta( $mid, '_uss_match_date', true ) ?: get_post_field( 'post_date', $mid );
		$ts        = $dt_raw ? strtotime( $dt_raw ) : 0;
		$date_str  = $ts ? date_i18n( 'd M Y', $ts ) : '';
		$time_str  = $ts ? date_i18n( 'H:i', $ts ) : '';
		$has_score = in_array( $status, array( 'played', 'forfeit' ), true ) && '' !== $h_score && '' !== $a_score;
		$permalink = get_permalink( $mid );

		$meta_lbl = $is_en ? 'Match' : 'Partita';
		$cta_lbl  = $is_en ? 'View match report' : 'Vedi tabellino';

		if ( $has_score ) {
			$center_html = '<span class="uss-gmb-score">' . esc_html( $h_score . ' - ' . $a_score ) . '</span>';
		} elseif ( 'cancelled' === $status ) {
			$center_html = '<span class="uss-gmb-score is-time">—</span>';
		} elseif ( '' !== $time_str && '00:00' !== $time_str ) {
			$center_html = '<span class="uss-gmb-score is-time">' . esc_html( $time_str ) . '</span>';
		} else {
			$center_html = '<span class="uss-gmb-score is-time">vs</span>';
		}

		$bars .= '<div class="uss-gallery-match-bar">';
		$bars .= '<span class="uss-gmb-meta">';
		$bars .= '<i class="fa-solid fa-futbol" aria-hidden="true"></i>';
		$bars .= '<span class="uss-gmb-label">' . esc_html( $meta_lbl ) . '</span>';
		if ( '' !== $date_str ) {
			$bars .= '<span class="uss-gmb-sep" aria-hidden="true">&middot;</span>';
			$bars .= '<span class="uss-gmb-date">' . esc_html( $date_str ) . '</span>';
		}
		$bars .= '</span>';
		$bars .= '<span class="uss-gmb-divider" aria-hidden="true"></span>';
		$bars .= '<div class="uss-gmb-match">';
		$bars .= '<span class="uss-gmb-team">' . $home_logo . '<strong>' . esc_html( $home_name ) . '</strong></span>';
		$bars .= $center_html;
		$bars .= '<span class="uss-gmb-team">' . $away_logo . '<strong>' . esc_html( $away_name ) . '</strong></span>';
		$bars .= '</div>';
		$bars .= '<span class="uss-gmb-divider" aria-hidden="true"></span>';
		$bars .= '<a href="' . esc_url( $permalink ) . '" class="uss-gmb-cta">' . esc_html( $cta_lbl ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
		$bars .= '</div>';
	}

	if ( $news_id > 0 && 'post' === get_post_type( $news_id ) && 'publish' === get_post_status( $news_id ) ) {
		$n_url      = get_permalink( $news_id );
		$n_title    = get_the_title( $news_id );
		$n_meta_lbl = $is_en ? 'News' : 'Articolo';
		$n_cta_lbl  = $is_en ? 'Read article' : 'Leggi articolo';

		$bars .= '<div class="uss-gallery-match-bar uss-gallery-news-bar">';
		$bars .= '<span class="uss-gmb-meta">';
		$bars .= '<i class="fa-solid fa-newspaper" aria-hidden="true"></i>';
		$bars .= '<span class="uss-gmb-label">' . esc_html( $n_meta_lbl ) . '</span>';
		$bars .= '</span>';
		$bars .= '<span class="uss-gmb-divider" aria-hidden="true"></span>';
		$bars .= '<span class="uss-gmb-news-title">' . esc_html( $n_title ) . '</span>';
		$bars .= '<span class="uss-gmb-divider" aria-hidden="true"></span>';
		$bars .= '<a href="' . esc_url( $n_url ) . '" class="uss-gmb-cta">' . esc_html( $n_cta_lbl ) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>';
		$bars .= '</div>';
	}

	if ( '' === $bars ) {
		return '';
	}

	$aria_lbl = ! empty( $match_ids )
		? ( $is_en ? 'Linked match' : 'Partita collegata' )
		: ( $is_en ? 'Related article' : 'Articolo collegato' );

	return '<div class="uss-gallery-match-bar-wrap uss-related-match-wrap" role="region" aria-label="' . esc_attr( $aria_lbl ) . '">' . $bars . '</div>';
}

/**
 * Renderizza il blocco dei contenuti collegati in fondo alle gallerie madre (con Competizione collegata):
 * - Competizione collegata (.uss-hub-tournament-card) ed eventuale Articolo News collegato (.uss-hub-news-card).
 * - Sulle gallerie singole (senza Competizione collegata), Partita e Articolo vengono invece mostrati
 *   in cima tramite uss_sport_render_gallery_match_bar(), evitando card verticali isolate in fondo.
 *
 * @param int $post_id ID galleria corrente.
 * @return string
 */
function uss_sport_render_gallery_sport_hub( $post_id ) {
	if ( ! $post_id || 'gallerie' !== get_post_type( $post_id ) ) {
		return '';
	}

	$links = uss_sport_get_gallery_links( $post_id );
	if ( 0 === $links['competition_id'] ) {
		return '';
	}

	$is_en      = uss_sport_is_english();
	$cards_html = uss_sport_render_competition_card( $links['competition_id'], $is_en );

	if ( $links['news_id'] > 0 ) {
		$cards_html .= uss_sport_render_news_card( $links['news_id'], $is_en );
	}

	if ( '' === $cards_html ) {
		return '';
	}

	$section_lbl = $is_en ? 'Related content' : 'Contenuti collegati';
	$out         = '<section class="uss-article-hub uss-related-match-wrap uss-gallery-sport-hub" aria-label="' . esc_attr( $section_lbl ) . '">';
	$out        .= '<div class="uss-gallery-hub-divider"><span>' . esc_html( $section_lbl ) . '</span></div>';
	$out        .= '<div class="uss-article-hub-cards">' . $cards_html . '</div>';
	$out        .= '</section>';

	return $out;
}

/**
 * Renderizza la card verticale "Partita collegata → Vedi tabellino" su articoli News.
 * Se un articolo News ha già una Competizione collegata nell'Hub, evita la ridondanza dei box partita.
 *
 * @param int $post_id ID della News o Galleria corrente.
 * @return string
 */
function uss_sport_render_related_match_box( $post_id ) {
	if ( 'post' === get_post_type( $post_id ) ) {
		$hub = uss_sport_get_article_links( $post_id );
		if ( $hub['competition_id'] > 0 ) {
			return '';
		}
	}

	$match_ids = uss_sport_get_related_match_ids( $post_id );
	if ( empty( $match_ids ) ) {
		return '';
	}

	$is_en      = uss_sport_is_english();
	$cards_html = '';

	foreach ( $match_ids as $mid ) {
		$cards_html .= uss_sport_render_linked_match_card( $mid, $is_en );
	}

	if ( '' === $cards_html ) {
		return '';
	}

	$out  = '<section class="uss-article-hub uss-related-match-wrap" aria-label="' . esc_attr( $is_en ? 'Linked match' : 'Partita collegata' ) . '">';
	$out .= '<div class="uss-article-hub-cards">' . $cards_html . '</div>';
	$out .= '</section>';

	return $out;
}
