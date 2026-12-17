<?php
/**
 * Universal Sport Sovizzo - Sport CPTs, Taxonomies, Admin Menu & 301 Redirects
 *
 * Registra i CPT (uss_match, uss_team, uss_player, uss_staff), le tassonomie
 * (uss_competition, uss_season, uss_venue), i campi term meta dei campi (con
 * sanitizzazione dedicata iframe Google Maps) e i redirect 301 per slug corretti.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra CPT e Tassonomie del modulo Calcio Universale.
 *
 * @return void
 */
function uss_sport_register_post_types_and_taxonomies() {
	$match_slug = uss_sport_get_match_rewrite_slug();

	// 1. CPT: Partite (unico CPT pubblicamente interrogabile)
	register_post_type(
		'uss_match',
		array(
			'labels'              => array(
				'name'               => 'Partite',
				'singular_name'      => 'Partita',
				'menu_name'          => 'Partite',
				'all_items'          => 'Partite',
				'add_new'            => 'Aggiungi nuova',
				'add_new_item'       => 'Aggiungi nuova partita',
				'edit_item'          => 'Modifica partita',
				'new_item'           => 'Nuova partita',
				'view_item'          => 'Vedi partita',
				'search_items'       => 'Cerca partite',
				'not_found'          => 'Nessuna partita trovata',
				'not_found_in_trash' => 'Nessuna partita nel cestino',
			),
			'public'              => true,
			'publicly_queryable'  => true,
			'exclude_from_search' => false,
			'show_ui'             => true,
			'show_in_menu'        => 'uss-sport',
			'show_in_rest'        => false,
			'has_archive'         => false,
			'hierarchical'        => false,
			'rewrite'             => array(
				'slug'       => $match_slug,
				'with_front' => false,
			),
			'supports'            => array( 'title', 'thumbnail' ),
		)
	);

	// 2. CPT: Squadre (solo backend, usa Featured Image per il logo)
	register_post_type(
		'uss_team',
		array(
			'labels'              => array(
				'name'               => 'Squadre',
				'singular_name'      => 'Squadra',
				'menu_name'          => 'Squadre',
				'all_items'          => 'Squadre',
				'add_new'            => 'Aggiungi squadra',
				'add_new_item'       => 'Aggiungi nuova squadra',
				'edit_item'          => 'Modifica squadra',
				'new_item'           => 'Nuova squadra',
				'search_items'       => 'Cerca squadre',
				'not_found'          => 'Nessuna squadra trovata',
				'not_found_in_trash' => 'Nessuna squadra nel cestino',
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => true,
			'show_in_menu'        => 'uss-sport',
			'show_in_rest'        => false,
			'has_archive'         => false,
			'rewrite'             => false,
			'supports'            => array( 'title', 'thumbnail' ),
		)
	);

	// 3. CPT: Giocatori (solo backend)
	register_post_type(
		'uss_player',
		array(
			'labels'              => array(
				'name'               => 'Giocatori',
				'singular_name'      => 'Giocatore',
				'menu_name'          => 'Giocatori',
				'all_items'          => 'Giocatori',
				'add_new'            => 'Aggiungi giocatore',
				'add_new_item'       => 'Aggiungi nuovo giocatore',
				'edit_item'          => 'Modifica giocatore',
				'new_item'           => 'Nuovo giocatore',
				'search_items'       => 'Cerca giocatori',
				'not_found'          => 'Nessun giocatore trovato',
				'not_found_in_trash' => 'Nessun giocatore nel cestino',
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => true,
			'show_in_menu'        => 'uss-sport',
			'show_in_rest'        => false,
			'has_archive'         => false,
			'rewrite'             => false,
			'supports'            => array( 'title' ),
		)
	);

	// 4. CPT: Staff Tecnico (solo backend)
	register_post_type(
		'uss_staff',
		array(
			'labels'              => array(
				'name'               => 'Staff Tecnico',
				'singular_name'      => 'Membro Staff',
				'menu_name'          => 'Staff Tecnico',
				'all_items'          => 'Staff Tecnico',
				'add_new'            => 'Aggiungi staff',
				'add_new_item'       => 'Aggiungi membro staff',
				'edit_item'          => 'Modifica membro staff',
				'new_item'           => 'Nuovo membro staff',
				'search_items'       => 'Cerca staff',
				'not_found'          => 'Nessun membro staff trovato',
				'not_found_in_trash' => 'Nessun membro staff nel cestino',
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => true,
			'show_in_menu'        => 'uss-sport',
			'show_in_rest'        => false,
			'has_archive'         => false,
			'rewrite'             => false,
			'supports'            => array( 'title' ),
		)
	);

	// 5. Tassonomia Gerarchica: Competizioni (Torneo padre -> Girone/Fase figlio)
	register_taxonomy(
		'uss_competition',
		array( 'uss_match', 'uss_team' ),
		array(
			'labels'            => array(
				'name'              => 'Competizioni',
				'singular_name'     => 'Competizione',
				'menu_name'         => 'Competizioni',
				'all_items'         => 'Tutte le competizioni',
				'parent_item'       => 'Competizione padre (Torneo)',
				'parent_item_colon' => 'Competizione padre:',
				'edit_item'         => 'Modifica competizione',
				'update_item'       => 'Aggiorna competizione',
				'add_new_item'      => 'Aggiungi nuova competizione',
				'new_item_name'     => 'Nuovo nome competizione',
				'search_items'      => 'Cerca competizioni',
				'not_found'         => 'Nessuna competizione trovata',
			),
			'public'            => false,
			'publicly_queryable'=> false,
			'show_ui'           => true,
			'show_in_menu'      => false,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'hierarchical'      => true,
			'rewrite'           => false,
		)
	);

	// 6. Tassonomia: Stagioni
	register_taxonomy(
		'uss_season',
		array( 'uss_match' ),
		array(
			'labels'            => array(
				'name'          => 'Stagioni',
				'singular_name' => 'Stagione',
				'menu_name'     => 'Stagioni',
				'all_items'     => 'Tutte le stagioni',
				'edit_item'     => 'Modifica stagione',
				'update_item'   => 'Aggiorna stagione',
				'add_new_item'  => 'Aggiungi nuova stagione',
				'new_item_name' => 'Nuovo nome stagione',
				'search_items'  => 'Cerca stagioni',
				'not_found'     => 'Nessuna stagione trovata',
			),
			'public'            => false,
			'publicly_queryable'=> false,
			'show_ui'           => true,
			'show_in_menu'      => false,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'hierarchical'      => false,
			'rewrite'           => false,
		)
	);

	// 7. Tassonomia: Campi / Palestre
	register_taxonomy(
		'uss_venue',
		array( 'uss_match' ),
		array(
			'labels'            => array(
				'name'          => 'Campi',
				'singular_name' => 'Campo',
				'menu_name'     => 'Campi',
				'all_items'     => 'Tutti i campi',
				'edit_item'     => 'Modifica campo',
				'update_item'   => 'Aggiorna campo',
				'add_new_item'  => 'Aggiungi nuovo campo',
				'new_item_name' => 'Nuovo nome campo',
				'search_items'  => 'Cerca campi',
				'not_found'     => 'Nessun campo trovato',
			),
			'public'            => false,
			'publicly_queryable'=> false,
			'show_ui'           => true,
			'show_in_menu'      => false,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'hierarchical'      => false,
			'rewrite'           => false,
		)
	);

	// Aggiorna automaticamente le rewrite rules se cambia lo slug uss_match (es. al passaggio da partita-preview a partita).
	$last_slug = get_option( 'uss_sport_registered_match_slug', '' );
	if ( $last_slug !== $match_slug ) {
		update_option( 'uss_sport_registered_match_slug', $match_slug, true );
		flush_rewrite_rules( false );
	}
}
add_action( 'init', 'uss_sport_register_post_types_and_taxonomies', 10 );

/* ==========================================================================
   MENU WP ADMIN UNIFICATO ("CALCIO UNIVERSALE")
   ========================================================================== */

/**
 * Crea il menu di primo livello "Calcio Universale" e i link alle tassonomie.
 *
 * @return void
 */
function uss_sport_register_admin_menu() {
	add_menu_page(
		'Calcio Universale',
		'Calcio Universale',
		'edit_posts',
		'uss-sport',
		'',
		'dashicons-awards',
		24
	);

	// I CPT con show_in_menu => 'uss-sport' compaiono automaticamente (Partite, Squadre, Giocatori, Staff Tecnico).
	add_submenu_page(
		'uss-sport',
		'Competizioni',
		'Competizioni',
		'manage_categories',
		'edit-tags.php?taxonomy=uss_competition&post_type=uss_match'
	);

	add_submenu_page(
		'uss-sport',
		'Stagioni',
		'Stagioni',
		'manage_categories',
		'edit-tags.php?taxonomy=uss_season&post_type=uss_match'
	);

	add_submenu_page(
		'uss-sport',
		'Campi',
		'Campi',
		'manage_categories',
		'edit-tags.php?taxonomy=uss_venue&post_type=uss_match'
	);
}
add_action( 'admin_menu', 'uss_sport_register_admin_menu', 9 );

/**
 * Rimuove la prima voce duplicata "Calcio Universale" generata da WordPress nel sottomenu.
 *
 * @return void
 */
function uss_sport_clean_admin_submenu() {
	remove_submenu_page( 'uss-sport', 'uss-sport' );
}
add_action( 'admin_menu', 'uss_sport_clean_admin_submenu', 999 );

/**
 * Mantiene aperto ed evidenziato il menu "Calcio Universale" nelle schermate tassonomia.
 *
 * @param string $parent_file File padre corrente.
 * @return string
 */
function uss_sport_fix_taxonomy_parent_file( $parent_file ) {
	global $current_screen;
	if ( $current_screen && in_array( $current_screen->taxonomy, array( 'uss_competition', 'uss_season', 'uss_venue' ), true ) ) {
		return 'uss-sport';
	}
	return $parent_file;
}
add_filter( 'parent_file', 'uss_sport_fix_taxonomy_parent_file' );

/**
 * Evidenzia la voce di sottomenu corretta per le tassonomie sportive.
 *
 * @param string|null $submenu_file Sottomenu corrente.
 * @return string|null
 */
function uss_sport_fix_taxonomy_submenu_file( $submenu_file ) {
	global $current_screen;
	if ( $current_screen && in_array( $current_screen->taxonomy, array( 'uss_competition', 'uss_season', 'uss_venue' ), true ) ) {
		return 'edit-tags.php?taxonomy=' . $current_screen->taxonomy . '&post_type=uss_match';
	}
	return $submenu_file;
}
add_filter( 'submenu_file', 'uss_sport_fix_taxonomy_submenu_file' );

/* ==========================================================================
   CAMPI TERM META PER CAMPI / PALESTRE (uss_venue) CON SANITIZZAZIONE IFRAME
   ========================================================================== */

/**
 * Campi in creazione nuovo Campo (uss_venue).
 *
 * @return void
 */
function uss_sport_venue_add_fields() {
	wp_nonce_field( 'uss_sport_save_venue_meta', 'uss_sport_venue_nonce' );
	?>
	<div class="form-field">
		<label for="uss_venue_address">Indirizzo completo</label>
		<input type="text" name="uss_venue_address" id="uss_venue_address" value="">
		<p>Indirizzo dell'impianto (usato nella scheda partita e nei dati strutturati Schema.org).</p>
	</div>
	<div class="form-field">
		<label for="uss_venue_lat">Latitudine (opzionale)</label>
		<input type="text" name="uss_venue_lat" id="uss_venue_lat" value="" placeholder="es. 45.5262371">
	</div>
	<div class="form-field">
		<label for="uss_venue_lng">Longitudine (opzionale)</label>
		<input type="text" name="uss_venue_lng" id="uss_venue_lng" value="" placeholder="es. 11.4381777">
	</div>
	<div class="form-field">
		<label for="uss_venue_map_iframe">Iframe Google Maps (compatibile Complianz)</label>
		<textarea name="uss_venue_map_iframe" id="uss_venue_map_iframe" rows="4" placeholder='<iframe src="https://www.google.com/maps/embed?..." ...></iframe>'></textarea>
		<p>Incolla il codice <code>&lt;iframe&gt;</code> di Google Maps (o il solo URL <code>https://www.google.com/maps/embed...</code>). Solo URL Google Maps Embed HTTPS sono accettati.</p>
	</div>
	<div class="form-field">
		<label for="uss_venue_notes">Note impianto (opzionale)</label>
		<input type="text" name="uss_venue_notes" id="uss_venue_notes" value="" placeholder="es. Parcheggio gratuito, accesso disabili">
	</div>
	<?php
}
add_action( 'uss_venue_add_form_fields', 'uss_sport_venue_add_fields' );

/**
 * Campi in modifica Campo esistente (uss_venue).
 *
 * @param WP_Term $term Termine corrente.
 * @return void
 */
function uss_sport_venue_edit_fields( $term ) {
	$address = get_term_meta( $term->term_id, 'venue_address', true );
	$lat     = get_term_meta( $term->term_id, 'venue_lat', true );
	$lng     = get_term_meta( $term->term_id, 'venue_lng', true );
	$iframe  = get_term_meta( $term->term_id, 'venue_map_iframe', true );
	$notes   = get_term_meta( $term->term_id, 'venue_notes', true );

	wp_nonce_field( 'uss_sport_save_venue_meta', 'uss_sport_venue_nonce' );
	?>
	<tr class="form-field">
		<th scope="row"><label for="uss_venue_address">Indirizzo completo</label></th>
		<td>
			<input type="text" name="uss_venue_address" id="uss_venue_address" value="<?php echo esc_attr( $address ); ?>" class="large-text">
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="uss_venue_lat">Latitudine</label></th>
		<td>
			<input type="text" name="uss_venue_lat" id="uss_venue_lat" value="<?php echo esc_attr( $lat ); ?>" class="regular-text">
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="uss_venue_lng">Longitudine</label></th>
		<td>
			<input type="text" name="uss_venue_lng" id="uss_venue_lng" value="<?php echo esc_attr( $lng ); ?>" class="regular-text">
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="uss_venue_map_iframe">Iframe Google Maps</label></th>
		<td>
			<textarea name="uss_venue_map_iframe" id="uss_venue_map_iframe" rows="4" class="large-text code"><?php echo esc_textarea( $iframe ); ?></textarea>
			<p class="description">Accetta esclusivamente tag <code>&lt;iframe&gt;</code> o URL con <code>src="https://www.google.com/maps/embed..."</code>. Non viene rimosso da WordPress al salvataggio.</p>
			<?php if ( '' !== (string) $iframe ) : ?>
				<div class="uss-venue-iframe-status">
					<strong>Iframe Google Maps attivo e sanitizzato</strong> (pronto per la scheda partita e compatibile Complianz GDPR).
				</div>
			<?php endif; ?>
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="uss_venue_notes">Note impianto</label></th>
		<td>
			<input type="text" name="uss_venue_notes" id="uss_venue_notes" value="<?php echo esc_attr( $notes ); ?>" class="large-text">
		</td>
	</tr>
	<?php
}
add_action( 'uss_venue_edit_form_fields', 'uss_sport_venue_edit_fields', 10, 1 );

/**
 * Salva i term meta del Campo applicando la sanitizzazione whitelist per l'iframe Google Maps.
 *
 * @param int $term_id ID del termine salvato.
 * @return void
 */
function uss_sport_save_venue_meta( $term_id ) {
	$tax = get_taxonomy( 'uss_venue' );
	if ( ! $tax || ! current_user_can( $tax->cap->edit_terms ) ) {
		return;
	}

	if ( ! isset( $_POST['uss_sport_venue_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_venue_nonce'] ) ), 'uss_sport_save_venue_meta' ) ) {
		return;
	}

	if ( isset( $_POST['uss_venue_address'] ) ) {
		update_term_meta( $term_id, 'venue_address', sanitize_text_field( wp_unslash( $_POST['uss_venue_address'] ) ) );
	}

	if ( isset( $_POST['uss_venue_lat'] ) ) {
		$lat = preg_replace( '/[^0-9.\-]/', '', (string) wp_unslash( $_POST['uss_venue_lat'] ) );
		update_term_meta( $term_id, 'venue_lat', $lat );
	}

	if ( isset( $_POST['uss_venue_lng'] ) ) {
		$lng = preg_replace( '/[^0-9.\-]/', '', (string) wp_unslash( $_POST['uss_venue_lng'] ) );
		update_term_meta( $term_id, 'venue_lng', $lng );
	}

	if ( isset( $_POST['uss_venue_map_iframe'] ) ) {
		$term      = get_term( $term_id, 'uss_venue' );
		$term_name = ( $term && ! is_wp_error( $term ) ) ? 'Mappa: ' . $term->name : 'Mappa del campo di gioco';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitizzato tramite whitelist dedicata uss_sport_sanitize_map_iframe().
		$raw_iframe   = wp_unslash( $_POST['uss_venue_map_iframe'] );
		$clean_iframe = uss_sport_sanitize_map_iframe( $raw_iframe, $term_name );
		if ( '' !== $clean_iframe ) {
			update_term_meta( $term_id, 'venue_map_iframe', $clean_iframe );
		} else {
			delete_term_meta( $term_id, 'venue_map_iframe' );
		}
	}

	if ( isset( $_POST['uss_venue_notes'] ) ) {
		update_term_meta( $term_id, 'venue_notes', sanitize_text_field( wp_unslash( $_POST['uss_venue_notes'] ) ) );
	}
}
add_action( 'created_uss_venue', 'uss_sport_save_venue_meta' );
add_action( 'edited_uss_venue', 'uss_sport_save_venue_meta' );

/* ==========================================================================
   COLONNE ADMIN LEGGERE (VERIFICA IMMEDIATA DATI MIGRATI)
   ========================================================================== */

add_filter(
	'manage_uss_match_posts_columns',
	function ( $columns ) {
		return array(
			'cb'                       => $columns['cb'],
			'title'                    => 'Partita',
			'uss_match_date'           => 'Data / Ora',
			'uss_match_score'          => 'Risultato',
			'uss_match_status'         => 'Stato',
			'uss_match_roster'         => 'Distinta',
			'taxonomy-uss_competition' => 'Competizione',
			'taxonomy-uss_venue'       => 'Campo',
			'uss_match_links'          => 'Collegamenti',
		);
	}
);

add_action(
	'manage_uss_match_posts_custom_column',
	function ( $column, $post_id ) {
		if ( 'uss_match_date' === $column ) {
			$dt = get_post_meta( $post_id, '_uss_match_date', true );
			echo $dt ? esc_html( date_i18n( 'd/m/Y H:i', strtotime( $dt ) ) ) : '—';
		} elseif ( 'uss_match_score' === $column ) {
			$home_id = absint( get_post_meta( $post_id, '_uss_home_team_id', true ) );
			$away_id = absint( get_post_meta( $post_id, '_uss_away_team_id', true ) );
			$h_name  = $home_id ? get_the_title( $home_id ) : '?';
			$a_name  = $away_id ? get_the_title( $away_id ) : '?';
			$h_score = get_post_meta( $post_id, '_uss_home_score', true );
			$a_score = get_post_meta( $post_id, '_uss_away_score', true );
			$score   = ( '' !== $h_score && '' !== $a_score ) ? $h_score . ' - ' . $a_score : 'vs';
			echo '<strong>' . esc_html( $h_name ) . '</strong> ' . esc_html( $score ) . ' <strong>' . esc_html( $a_name ) . '</strong>';
		} elseif ( 'uss_match_status' === $column ) {
			$st     = get_post_meta( $post_id, '_uss_status', true ) ?: 'scheduled';
			$labels = uss_sport_get_match_statuses();
			$lbl    = isset( $labels[ $st ] ) ? $labels[ $st ] : $st;
			echo '<span class="uss-status-pill uss-status-pill--' . esc_attr( $st ) . '">' . esc_html( $lbl ) . '</span>';
		} elseif ( 'uss_match_roster' === $column ) {
			$home_id = absint( get_post_meta( $post_id, '_uss_home_team_id', true ) );
			$away_id = absint( get_post_meta( $post_id, '_uss_away_team_id', true ) );
			$h_cnt   = $home_id ? count( uss_sport_get_match_players( $post_id, $home_id, true ) ) : 0;
			$a_cnt   = $away_id ? count( uss_sport_get_match_players( $post_id, $away_id, true ) ) : 0;
			echo esc_html( $h_cnt . ' / ' . $a_cnt );
		} elseif ( 'uss_match_links' === $column ) {
			$links = get_post_meta( $post_id, '_uss_links', true );
			$pills = array();
			if ( is_array( $links ) ) {
				if ( ! empty( $links['news_id'] ) ) {
					$pills[] = '<span class="uss-link-pill">News</span>';
				}
				if ( ! empty( $links['gallery_id'] ) ) {
					$pills[] = '<span class="uss-link-pill">Foto</span>';
				}
				if ( ! empty( $links['tec_event_id'] ) ) {
					$pills[] = '<span class="uss-link-pill">Evento</span>';
				}
				if ( ! empty( $links['youtube_url'] ) ) {
					$pills[] = '<span class="uss-link-pill">YouTube</span>';
				}
			}
			echo ! empty( $pills ) ? '<span class="uss-link-icons">' . implode( '', $pills ) . '</span>' : '—';
		}
	},
	10,
	2
);

add_filter(
	'manage_uss_team_posts_columns',
	function ( $columns ) {
		return array(
			'cb'              => $columns['cb'],
			'uss_team_logo'   => 'Logo',
			'title'           => 'Squadra',
			'uss_team_short'  => 'Sigla',
			'uss_team_counts' => 'Rosa / Staff',
		);
	}
);

add_action(
	'manage_uss_team_posts_custom_column',
	function ( $column, $post_id ) {
		if ( 'uss_team_logo' === $column ) {
			if ( has_post_thumbnail( $post_id ) ) {
				echo get_the_post_thumbnail( $post_id, array( 36, 36 ), array( 'class' => 'uss-team-thumb-col' ) );
			} else {
				echo '—';
			}
		} elseif ( 'uss_team_short' === $column ) {
			$short = (string) get_post_meta( $post_id, '_uss_team_short', true );
			echo '' !== $short ? '<code>' . esc_html( $short ) . '</code>' : '—';
		} elseif ( 'uss_team_counts' === $column ) {
			global $wpdb;
			$like   = '%i:' . absint( $post_id ) . ';%';
			$p_cnt  = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_uss_team_ids'
					 WHERE p.post_type = 'uss_player' AND p.post_status = 'publish' AND pm.meta_value LIKE %s",
					$like
				)
			);
			$s_cnt  = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_uss_team_ids'
					 WHERE p.post_type = 'uss_staff' AND p.post_status = 'publish' AND pm.meta_value LIKE %s",
					$like
				)
			);
			echo esc_html( $p_cnt . ' gioc. / ' . $s_cnt . ' staff' );
		}
	},
	10,
	2
);

