<?php
/**
 * Universal Sport Sovizzo - WP Admin Match Editor (uss_match)
 *
 * Metabox ergonomici per Dati Gara, Punteggio/Parziali (4 tempi + TS/Rigori),
 * Distinte Casa/Ospite con caricamento rosa AJAX e validatore live non bloccante,
 * Staff Tecnico filtrato per squadra, Collegamenti Sito e filtri lista admin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ==========================================================================
   ENQUEUE ASSET ADMIN (SOLO SCHERMATE CALCIO UNIVERSALE)
   ========================================================================== */

/**
 * Carica admin-sport.css e admin-sport.js esclusivamente sulle schermate admin del modulo sportivo.
 *
 * @param string $hook_suffix Suffisso pagina admin corrente.
 * @return void
 */
function uss_sport_enqueue_admin_assets( $hook_suffix ) {
	$screen = get_current_screen();
	if ( ! $screen ) {
		return;
	}

	$sport_post_types = array( 'uss_match', 'uss_team', 'uss_player', 'uss_staff' );
	$sport_taxonomies = array( 'uss_competition', 'uss_season', 'uss_venue' );

	$is_sport_screen = in_array( $screen->post_type, $sport_post_types, true )
		|| in_array( $screen->taxonomy, $sport_taxonomies, true )
		|| ( strpos( (string) $hook_suffix, 'uss-sport' ) !== false );
	$is_linked_editor = in_array( $screen->post_type, array( 'post', 'gallerie' ), true );

	if ( ! $is_sport_screen && ! $is_linked_editor ) {
		return;
	}

	$css_path = USS_SPORT_DIR . '/assets/admin-sport.css';
	$js_path  = USS_SPORT_DIR . '/assets/admin-sport.js';

	if ( file_exists( $css_path ) ) {
		wp_enqueue_style(
			'uss-sport-admin',
			USS_SPORT_URI . '/assets/admin-sport.css',
			array(),
			filemtime( $css_path )
		);
	}

	if ( $is_sport_screen && file_exists( $js_path ) ) {
		wp_enqueue_script(
			'uss-sport-admin',
			USS_SPORT_URI . '/assets/admin-sport.js',
			array( 'jquery' ),
			filemtime( $js_path ),
			true
		);

		$teams_list = array();
		if ( 'uss_competition' === $screen->taxonomy ) {
			$teams = get_posts(
				array(
					'post_type'      => 'uss_team',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			);
			foreach ( $teams as $t ) {
				$teams_list[] = array(
					'id'   => (int) $t->ID,
					'name' => $t->post_title,
				);
			}
		}

		wp_localize_script(
			'uss-sport-admin',
			'ussSportAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'uss_sport_admin_nonce' ),
				'roles'   => uss_sport_get_roles( false ),
				'teams'   => $teams_list,
			)
		);
	}
}
add_action( 'admin_enqueue_scripts', 'uss_sport_enqueue_admin_assets' );

/* ==========================================================================
   REGISTRAZIONE METABOX PARTITA (uss_match)
   ========================================================================== */

/**
 * Registra i 5 metabox dell'editor Partita e rimuove i box tassonomia ridondanti dalla sidebar.
 *
 * @return void
 */
function uss_sport_register_match_metaboxes() {
	// Rimuove i box sidebar standard perché Competizione, Stagione e Campo sono integrati in "Dati Gara".
	remove_meta_box( 'uss_competitiondiv', 'uss_match', 'side' );
	remove_meta_box( 'tagsdiv-uss_season', 'uss_match', 'side' );
	remove_meta_box( 'tagsdiv-uss_venue', 'uss_match', 'side' );

	add_meta_box(
		'uss-match-details-box',
		'1. Dati Gara',
		'uss_sport_render_match_details_metabox',
		'uss_match',
		'normal',
		'high'
	);

	add_meta_box(
		'uss-match-scores-box',
		'2. Punteggio e Parziali (4 Tempi + TS/Rigori)',
		'uss_sport_render_match_scores_metabox',
		'uss_match',
		'normal',
		'high'
	);

	add_meta_box(
		'uss-match-rosters-box',
		'3. Distinte e Marcatori (Casa & Ospite)',
		'uss_sport_render_match_rosters_metabox',
		'uss_match',
		'normal',
		'default'
	);

	add_meta_box(
		'uss-match-staff-box',
		'4. Staff Tecnico',
		'uss_sport_render_match_staff_metabox',
		'uss_match',
		'normal',
		'default'
	);

	add_meta_box(
		'uss-match-links-box',
		'5. Collegamenti Sito e Note Gara',
		'uss_sport_render_match_links_metabox',
		'uss_match',
		'normal',
		'default'
	);
}
add_action( 'add_meta_boxes_uss_match', 'uss_sport_register_match_metaboxes' );

/* ==========================================================================
   1. METABOX DATI GARA
   ========================================================================== */

/**
 * Renderizza il metabox "Dati Gara".
 *
 * @param WP_Post $post Post partita corrente.
 * @return void
 */
function uss_sport_render_match_details_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_match', 'uss_sport_match_nonce' );

	$home_team_id = absint( get_post_meta( $post->ID, '_uss_home_team_id', true ) );
	$away_team_id = absint( get_post_meta( $post->ID, '_uss_away_team_id', true ) );
	$status       = (string) get_post_meta( $post->ID, '_uss_status', true );
	if ( '' === $status ) {
		$status = 'scheduled';
	}

	$match_date = (string) get_post_meta( $post->ID, '_uss_match_date', true );
	if ( '' === $match_date && 'auto-draft' !== $post->post_status ) {
		$match_date = $post->post_date;
	}
	$dt_local = '';
	if ( '' !== $match_date ) {
		$ts = strtotime( $match_date );
		if ( $ts ) {
			$dt_local = date( 'Y-m-d\TH:i', $ts );
		}
	}

	$round_label = (string) get_post_meta( $post->ID, '_uss_round_label', true );

	// Determina la competizione selezionata (preferisce il girone figlio se presente, altrimenti il padre).
	$assigned_comps = wp_get_object_terms( $post->ID, 'uss_competition' );
	$selected_comp  = 0;
	if ( ! is_wp_error( $assigned_comps ) && ! empty( $assigned_comps ) ) {
		foreach ( $assigned_comps as $c ) {
			if ( (int) $c->parent > 0 ) {
				$selected_comp = (int) $c->term_id;
				break;
			}
		}
		if ( 0 === $selected_comp ) {
			$selected_comp = (int) $assigned_comps[0]->term_id;
		}
	}

	$assigned_seasons = wp_get_object_terms( $post->ID, 'uss_season', array( 'fields' => 'ids' ) );
	$selected_season  = ( ! is_wp_error( $assigned_seasons ) && ! empty( $assigned_seasons ) ) ? (int) $assigned_seasons[0] : 0;

	$assigned_venues = wp_get_object_terms( $post->ID, 'uss_venue', array( 'fields' => 'ids' ) );
	$selected_venue  = ( ! is_wp_error( $assigned_venues ) && ! empty( $assigned_venues ) ) ? (int) $assigned_venues[0] : 0;

	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$all_comps = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $all_comps ) ) {
		$all_comps = array();
	}

	// Ordina competizioni gerarchicamente (padre seguito dai suoi figli).
	$parents  = array();
	$children = array();
	foreach ( $all_comps as $c ) {
		if ( 0 === (int) $c->parent ) {
			$parents[] = $c;
		} else {
			$children[ (int) $c->parent ][] = $c;
		}
	}

	$seasons = get_terms(
		array(
			'taxonomy'   => 'uss_season',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'DESC',
		)
	);
	if ( is_wp_error( $seasons ) ) {
		$seasons = array();
	}

	$venues = get_terms(
		array(
			'taxonomy'   => 'uss_venue',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $venues ) ) {
		$venues = array();
	}

	$statuses = uss_sport_get_match_statuses( false );
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_home_team_id">Squadra Casa</label>
			<select id="uss_home_team_id" name="uss_home_team_id">
				<option value="0">— Seleziona squadra casa —</option>
				<?php foreach ( $teams as $t ) : ?>
					<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( $home_team_id, (int) $t->ID ); ?>>
						<?php echo esc_html( $t->post_title ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_away_team_id">Squadra Ospite</label>
			<select id="uss_away_team_id" name="uss_away_team_id">
				<option value="0">— Seleziona squadra ospite —</option>
				<?php foreach ( $teams as $t ) : ?>
					<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( $away_team_id, (int) $t->ID ); ?>>
						<?php echo esc_html( $t->post_title ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_match_date">Data e Ora della partita</label>
			<input type="datetime-local" id="uss_match_date" name="uss_match_date" value="<?php echo esc_attr( $dt_local ); ?>">
		</div>

		<div class="uss-admin-field">
			<label for="uss_match_status">Stato Partita</label>
			<select id="uss_match_status" name="uss_match_status">
				<?php foreach ( $statuses as $st_key => $st_label ) : ?>
					<option value="<?php echo esc_attr( $st_key ); ?>" <?php selected( $status, $st_key ); ?>>
						<?php echo esc_html( $st_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_competition_id">Competizione / Girone</label>
			<select id="uss_competition_id" name="uss_competition_id">
				<option value="0">— Seleziona competizione —</option>
				<?php foreach ( $parents as $p ) : ?>
					<option value="<?php echo esc_attr( $p->term_id ); ?>" <?php selected( $selected_comp, (int) $p->term_id ); ?>>
						<?php echo esc_html( $p->name ); ?>
					</option>
					<?php if ( ! empty( $children[ (int) $p->term_id ] ) ) : ?>
						<?php foreach ( $children[ (int) $p->term_id ] as $ch ) : ?>
							<option value="<?php echo esc_attr( $ch->term_id ); ?>" <?php selected( $selected_comp, (int) $ch->term_id ); ?>>
								&nbsp;&nbsp;&mdash; <?php echo esc_html( $ch->name ); ?>
							</option>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
			<span class="description">Se scegli un girone figlio, la partita verrà associata automaticamente anche al torneo padre.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_season_id">Stagione</label>
			<select id="uss_season_id" name="uss_season_id">
				<option value="0">— Seleziona stagione —</option>
				<?php foreach ( $seasons as $s ) : ?>
					<option value="<?php echo esc_attr( $s->term_id ); ?>" <?php selected( $selected_season, (int) $s->term_id ); ?>>
						<?php echo esc_html( $s->name ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_venue_id">Campo / Palestra</label>
			<select id="uss_venue_id" name="uss_venue_id">
				<option value="0">— Seleziona campo —</option>
				<?php foreach ( $venues as $v ) : ?>
					<option value="<?php echo esc_attr( $v->term_id ); ?>" <?php selected( $selected_venue, (int) $v->term_id ); ?>>
						<?php echo esc_html( $v->name ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_round_label">Etichetta Turno / Giornata (opzionale)</label>
			<div class="uss-admin-inline-row">
				<input type="text" id="uss_round_label" name="uss_round_label" value="<?php echo esc_attr( $round_label ); ?>" placeholder="es. 1° Partita, Semifinale, Finale">
				<button type="button" class="button" id="uss-generate-title-btn">Genera titolo</button>
			</div>
		</div>
	</div>
	<?php
}

/* ==========================================================================
   2. METABOX PUNTEGGIO E PARZIALI
   ========================================================================== */

/**
 * Renderizza il metabox "Punteggio e Parziali".
 *
 * @param WP_Post $post Post partita corrente.
 * @return void
 */
function uss_sport_render_match_scores_metabox( $post ) {
	$home_score = (string) get_post_meta( $post->ID, '_uss_home_score', true );
	$away_score = (string) get_post_meta( $post->ID, '_uss_away_score', true );
	$periods    = get_post_meta( $post->ID, '_uss_periods', true );
	if ( ! is_array( $periods ) ) {
		$periods = array();
	}

	$defaults = array(
		'q1_home'        => '',
		'q1_away'        => '',
		'q2_home'        => '',
		'q2_away'        => '',
		'q3_home'        => '',
		'q3_away'        => '',
		'q4_home'        => '',
		'q4_away'        => '',
		'ot1_home'       => '',
		'ot1_away'       => '',
		'ot2_home'       => '',
		'ot2_away'       => '',
		'pens_home'      => '',
		'pens_away'      => '',
		'decided_by'     => 'regular',
		'own_goals_home' => 0,
		'own_goals_away' => 0,
		'status_note'    => '',
	);
	$p = wp_parse_args( $periods, $defaults );

	$has_extra = ( '' !== (string) $p['ot1_home'] || '' !== (string) $p['ot1_away'] || '' !== (string) $p['ot2_home'] || '' !== (string) $p['ot2_away'] || '' !== (string) $p['pens_home'] || '' !== (string) $p['pens_away'] || 'regular' !== $p['decided_by'] );
	?>
	<table class="uss-score-table">
		<thead>
			<tr>
				<th>Squadra</th>
				<th>1° T</th>
				<th>2° T</th>
				<th>3° T</th>
				<th>4° T</th>
				<th>Totale</th>
				<th title="Autogol avversari a favore di questa squadra (non assegnati ai marcatori)">Autogol a favore</th>
			</tr>
		</thead>
		<tbody>
			<tr>
				<td><span class="uss-label-home-team">Squadra Casa</span></td>
				<td><input type="number" class="uss-period-input" data-side="home" name="uss_periods[q1_home]" value="<?php echo esc_attr( $p['q1_home'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="home" name="uss_periods[q2_home]" value="<?php echo esc_attr( $p['q2_home'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="home" name="uss_periods[q3_home]" value="<?php echo esc_attr( $p['q3_home'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="home" name="uss_periods[q4_home]" value="<?php echo esc_attr( $p['q4_home'] ); ?>" min="0"></td>
				<td><input type="number" id="uss_home_score" class="uss-score-total-input" name="uss_home_score" value="<?php echo esc_attr( $home_score ); ?>" min="0"></td>
				<td><input type="number" id="uss_own_goals_home" name="uss_periods[own_goals_home]" value="<?php echo esc_attr( intval( $p['own_goals_home'] ) ); ?>" min="0"></td>
			</tr>
			<tr>
				<td><span class="uss-label-away-team">Squadra Ospite</span></td>
				<td><input type="number" class="uss-period-input" data-side="away" name="uss_periods[q1_away]" value="<?php echo esc_attr( $p['q1_away'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="away" name="uss_periods[q2_away]" value="<?php echo esc_attr( $p['q2_away'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="away" name="uss_periods[q3_away]" value="<?php echo esc_attr( $p['q3_away'] ); ?>" min="0"></td>
				<td><input type="number" class="uss-period-input" data-side="away" name="uss_periods[q4_away]" value="<?php echo esc_attr( $p['q4_away'] ); ?>" min="0"></td>
				<td><input type="number" id="uss_away_score" class="uss-score-total-input" name="uss_away_score" value="<?php echo esc_attr( $away_score ); ?>" min="0"></td>
				<td><input type="number" id="uss_own_goals_away" name="uss_periods[own_goals_away]" value="<?php echo esc_attr( intval( $p['own_goals_away'] ) ); ?>" min="0"></td>
			</tr>
		</tbody>
	</table>

	<div class="uss-score-actions">
		<button type="button" class="button uss-forfeit-btn" data-winner="home">Imposta 6–0 a tavolino (Casa)</button>
		<button type="button" class="button uss-forfeit-btn" data-winner="away">Imposta 0–6 a tavolino (Ospite)</button>
		<span class="description">Inserendo i parziali il Totale si aggiorna automaticamente (resta comunque modificabile a mano).</span>
	</div>

	<details class="uss-collapsible" <?php echo $has_extra ? 'open' : ''; ?>>
		<summary>Tempi Supplementari, Calci di Rigore (d.c.r.) e Note Stato</summary>
		<div class="uss-admin-grid uss-admin-grid--3">
			<div class="uss-admin-field">
				<label for="uss_ot1_home">1° TS (Casa / Ospite)</label>
				<div class="uss-admin-inline-row">
					<input type="number" id="uss_ot1_home" class="uss-period-input" data-side="home" name="uss_periods[ot1_home]" value="<?php echo esc_attr( $p['ot1_home'] ); ?>" min="0" placeholder="Casa">
					<input type="number" id="uss_ot1_away" class="uss-period-input" data-side="away" name="uss_periods[ot1_away]" value="<?php echo esc_attr( $p['ot1_away'] ); ?>" min="0" placeholder="Ospite">
				</div>
			</div>

			<div class="uss-admin-field">
				<label for="uss_ot2_home">2° TS (Casa / Ospite)</label>
				<div class="uss-admin-inline-row">
					<input type="number" id="uss_ot2_home" class="uss-period-input" data-side="home" name="uss_periods[ot2_home]" value="<?php echo esc_attr( $p['ot2_home'] ); ?>" min="0" placeholder="Casa">
					<input type="number" id="uss_ot2_away" class="uss-period-input" data-side="away" name="uss_periods[ot2_away]" value="<?php echo esc_attr( $p['ot2_away'] ); ?>" min="0" placeholder="Ospite">
				</div>
			</div>

			<div class="uss-admin-field">
				<label for="uss_pens_home">Rigori finali d.c.r. (Casa / Ospite)</label>
				<div class="uss-admin-inline-row">
					<input type="number" id="uss_pens_home" name="uss_periods[pens_home]" value="<?php echo esc_attr( $p['pens_home'] ); ?>" min="0" placeholder="Casa">
					<input type="number" id="uss_pens_away" name="uss_periods[pens_away]" value="<?php echo esc_attr( $p['pens_away'] ); ?>" min="0" placeholder="Ospite">
				</div>
				<span class="description">I rigori dello shootout finale non si sommano ai marcatori.</span>
			</div>

			<div class="uss-admin-field">
				<label for="uss_decided_by">Esito deciso da</label>
				<select id="uss_decided_by" name="uss_periods[decided_by]">
					<option value="regular" <?php selected( $p['decided_by'], 'regular' ); ?>>Tempi regolamentari</option>
					<option value="ot" <?php selected( $p['decided_by'], 'ot' ); ?>>Tempi supplementari (d.t.s.)</option>
					<option value="pens" <?php selected( $p['decided_by'], 'pens' ); ?>>Calci di rigore (d.c.r.)</option>
				</select>
			</div>

			<div class="uss-admin-field" style="grid-column: span 2;">
				<label for="uss_status_note">Nota stato (es. motivo rinvio / 6–0 a tavolino)</label>
				<input type="text" id="uss_status_note" name="uss_periods[status_note]" value="<?php echo esc_attr( $p['status_note'] ); ?>" placeholder="es. Rimandata per indisponibilità impianto / 6-0 a tavolino Regola 1">
			</div>
		</div>
	</details>
	<?php
}

/* ==========================================================================
   3. METABOX DISTINTE E MARCATORI (wp_uss_match_players)
   ========================================================================== */

/**
 * Renderizza il metabox "Distinte e Marcatori" con validatore live non bloccante.
 *
 * @param WP_Post $post Post partita corrente.
 * @return void
 */
function uss_sport_render_match_rosters_metabox( $post ) {
	$home_team_id = absint( get_post_meta( $post->ID, '_uss_home_team_id', true ) );
	$away_team_id = absint( get_post_meta( $post->ID, '_uss_away_team_id', true ) );

	$home_rows = $home_team_id ? uss_sport_get_match_players( $post->ID, $home_team_id, true ) : array();
	$away_rows = $away_team_id ? uss_sport_get_match_players( $post->ID, $away_team_id, true ) : array();

	$all_players = get_posts(
		array(
			'post_type'      => 'uss_player',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$roles = uss_sport_get_roles( false );
	?>
	<input type="hidden" name="uss_sport_rosters_submitted" value="1">

	<div id="uss-match-validator" class="uss-validator-box is-ok" role="status" aria-live="polite">
		<p class="uss-validator-title">Validatore live Calcio Universale (non bloccante)</p>
		<ul id="uss-match-validator-list" class="uss-validator-list">
			<li class="v-ok">Verifica in corso...</li>
		</ul>
	</div>

	<div class="uss-rosters-wrap">
		<?php
		$sides = array(
			'home' => array(
				'label_class' => 'uss-label-home-team',
				'fallback'    => 'Squadra Casa',
				'rows'        => $home_rows,
			),
			'away' => array(
				'label_class' => 'uss-label-away-team',
				'fallback'    => 'Squadra Ospite',
				'rows'        => $away_rows,
			),
		);

		foreach ( $sides as $side_key => $side_data ) :
			$rows = $side_data['rows'];
			?>
			<div class="uss-roster-panel" data-side="<?php echo esc_attr( $side_key ); ?>">
				<div class="uss-roster-header">
					<h4>
						<span class="<?php echo esc_attr( $side_data['label_class'] ); ?>"><?php echo esc_html( $side_data['fallback'] ); ?></span>
						<span id="uss-roster-count-<?php echo esc_attr( $side_key ); ?>" class="uss-roster-count-badge">0 presenti</span>
					</h4>
					<div class="uss-admin-inline-row">
						<button type="button" class="button button-secondary uss-load-roster-btn" data-side="<?php echo esc_attr( $side_key ); ?>">Carica rosa squadra</button>
						<button type="button" class="button uss-sort-roster-btn" data-side="<?php echo esc_attr( $side_key ); ?>" title="Ordina per Ruolo (5→1) e Numero maglia">Ordina</button>
					</div>
				</div>

				<table class="uss-roster-table">
					<thead>
						<tr>
							<th title="Presente / Sceso in campo">Pres.</th>
							<th title="Numero maglia a 2 cifre">N°</th>
							<th class="col-player">Giocatore</th>
							<th>Ruolo</th>
							<th>Gol</th>
							<th title="Di cui su calcio di rigore in gara (opzionale)">Rig.</th>
							<th title="Capitano">K</th>
							<th title="Vicecapitano">VK</th>
							<th></th>
						</tr>
					</thead>
					<tbody id="uss-roster-tbody-<?php echo esc_attr( $side_key ); ?>" data-next-index="<?php echo esc_attr( count( $rows ) ); ?>">
						<?php if ( empty( $rows ) ) : ?>
							<tr class="uss-roster-empty">
								<td colspan="9"><em>Nessun giocatore in distinta. Usa "Carica rosa squadra" o aggiungi un giocatore.</em></td>
							</tr>
						<?php else : ?>
							<?php foreach ( $rows as $idx => $r ) : ?>
								<?php
								$prefix = 'uss_roster[' . $side_key . '][' . $idx . ']';
								?>
								<tr class="uss-roster-row" data-player-id="<?php echo esc_attr( $r['player_id'] ); ?>">
									<td>
										<input type="hidden" name="<?php echo esc_attr( $prefix . '[player_id]' ); ?>" value="<?php echo esc_attr( $r['player_id'] ); ?>">
										<input type="checkbox" class="uss-played-cb" name="<?php echo esc_attr( $prefix . '[played]' ); ?>" value="1" <?php checked( (int) $r['played'], 1 ); ?> title="Presente / Sceso in campo">
									</td>
									<td>
										<input type="text" class="uss-jersey-input" name="<?php echo esc_attr( $prefix . '[jersey_number]' ); ?>" value="<?php echo esc_attr( $r['jersey_number'] ); ?>" maxlength="10" placeholder="es. 51">
									</td>
									<td class="col-player"><?php echo esc_html( $r['player_name'] ); ?></td>
									<td>
										<select class="uss-role-select" name="<?php echo esc_attr( $prefix . '[role_group]' ); ?>">
											<option value="0">—</option>
											<?php foreach ( $roles as $r_val => $r_lbl ) : ?>
												<option value="<?php echo esc_attr( $r_val ); ?>" <?php selected( (int) $r['role_group'], (int) $r_val ); ?>>
													<?php echo esc_html( $r_lbl ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
									<td>
										<input type="number" class="uss-goals-input" name="<?php echo esc_attr( $prefix . '[goals]' ); ?>" value="<?php echo esc_attr( (int) $r['goals'] ); ?>" min="0" max="99">
									</td>
									<td>
										<input type="number" class="uss-pens-input" name="<?php echo esc_attr( $prefix . '[penalty_goals]' ); ?>" value="<?php echo esc_attr( (int) $r['penalty_goals'] ); ?>" min="0" max="99">
									</td>
									<td>
										<input type="checkbox" class="uss-cap-cb" name="<?php echo esc_attr( $prefix . '[is_captain]' ); ?>" value="1" <?php checked( (int) $r['is_captain'], 1 ); ?> title="Capitano (K)">
									</td>
									<td>
										<input type="checkbox" class="uss-vcap-cb" name="<?php echo esc_attr( $prefix . '[is_vice_captain]' ); ?>" value="1" <?php checked( (int) $r['is_vice_captain'], 1 ); ?> title="Vicecapitano (VK)">
									</td>
									<td>
										<button type="button" class="button uss-btn-remove-row" title="Rimuovi dalla distinta">&times;</button>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>

				<div class="uss-roster-add-bar">
					<select id="uss-add-player-select-<?php echo esc_attr( $side_key ); ?>">
						<option value="">+ Aggiungi singolo giocatore...</option>
						<?php foreach ( $all_players as $pl ) : ?>
							<?php
							$pl_role   = absint( get_post_meta( $pl->ID, '_uss_role', true ) );
							$pl_number = (string) get_post_meta( $pl->ID, '_uss_default_number', true );
							$pl_label  = $pl->post_title . ( $pl_role ? ' (R' . $pl_role . ')' : '' );
							?>
							<option value="<?php echo esc_attr( $pl->ID ); ?>"
									data-name="<?php echo esc_attr( $pl->post_title ); ?>"
									data-role="<?php echo esc_attr( $pl_role ); ?>"
									data-number="<?php echo esc_attr( $pl_number ); ?>">
								<?php echo esc_html( $pl_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button uss-add-single-player-btn" data-side="<?php echo esc_attr( $side_key ); ?>">Aggiungi</button>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
}

/* ==========================================================================
   4. METABOX STAFF TECNICO
   ========================================================================== */

/**
 * Renderizza il metabox "Staff Tecnico" filtrato per squadra Casa/Ospite.
 *
 * @param WP_Post $post Post partita corrente.
 * @return void
 */
function uss_sport_render_match_staff_metabox( $post ) {
	$staff_home = get_post_meta( $post->ID, '_uss_staff_home', true );
	$staff_away = get_post_meta( $post->ID, '_uss_staff_away', true );
	$staff_home = is_array( $staff_home ) ? array_map( 'absint', $staff_home ) : array();
	$staff_away = is_array( $staff_away ) ? array_map( 'absint', $staff_away ) : array();

	$all_staff = get_posts(
		array(
			'post_type'      => 'uss_staff',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$staff_roles = uss_sport_get_staff_roles( false );
	?>
	<div class="uss-staff-grid">
		<?php
		$sides = array(
			'home' => array(
				'label_class' => 'uss-label-home-team',
				'fallback'    => 'Squadra Casa',
				'selected'    => $staff_home,
			),
			'away' => array(
				'label_class' => 'uss-label-away-team',
				'fallback'    => 'Squadra Ospite',
				'selected'    => $staff_away,
			),
		);

		foreach ( $sides as $side_key => $side_data ) :
			?>
			<div class="uss-staff-panel" data-side="<?php echo esc_attr( $side_key ); ?>">
				<h4>
					Staff — <span class="<?php echo esc_attr( $side_data['label_class'] ); ?>"><?php echo esc_html( $side_data['fallback'] ); ?></span>
				</h4>
				<p style="margin:0 0 8px;">
					<label style="font-size:12px;color:#50575e;">
						<input type="checkbox" class="uss-staff-show-all"> Mostra tutto lo staff (anche altre squadre)
					</label>
				</p>
				<div class="uss-checkbox-list">
					<?php if ( empty( $all_staff ) ) : ?>
						<em>Nessun membro staff registrato.</em>
					<?php else : ?>
						<?php foreach ( $all_staff as $st ) : ?>
							<?php
							$st_teams = get_post_meta( $st->ID, '_uss_team_ids', true );
							$st_teams = is_array( $st_teams ) ? array_map( 'absint', $st_teams ) : array();
							$st_role  = (string) get_post_meta( $st->ID, '_uss_staff_role', true );
							$role_lbl = isset( $staff_roles[ $st_role ] ) ? $staff_roles[ $st_role ] : $st_role;
							?>
							<label class="uss-staff-item" data-teams="<?php echo esc_attr( implode( ',', $st_teams ) ); ?>">
								<input type="checkbox"
									   name="uss_staff_<?php echo esc_attr( $side_key ); ?>[]"
									   value="<?php echo esc_attr( $st->ID ); ?>"
									   <?php checked( in_array( (int) $st->ID, $side_data['selected'], true ) ); ?>>
								<span><?php echo esc_html( $st->post_title ); ?></span>
								<?php if ( '' !== $role_lbl ) : ?>
									<span class="uss-staff-role-tag">(<?php echo esc_html( $role_lbl ); ?>)</span>
								<?php endif; ?>
							</label>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
}

/* ==========================================================================
   5. METABOX COLLEGAMENTI SITO E NOTE GARA
   ========================================================================== */

/**
 * Renderizza il metabox "Collegamenti Sito e Note Gara".
 *
 * @param WP_Post $post Post partita corrente.
 * @return void
 */
function uss_sport_render_match_links_metabox( $post ) {
	$links = get_post_meta( $post->ID, '_uss_links', true );
	if ( ! is_array( $links ) ) {
		$links = array();
	}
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
	$notes = (string) get_post_meta( $post->ID, '_uss_notes', true );

	$news_posts = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	);

	$galleries = post_type_exists( 'gallerie' ) ? get_posts(
		array(
			'post_type'      => 'gallerie',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	) : array();

	$tec_events = post_type_exists( 'tribe_events' ) ? get_posts(
		array(
			'post_type'      => 'tribe_events',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	) : array();
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_link_news_id">Articolo News collegato</label>
			<select id="uss_link_news_id" name="uss_links[news_id]">
				<option value="0">— Nessuna news collegata —</option>
				<?php foreach ( $news_posts as $np ) : ?>
					<option value="<?php echo esc_attr( $np->ID ); ?>" <?php selected( (int) $links['news_id'], (int) $np->ID ); ?>>
						<?php echo esc_html( $np->post_title . ' (' . date_i18n( 'd/m/Y', strtotime( $np->post_date ) ) . ')' ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_link_gallery_id">Galleria Foto collegata</label>
			<select id="uss_link_gallery_id" name="uss_links[gallery_id]">
				<option value="0">— Nessuna galleria collegata —</option>
				<?php foreach ( $galleries as $gal ) : ?>
					<option value="<?php echo esc_attr( $gal->ID ); ?>" <?php selected( (int) $links['gallery_id'], (int) $gal->ID ); ?>>
						<?php echo esc_html( $gal->post_title ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_link_tec_event_id">Evento Calendario collegato (TEC)</label>
			<select id="uss_link_tec_event_id" name="uss_links[tec_event_id]">
				<option value="0">— Nessun evento collegato —</option>
				<?php foreach ( $tec_events as $ev ) : ?>
					<?php
					$ev_start = get_post_meta( $ev->ID, '_EventStartDate', true );
					$ev_date  = $ev_start ? ' (' . date_i18n( 'd/m/Y', strtotime( $ev_start ) ) . ')' : '';
					?>
					<option value="<?php echo esc_attr( $ev->ID ); ?>" <?php selected( (int) $links['tec_event_id'], (int) $ev->ID ); ?>>
						<?php echo esc_html( $ev->post_title . $ev_date ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_link_youtube_url">Livestream / Partita intera (YouTube URL)</label>
			<input type="url" id="uss_link_youtube_url" name="uss_links[youtube_url]" value="<?php echo esc_attr( $links['youtube_url'] ); ?>" placeholder="https://www.youtube.com/watch?v=...">
			<span class="description">Accetta video singoli, playlist YouTube (?list=...) o link al canale. Compatibile con Complianz GDPR.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_link_youtube_highlights_url">Highlights (YouTube URL)</label>
			<input type="url" id="uss_link_youtube_highlights_url" name="uss_links[youtube_highlights_url]" value="<?php echo esc_attr( $links['youtube_highlights_url'] ); ?>" placeholder="https://www.youtube.com/watch?v=...">
			<span class="description">Accetta video singoli, playlist YouTube (?list=...) o link al canale. Compatibile con Complianz GDPR.</span>
		</div>

		<div class="uss-admin-field uss-admin-field--full">
			<label for="uss_match_notes">Note di gara / Ufficiali (opzionale)</label>
			<textarea id="uss_match_notes" name="uss_match_notes" rows="3" placeholder="Eventuali note aggiuntive, terna arbitrale o dettagli sulla partita..."><?php echo esc_textarea( $notes ); ?></textarea>
		</div>
	</div>
	<?php
}

/* ==========================================================================
   SALVATAGGIO PARTITA (save_post_uss_match)
   ========================================================================== */

/**
 * Sanitizza e salva tutti i metadati della partita, le tassonomie e la distinta in wp_uss_match_players.
 *
 * @param int $post_id ID del post partita.
 * @return void
 */
function uss_sport_save_match_metaboxes( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['uss_sport_match_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_match_nonce'] ) ), 'uss_sport_save_match' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// 1. Dati Gara
	$home_team_id = isset( $_POST['uss_home_team_id'] ) ? absint( $_POST['uss_home_team_id'] ) : 0;
	$away_team_id = isset( $_POST['uss_away_team_id'] ) ? absint( $_POST['uss_away_team_id'] ) : 0;
	update_post_meta( $post_id, '_uss_home_team_id', $home_team_id );
	update_post_meta( $post_id, '_uss_away_team_id', $away_team_id );

	$allowed_statuses = array_keys( uss_sport_get_match_statuses( false ) );
	$status           = isset( $_POST['uss_match_status'] ) ? sanitize_key( wp_unslash( $_POST['uss_match_status'] ) ) : 'scheduled';
	if ( ! in_array( $status, $allowed_statuses, true ) ) {
		$status = 'scheduled';
	}
	update_post_meta( $post_id, '_uss_status', $status );

	if ( isset( $_POST['uss_match_date'] ) ) {
		$raw_dt = sanitize_text_field( wp_unslash( $_POST['uss_match_date'] ) );
		if ( '' !== $raw_dt ) {
			$ts = strtotime( str_replace( 'T', ' ', $raw_dt ) );
			if ( $ts ) {
				update_post_meta( $post_id, '_uss_match_date', date( 'Y-m-d H:i:s', $ts ) );
			}
		} else {
			delete_post_meta( $post_id, '_uss_match_date' );
		}
	}

	$round_label = isset( $_POST['uss_round_label'] ) ? sanitize_text_field( wp_unslash( $_POST['uss_round_label'] ) ) : '';
	update_post_meta( $post_id, '_uss_round_label', $round_label );

	// Tassonomia Competizione: se è un girone figlio, associa automaticamente anche il torneo padre.
	$comp_id  = isset( $_POST['uss_competition_id'] ) ? absint( $_POST['uss_competition_id'] ) : 0;
	$comp_ids = array();
	if ( $comp_id > 0 ) {
		$comp_term = get_term( $comp_id, 'uss_competition' );
		if ( $comp_term && ! is_wp_error( $comp_term ) ) {
			$comp_ids[] = (int) $comp_term->term_id;
			$ancestors  = get_ancestors( $comp_term->term_id, 'uss_competition', 'taxonomy' );
			if ( ! empty( $ancestors ) ) {
				$comp_ids = array_values( array_unique( array_merge( array_map( 'intval', $ancestors ), $comp_ids ) ) );
			}
		}
	}
	wp_set_object_terms( $post_id, $comp_ids, 'uss_competition', false );

	$season_id = isset( $_POST['uss_season_id'] ) ? absint( $_POST['uss_season_id'] ) : 0;
	wp_set_object_terms( $post_id, $season_id > 0 ? array( $season_id ) : array(), 'uss_season', false );

	$venue_id = isset( $_POST['uss_venue_id'] ) ? absint( $_POST['uss_venue_id'] ) : 0;
	wp_set_object_terms( $post_id, $venue_id > 0 ? array( $venue_id ) : array(), 'uss_venue', false );

	// 2. Punteggio e Parziali
	$home_score_raw = isset( $_POST['uss_home_score'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['uss_home_score'] ) ) ) : '';
	$away_score_raw = isset( $_POST['uss_away_score'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['uss_away_score'] ) ) ) : '';
	$home_score     = ( '' !== $home_score_raw && is_numeric( $home_score_raw ) ) ? (string) max( 0, intval( $home_score_raw ) ) : '';
	$away_score     = ( '' !== $away_score_raw && is_numeric( $away_score_raw ) ) ? (string) max( 0, intval( $away_score_raw ) ) : '';
	update_post_meta( $post_id, '_uss_home_score', $home_score );
	update_post_meta( $post_id, '_uss_away_score', $away_score );

	$raw_periods  = ( isset( $_POST['uss_periods'] ) && is_array( $_POST['uss_periods'] ) ) ? wp_unslash( $_POST['uss_periods'] ) : array();
	$num_keys     = array( 'q1_home', 'q1_away', 'q2_home', 'q2_away', 'q3_home', 'q3_away', 'q4_home', 'q4_away', 'ot1_home', 'ot1_away', 'ot2_home', 'ot2_away', 'pens_home', 'pens_away' );
	$clean_period = array();
	foreach ( $num_keys as $nk ) {
		$val                 = isset( $raw_periods[ $nk ] ) ? trim( (string) $raw_periods[ $nk ] ) : '';
		$clean_period[ $nk ] = ( '' !== $val && is_numeric( $val ) ) ? (string) max( 0, intval( $val ) ) : '';
	}
	$decided_by                    = isset( $raw_periods['decided_by'] ) ? sanitize_key( $raw_periods['decided_by'] ) : 'regular';
	$clean_period['decided_by']    = in_array( $decided_by, array( 'regular', 'ot', 'pens' ), true ) ? $decided_by : 'regular';
	$clean_period['own_goals_home'] = isset( $raw_periods['own_goals_home'] ) ? max( 0, intval( $raw_periods['own_goals_home'] ) ) : 0;
	$clean_period['own_goals_away'] = isset( $raw_periods['own_goals_away'] ) ? max( 0, intval( $raw_periods['own_goals_away'] ) ) : 0;
	$clean_period['status_note']   = isset( $raw_periods['status_note'] ) ? sanitize_text_field( (string) $raw_periods['status_note'] ) : '';
	update_post_meta( $post_id, '_uss_periods', $clean_period );

	// 3. Distinte (wp_uss_match_players) — sostituzione integrale senza duplicati
	if ( isset( $_POST['uss_sport_rosters_submitted'] ) ) {
		$raw_roster  = ( isset( $_POST['uss_roster'] ) && is_array( $_POST['uss_roster'] ) ) ? wp_unslash( $_POST['uss_roster'] ) : array();
		$roster_rows = array();
		$sort_order  = 0;

		$side_team_map = array(
			'home' => $home_team_id,
			'away' => $away_team_id,
		);

		foreach ( $side_team_map as $side_key => $team_id ) {
			if ( ! $team_id || empty( $raw_roster[ $side_key ] ) || ! is_array( $raw_roster[ $side_key ] ) ) {
				continue;
			}
			foreach ( $raw_roster[ $side_key ] as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$pid = isset( $r['player_id'] ) ? absint( $r['player_id'] ) : 0;
				if ( ! $pid ) {
					continue;
				}
				$roster_rows[] = array(
					'team_id'         => $team_id,
					'player_id'       => $pid,
					'jersey_number'   => isset( $r['jersey_number'] ) ? sanitize_text_field( (string) $r['jersey_number'] ) : '',
					'role_group'      => isset( $r['role_group'] ) ? absint( $r['role_group'] ) : 0,
					'played'          => ! empty( $r['played'] ) ? 1 : 0,
					'goals'           => isset( $r['goals'] ) ? max( 0, intval( $r['goals'] ) ) : 0,
					'penalty_goals'   => isset( $r['penalty_goals'] ) ? max( 0, intval( $r['penalty_goals'] ) ) : 0,
					'is_captain'      => ! empty( $r['is_captain'] ) ? 1 : 0,
					'is_vice_captain' => ! empty( $r['is_vice_captain'] ) ? 1 : 0,
					'sort_order'      => $sort_order++,
				);
			}
		}

		uss_sport_replace_match_players( $post_id, $roster_rows );
	}

	// 4. Staff Tecnico
	$staff_home = ( isset( $_POST['uss_staff_home'] ) && is_array( $_POST['uss_staff_home'] ) )
		? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['uss_staff_home'] ) ) ) ) )
		: array();
	$staff_away = ( isset( $_POST['uss_staff_away'] ) && is_array( $_POST['uss_staff_away'] ) )
		? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['uss_staff_away'] ) ) ) ) )
		: array();
	update_post_meta( $post_id, '_uss_staff_home', $staff_home );
	update_post_meta( $post_id, '_uss_staff_away', $staff_away );

	// 5. Collegamenti Sito e Note
	$raw_links              = ( isset( $_POST['uss_links'] ) && is_array( $_POST['uss_links'] ) ) ? wp_unslash( $_POST['uss_links'] ) : array();
	$youtube_url            = isset( $raw_links['youtube_url'] ) ? uss_sport_sanitize_youtube_url( (string) $raw_links['youtube_url'] ) : '';
	$youtube_highlights_url = isset( $raw_links['youtube_highlights_url'] ) ? uss_sport_sanitize_youtube_url( (string) $raw_links['youtube_highlights_url'] ) : '';

	$clean_links = array(
		'news_id'                => isset( $raw_links['news_id'] ) ? absint( $raw_links['news_id'] ) : 0,
		'gallery_id'             => isset( $raw_links['gallery_id'] ) ? absint( $raw_links['gallery_id'] ) : 0,
		'tec_event_id'           => isset( $raw_links['tec_event_id'] ) ? absint( $raw_links['tec_event_id'] ) : 0,
		'youtube_url'            => $youtube_url,
		'youtube_highlights_url' => $youtube_highlights_url,
	);
	update_post_meta( $post_id, '_uss_links', $clean_links );

	$notes = isset( $_POST['uss_match_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['uss_match_notes'] ) ) : '';
	update_post_meta( $post_id, '_uss_notes', $notes );

	// Invalidazione esplicita cache O(1)
	uss_sport_bump_cache();
}
add_action( 'save_post_uss_match', 'uss_sport_save_match_metaboxes', 15 );

/* ==========================================================================
   AJAX: CARICA ROSA SQUADRA PER DISTINTA VELOCE
   ========================================================================== */

/**
 * Restituisce i giocatori assegnati a una squadra (ordinati per Ruolo 5→1, poi nome).
 *
 * @return void
 */
function uss_sport_ajax_load_team_roster() {
	check_ajax_referer( 'uss_sport_admin_nonce', 'nonce' );

	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( array( 'message' => 'Permessi insufficienti.' ), 403 );
	}

	$team_id = isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0;
	if ( ! $team_id || 'uss_team' !== get_post_type( $team_id ) ) {
		wp_send_json_error( array( 'message' => 'Squadra non valida.' ), 400 );
	}

	$all_players = get_posts(
		array(
			'post_type'      => 'uss_player',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$matched = array();
	foreach ( $all_players as $pl ) {
		$tids = get_post_meta( $pl->ID, '_uss_team_ids', true );
		if ( ! is_array( $tids ) || ! in_array( $team_id, array_map( 'absint', $tids ), true ) ) {
			continue;
		}
		$matched[] = array(
			'id'             => (int) $pl->ID,
			'name'           => $pl->post_title,
			'role'           => absint( get_post_meta( $pl->ID, '_uss_role', true ) ),
			'default_number' => (string) get_post_meta( $pl->ID, '_uss_default_number', true ),
		);
	}

	// Ordina per Ruolo 5 -> 1, poi alfabeticamente.
	usort(
		$matched,
		function ( $a, $b ) {
			if ( $b['role'] !== $a['role'] ) {
				return $b['role'] - $a['role'];
			}
			return strcasecmp( $a['name'], $b['name'] );
		}
	);

	wp_send_json_success( array( 'players' => $matched ) );
}
add_action( 'wp_ajax_uss_sport_load_team_roster', 'uss_sport_ajax_load_team_roster' );

/* ==========================================================================
   FILTRI LISTA ADMIN PER PARTITE (COMPETIZIONE, STAGIONE, STATO)
   ========================================================================== */

/**
 * Stampa i menu a tendina filtro sopra la lista delle Partite in WP Admin.
 *
 * @param string $post_type Post type della lista corrente.
 * @return void
 */
function uss_sport_match_admin_filters( $post_type ) {
	if ( 'uss_match' !== $post_type ) {
		return;
	}

	// Filtro Competizione
	$selected_comp = isset( $_GET['uss_competition'] ) ? sanitize_title( wp_unslash( $_GET['uss_competition'] ) ) : '';
	wp_dropdown_categories(
		array(
			'show_option_all' => 'Tutte le competizioni',
			'taxonomy'        => 'uss_competition',
			'name'            => 'uss_competition',
			'orderby'         => 'name',
			'selected'        => $selected_comp,
			'value_field'     => 'slug',
			'hierarchical'    => true,
			'hide_empty'      => false,
		)
	);

	// Filtro Stagione
	$selected_season = isset( $_GET['uss_season'] ) ? sanitize_title( wp_unslash( $_GET['uss_season'] ) ) : '';
	wp_dropdown_categories(
		array(
			'show_option_all' => 'Tutte le stagioni',
			'taxonomy'        => 'uss_season',
			'name'            => 'uss_season',
			'orderby'         => 'name',
			'order'           => 'DESC',
			'selected'        => $selected_season,
			'value_field'     => 'slug',
			'hide_empty'      => false,
		)
	);

	// Filtro Stato Partita
	$selected_status = isset( $_GET['uss_match_status_filter'] ) ? sanitize_key( wp_unslash( $_GET['uss_match_status_filter'] ) ) : '';
	$statuses        = uss_sport_get_match_statuses( false );
	echo '<select name="uss_match_status_filter">';
	echo '<option value="">Tutti gli stati</option>';
	foreach ( $statuses as $key => $label ) {
		printf(
			'<option value="%s"%s>%s</option>',
			esc_attr( $key ),
			selected( $selected_status, $key, false ),
			esc_html( $label )
		);
	}
	echo '</select>';
}
add_action( 'restrict_manage_posts', 'uss_sport_match_admin_filters' );

/**
 * Applica il filtro Stato Partita alla query della lista admin uss_match.
 *
 * @param WP_Query $query Query admin corrente.
 * @return void
 */
function uss_sport_match_apply_admin_filters( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}
	if ( 'uss_match' !== $query->get( 'post_type' ) ) {
		return;
	}

	if ( ! empty( $_GET['uss_match_status_filter'] ) ) {
		$st      = sanitize_key( wp_unslash( $_GET['uss_match_status_filter'] ) );
		$allowed = array_keys( uss_sport_get_match_statuses( false ) );
		if ( in_array( $st, $allowed, true ) ) {
			$meta_query   = (array) $query->get( 'meta_query' );
			$meta_query[] = array(
				'key'   => '_uss_status',
				'value' => $st,
			);
			$query->set( 'meta_query', $meta_query );
		}
	}
}
add_action( 'pre_get_posts', 'uss_sport_match_apply_admin_filters' );

/* ==========================================================================
   METABOX HUB TORNEO E MEDIA SU ARTICOLI NEWS (post)
   ========================================================================== */

/**
 * Registra il metabox leggero "Calcio Universale: Torneo e Media collegati" nell'editor degli articoli.
 *
 * @return void
 */
function uss_sport_register_post_hub_metabox() {
	add_meta_box(
		'uss-post-sport-hub-box',
		'Calcio Universale: Torneo e Media collegati',
		'uss_sport_render_post_sport_hub_metabox',
		'post',
		'normal',
		'default'
	);
}
add_action( 'add_meta_boxes_post', 'uss_sport_register_post_hub_metabox' );

/**
 * Renderizza il metabox Hub Torneo e Media per gli articoli News.
 *
 * @param WP_Post $post Articolo corrente.
 * @return void
 */
function uss_sport_render_post_sport_hub_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_post_hub', 'uss_sport_post_hub_nonce' );

	$saved = get_post_meta( $post->ID, '_uss_article_links', true );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	$links = wp_parse_args(
		$saved,
		array(
			'competition_id'         => 0,
			'gallery_id'             => 0,
			'youtube_url'            => '',
			'youtube_highlights_url' => '',
		)
	);

	$all_comps = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $all_comps ) ) {
		$all_comps = array();
	}

	$parents  = array();
	$children = array();
	foreach ( $all_comps as $c ) {
		if ( 0 === (int) $c->parent ) {
			$parents[] = $c;
		} else {
			$children[ (int) $c->parent ][] = $c;
		}
	}

	$galleries = post_type_exists( 'gallerie' ) ? get_posts(
		array(
			'post_type'      => 'gallerie',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	) : array();
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_article_competition_id">Competizione / Torneo collegato</label>
			<select id="uss_article_competition_id" name="uss_article_links[competition_id]">
				<option value="0">— Nessun torneo collegato —</option>
				<?php foreach ( $parents as $p ) : ?>
					<option value="<?php echo esc_attr( $p->term_id ); ?>" <?php selected( absint( $links['competition_id'] ), (int) $p->term_id ); ?>>
						<?php echo esc_html( $p->name ); ?>
					</option>
					<?php if ( ! empty( $children[ (int) $p->term_id ] ) ) : ?>
						<?php foreach ( $children[ (int) $p->term_id ] as $ch ) : ?>
							<option value="<?php echo esc_attr( $ch->term_id ); ?>" <?php selected( absint( $links['competition_id'] ), (int) $ch->term_id ); ?>>
								&nbsp;&nbsp;&mdash; <?php echo esc_html( $ch->name ); ?>
							</option>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
			<span class="description">Mostra la card del torneo con i link rapidi e funge da fallback automatico sulle partite della competizione prive di News diretta.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_article_gallery_id">Galleria Foto collegata</label>
			<select id="uss_article_gallery_id" name="uss_article_links[gallery_id]">
				<option value="0">— Nessuna galleria collegata —</option>
				<?php foreach ( $galleries as $gal ) : ?>
					<option value="<?php echo esc_attr( $gal->ID ); ?>" <?php selected( absint( $links['gallery_id'] ), (int) $gal->ID ); ?>>
						<?php echo esc_html( $gal->post_title ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field">
			<label for="uss_article_youtube_url">Livestream / Partita intera (YouTube URL)</label>
			<input type="url" id="uss_article_youtube_url" name="uss_article_links[youtube_url]" value="<?php echo esc_attr( $links['youtube_url'] ); ?>" placeholder="https://www.youtube.com/watch?v=...">
			<span class="description">Accetta video singoli, playlist YouTube (?list=...) o link al canale. Compatibile con Complianz GDPR.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_article_youtube_highlights_url">Highlights (YouTube URL)</label>
			<input type="url" id="uss_article_youtube_highlights_url" name="uss_article_links[youtube_highlights_url]" value="<?php echo esc_attr( $links['youtube_highlights_url'] ); ?>" placeholder="https://www.youtube.com/watch?v=...">
			<span class="description">Accetta video singoli, playlist YouTube (?list=...) o link al canale. Compatibile con Complianz GDPR.</span>
		</div>
	</div>
	<?php
}

/**
 * Sanitizza e salva il metabox Hub Torneo e Media sugli articoli News (post).
 *
 * @param int $post_id ID articolo corrente.
 * @return void
 */
function uss_sport_save_post_sport_hub_metabox( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['uss_sport_post_hub_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_post_hub_nonce'] ) ), 'uss_sport_save_post_hub' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$prev     = get_post_meta( $post_id, '_uss_article_links', true );
	$had_prev = is_array( $prev ) && (
		! empty( $prev['competition_id'] )
		|| ! empty( $prev['gallery_id'] )
		|| ! empty( $prev['youtube_url'] )
		|| ! empty( $prev['youtube_highlights_url'] )
	);

	$raw     = ( isset( $_POST['uss_article_links'] ) && is_array( $_POST['uss_article_links'] ) ) ? wp_unslash( $_POST['uss_article_links'] ) : array();
	$comp_id = isset( $raw['competition_id'] ) ? absint( $raw['competition_id'] ) : 0;
	if ( $comp_id > 0 ) {
		$comp_term = get_term( $comp_id, 'uss_competition' );
		if ( ! $comp_term || is_wp_error( $comp_term ) ) {
			$comp_id = 0;
		}
	}

	$gallery_id = isset( $raw['gallery_id'] ) ? absint( $raw['gallery_id'] ) : 0;
	if ( $gallery_id > 0 && 'gallerie' !== get_post_type( $gallery_id ) ) {
		$gallery_id = 0;
	}

	$youtube_url            = isset( $raw['youtube_url'] ) ? uss_sport_sanitize_youtube_url( (string) $raw['youtube_url'] ) : '';
	$youtube_highlights_url = isset( $raw['youtube_highlights_url'] ) ? uss_sport_sanitize_youtube_url( (string) $raw['youtube_highlights_url'] ) : '';

	$has_new = ( $comp_id > 0 || $gallery_id > 0 || '' !== $youtube_url || '' !== $youtube_highlights_url );

	if ( ! $has_new ) {
		delete_post_meta( $post_id, '_uss_article_links' );
		delete_post_meta( $post_id, '_uss_linked_competition_id' );
	} else {
		$clean = array(
			'competition_id'         => $comp_id,
			'gallery_id'             => $gallery_id,
			'youtube_url'            => $youtube_url,
			'youtube_highlights_url' => $youtube_highlights_url,
		);
		update_post_meta( $post_id, '_uss_article_links', $clean );
		if ( $comp_id > 0 ) {
			update_post_meta( $post_id, '_uss_linked_competition_id', $comp_id );
		} else {
			delete_post_meta( $post_id, '_uss_linked_competition_id' );
		}
	}

	if ( $had_prev || $has_new ) {
		uss_sport_bump_cache();
	}
}
add_action( 'save_post_post', 'uss_sport_save_post_sport_hub_metabox', 15 );

/* ==========================================================================
   METABOX COMPETIZIONE E NEWS COLLEGATE SU GALLERIE (gallerie)
   ========================================================================== */

/**
 * Registra il metabox leggero "Calcio Universale: Competizione e News collegate" nell'editor delle Gallerie.
 *
 * @return void
 */
function uss_sport_register_gallery_hub_metabox() {
	add_meta_box(
		'uss-gallery-sport-hub-box',
		'Calcio Universale: Competizione e News collegate',
		'uss_sport_render_gallery_sport_hub_metabox',
		'gallerie',
		'normal',
		'default'
	);
}
add_action( 'add_meta_boxes_gallerie', 'uss_sport_register_gallery_hub_metabox' );

/**
 * Renderizza il metabox Competizione e News collegate per le Gallerie.
 *
 * @param WP_Post $post Galleria corrente.
 * @return void
 */
function uss_sport_render_gallery_sport_hub_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_gallery_hub', 'uss_sport_gallery_hub_nonce' );

	$saved = get_post_meta( $post->ID, '_uss_gallery_links', true );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	$links = wp_parse_args(
		$saved,
		array(
			'competition_id' => 0,
			'news_id'        => 0,
		)
	);

	$all_comps = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $all_comps ) ) {
		$all_comps = array();
	}

	$parents  = array();
	$children = array();
	foreach ( $all_comps as $c ) {
		if ( 0 === (int) $c->parent ) {
			$parents[] = $c;
		} else {
			$children[ (int) $c->parent ][] = $c;
		}
	}

	$news_posts = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	);
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_gallery_competition_id">Competizione collegata (opzionale)</label>
			<select id="uss_gallery_competition_id" name="uss_gallery_links[competition_id]">
				<option value="0">— Nessuna competizione collegata —</option>
				<?php foreach ( $parents as $p ) : ?>
					<option value="<?php echo esc_attr( $p->term_id ); ?>" <?php selected( absint( $links['competition_id'] ), (int) $p->term_id ); ?>>
						<?php echo esc_html( $p->name ); ?>
					</option>
					<?php if ( ! empty( $children[ (int) $p->term_id ] ) ) : ?>
						<?php foreach ( $children[ (int) $p->term_id ] as $ch ) : ?>
							<option value="<?php echo esc_attr( $ch->term_id ); ?>" <?php selected( absint( $links['competition_id'] ), (int) $ch->term_id ); ?>>
								&nbsp;&nbsp;&mdash; <?php echo esc_html( $ch->name ); ?>
							</option>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
			<span class="description">Ideale per gallerie torneo o multi-partita: mostra la card Competizione collegata con link rapidi a Partite Giocate, Classifica e Marcatori.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_gallery_news_id">Articolo News collegato (opzionale)</label>
			<select id="uss_gallery_news_id" name="uss_gallery_links[news_id]">
				<option value="0">— Nessun articolo collegato —</option>
				<?php foreach ( $news_posts as $np ) : ?>
					<option value="<?php echo esc_attr( $np->ID ); ?>" <?php selected( absint( $links['news_id'] ), (int) $np->ID ); ?>>
						<?php echo esc_html( $np->post_title ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<span class="description">Mostra la card dell'articolo News collegato accanto alla Competizione o alla Partita collegata.</span>
		</div>
	</div>
	<?php
}