add_filter(
	'manage_uss_player_posts_columns',
	function ( $columns ) {
		return array(
			'cb'                => $columns['cb'],
			'title'             => 'Giocatore',
			'uss_player_role'   => 'Ruolo',
			'uss_player_number' => 'N° Abituale',
			'uss_player_team'   => 'Squadra/e',
		);
	}
);

add_action(
	'manage_uss_player_posts_custom_column',
	function ( $column, $post_id ) {
		if ( 'uss_player_role' === $column ) {
			$role  = absint( get_post_meta( $post_id, '_uss_role', true ) );
			$roles = uss_sport_get_roles();
			$lbl   = isset( $roles[ $role ] ) ? $roles[ $role ] : '—';
			echo '<span class="uss-player-role-val" data-val="' . esc_attr( $role ) . '">' . esc_html( $lbl ) . '</span>';
		} elseif ( 'uss_player_number' === $column ) {
			$num = (string) get_post_meta( $post_id, '_uss_default_number', true );
			echo '' !== $num ? '<code>' . esc_html( $num ) . '</code>' : '—';
		} elseif ( 'uss_player_team' === $column ) {
			$team_ids = get_post_meta( $post_id, '_uss_team_ids', true );
			if ( is_array( $team_ids ) && ! empty( $team_ids ) ) {
				$names = array_filter( array_map( 'get_the_title', array_map( 'absint', $team_ids ) ) );
				echo esc_html( implode( ', ', $names ) );
			} else {
				echo '—';
			}
		}
	},
	10,
	2
);

add_filter(
	'manage_uss_staff_posts_columns',
	function ( $columns ) {
		return array(
			'cb'             => $columns['cb'],
			'title'          => 'Nome',
			'uss_staff_role' => 'Ruolo Staff',
			'uss_staff_team' => 'Squadra/e',
		);
	}
);

add_action(
	'manage_uss_staff_posts_custom_column',
	function ( $column, $post_id ) {
		if ( 'uss_staff_role' === $column ) {
			$role  = (string) get_post_meta( $post_id, '_uss_staff_role', true );
			$roles = uss_sport_get_staff_roles();
			echo isset( $roles[ $role ] ) ? esc_html( $roles[ $role ] ) : ( '' !== $role ? esc_html( $role ) : '—' );
		} elseif ( 'uss_staff_team' === $column ) {
			$team_ids = get_post_meta( $post_id, '_uss_team_ids', true );
			if ( is_array( $team_ids ) && ! empty( $team_ids ) ) {
				$names = array_filter( array_map( 'get_the_title', array_map( 'absint', $team_ids ) ) );
				echo esc_html( implode( ', ', $names ) );
			} else {
				echo '—';
			}
		}
	},
	10,
	2
);

add_filter(
	'manage_edit-uss_venue_columns',
	function ( $columns ) {
		$columns['venue_address'] = 'Indirizzo';
		$columns['venue_map']     = 'Mappa Google';
		return $columns;
	}
);