/**
 * Sanitizza e salva il metabox Competizione e News collegate sulle Gallerie (gallerie).
 *
 * @param int $post_id ID galleria corrente.
 * @return void
 */
function uss_sport_save_gallery_sport_hub_metabox( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['uss_sport_gallery_hub_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_gallery_hub_nonce'] ) ), 'uss_sport_save_gallery_hub' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$prev     = get_post_meta( $post_id, '_uss_gallery_links', true );
	$had_prev = is_array( $prev ) && ( ! empty( $prev['competition_id'] ) || ! empty( $prev['news_id'] ) );

	$raw     = ( isset( $_POST['uss_gallery_links'] ) && is_array( $_POST['uss_gallery_links'] ) ) ? wp_unslash( $_POST['uss_gallery_links'] ) : array();
	$comp_id = isset( $raw['competition_id'] ) ? absint( $raw['competition_id'] ) : 0;
	if ( $comp_id > 0 ) {
		$comp_term = get_term( $comp_id, 'uss_competition' );
		if ( ! $comp_term || is_wp_error( $comp_term ) ) {
			$comp_id = 0;
		}
	}

	$news_id = isset( $raw['news_id'] ) ? absint( $raw['news_id'] ) : 0;
	if ( $news_id > 0 && 'post' !== get_post_type( $news_id ) ) {
		$news_id = 0;
	}

	$has_new = ( $comp_id > 0 || $news_id > 0 );

	if ( ! $has_new ) {
		delete_post_meta( $post_id, '_uss_gallery_links' );
	} else {
		$clean = array(
			'competition_id' => $comp_id,
			'news_id'        => $news_id,
		);
		update_post_meta( $post_id, '_uss_gallery_links', $clean );
	}

	if ( $had_prev || $has_new ) {
		uss_sport_bump_cache();
	}
}
add_action( 'save_post_gallerie', 'uss_sport_save_gallery_sport_hub_metabox', 15 );