add_filter(
	'manage_uss_venue_custom_column',
	function ( $content, $column_name, $term_id ) {
		if ( 'venue_address' === $column_name ) {
			$addr = get_term_meta( $term_id, 'venue_address', true );
			return $addr ? esc_html( $addr ) : '—';
		}
		if ( 'venue_map' === $column_name ) {
			$iframe = get_term_meta( $term_id, 'venue_map_iframe', true );
			return $iframe ? '<span style="color:#28a745;font-weight:bold;">Iframe OK</span>' : '<span style="color:#999;">Assente</span>';
		}
		return $content;
	},
	10,
	3
);

add_filter(
	'manage_edit-uss_competition_columns',
	function ( $columns ) {
		$columns['comp_season'] = 'Stagione';
		$columns['comp_status'] = 'Stato';
		$columns['comp_mode']   = 'Classifica';
		$columns['comp_vis']    = 'Visibilità';
		return $columns;
	}
);

add_filter(
	'manage_uss_competition_custom_column',
	function ( $content, $column_name, $term_id ) {
		if ( 'comp_season' === $column_name ) {
			$sid = absint( get_term_meta( $term_id, 'comp_season_id', true ) );
			if ( $sid ) {
				$s_term = get_term( $sid, 'uss_season' );
				return ( $s_term && ! is_wp_error( $s_term ) ) ? esc_html( $s_term->name ) : '—';
			}
			return '—';
		}
		if ( 'comp_status' === $column_name ) {
			$st     = get_term_meta( $term_id, 'comp_status', true ) ?: 'in_corso';
			$labels = uss_sport_get_competition_statuses();
			$lbl    = isset( $labels[ $st ] ) ? $labels[ $st ] : $st;
			$colors = array(
				'in_corso'     => '#28a745',
				'non_iniziata' => '#e67e22',
				'finita'       => '#6c757d',
			);
			$col    = isset( $colors[ $st ] ) ? $colors[ $st ] : '#555';
			return '<span class="uss-comp-status-val" data-val="' . esc_attr( $st ) . '" style="color:' . esc_attr( $col ) . ';font-weight:bold;">' . esc_html( $lbl ) . '</span>';
		}
		if ( 'comp_mode' === $column_name ) {
			$mode       = get_term_meta( $term_id, 'comp_standings_mode', true ) ?: 'auto';
			$mode_names = array(
				'auto'   => 'Auto',
				'manual' => 'Manuale',
				'none'   => 'Nessuna',
			);
			return esc_html( isset( $mode_names[ $mode ] ) ? $mode_names[ $mode ] : $mode );
		}
		if ( 'comp_vis' === $column_name ) {
			$hidden = '1' === (string) get_term_meta( $term_id, 'comp_hidden', true ) ? '1' : '0';
			if ( '1' === $hidden ) {
				return '<span class="uss-comp-vis-val" data-val="1" style="color:#dc3545;font-weight:bold;">Nascosta</span>';
			}
			return '<span class="uss-comp-vis-val" data-val="0" style="color:#28a745;font-weight:bold;">Visibile</span>';
		}
		return $content;
	},
	10,
	3
);

/* ==========================================================================
   REDIRECT 301 AUTOMATICO PER SLUG STORICI CORRETTI (ATTIVO ALLO SWITCH)
   ========================================================================== */

/**
 * Gestisce i redirect 301 automatici per vecchi slug partita (es. refuso #416
 * 'univesal-sport-sovizzo-vs-atletico-vicentino' -> 'universal-sport-sovizzo-vs-atletico-vicentino').
 * Si attiva automaticamente appena SportsPress viene disattivato e uss_match acquisisce /partita/.
 *
 * @return void
 */
function uss_sport_handle_legacy_slug_redirects() {
	if ( is_admin() || uss_sport_is_sportspress_active() ) {
		return;
	}

	$redirects = get_option( 'uss_sport_slug_redirects', array() );
	if ( ! is_array( $redirects ) || empty( $redirects ) ) {
		return;
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$path        = trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );
	if ( '' === $path ) {
		return;
	}

	// Supporta sia /partita/{old-slug}/ sia il prefisso lingua TranslatePress /en/partita/{old-slug}/
	if ( preg_match( '#^((?:[a-z]{2}/)?)partita/([^/]+)$#i', $path, $matches ) ) {
		$lang_prefix = $matches[1];
		$old_slug    = sanitize_title( $matches[2] );

		if ( isset( $redirects[ $old_slug ] ) && '' !== $redirects[ $old_slug ] ) {
			$new_slug   = sanitize_title( $redirects[ $old_slug ] );
			$target_url = home_url( '/' . $lang_prefix . 'partita/' . $new_slug . '/' );
			wp_safe_redirect( $target_url, 301 );
			exit;
		}
	}
}
add_action( 'template_redirect', 'uss_sport_handle_legacy_slug_redirects', 1 );
