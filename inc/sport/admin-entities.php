<?php
/**
 * Universal Sport Sovizzo - WP Admin CRUD per Competizioni, Squadre, Giocatori e Staff
 *
 * Gestisce i campi completi e la Modifica Rapida per Competizioni (incluso Editor
 * Classifica Manuale e Penalizzazioni/Rettifiche), Giocatori, Squadre e Staff Tecnico.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ==========================================================================
   1. COMPETIZIONI (uss_competition): CAMPI COMPLETI + CLASSIFICA MANUALE + QUICK EDIT
   ========================================================================== */

/**
 * Campi in creazione nuova Competizione (uss_competition).
 *
 * @return void
 */
function uss_sport_competition_add_fields() {
	$seasons     = get_terms( array( 'taxonomy' => 'uss_season', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'DESC' ) );
	$seasons     = is_wp_error( $seasons ) ? array() : $seasons;
	$statuses    = uss_sport_get_competition_statuses( false );
	$types       = uss_sport_get_competition_types();
	$modes       = uss_sport_get_standings_modes();
	$tiebreakers = uss_sport_get_tiebreaker_modes();
	$def_tb      = uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' );

	wp_nonce_field( 'uss_sport_save_competition_meta', 'uss_sport_comp_nonce' );
	?>
	<div class="form-field">
		<label for="comp_status">Stato Competizione</label>
		<select name="comp_status" id="comp_status">
			<?php foreach ( $statuses as $k => $lbl ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $lbl ); ?></option>
			<?php endforeach; ?>
		</select>
	</div>

	<div class="form-field">
		<label for="comp_hidden">
			<input type="checkbox" name="comp_hidden" id="comp_hidden" value="1">
			<strong>Nascondi dal selettore pubblico</strong>
		</label>
		<p>Utile per competizioni in preparazione o gironi tecnici non esposti come voci principali.</p>
	</div>

	<div class="form-field">
		<label for="comp_season_id">Stagione collegata</label>
		<select name="comp_season_id" id="comp_season_id">
			<option value="0">— Nessuna stagione —</option>
			<?php foreach ( $seasons as $s ) : ?>
				<option value="<?php echo esc_attr( $s->term_id ); ?>"><?php echo esc_html( $s->name ); ?></option>
			<?php endforeach; ?>
		</select>
	</div>

	<div class="form-field">
		<label for="comp_type">Tipologia competizione</label>
		<select name="comp_type" id="comp_type">
			<?php foreach ( $types as $k => $lbl ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $lbl ); ?></option>
			<?php endforeach; ?>
		</select>
	</div>

	<div class="form-field">
		<label for="comp_standings_mode">Modalità Classifica</label>
		<select name="comp_standings_mode" id="comp_standings_mode">
			<?php foreach ( $modes as $k => $lbl ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $lbl ); ?></option>
			<?php endforeach; ?>
		</select>
		<p>In modalità <strong>Manuale</strong> potrai compilare la tabella completa aprendo la modifica della competizione (o tramite Importatore JSON).</p>
	</div>

	<div class="form-field">
		<label for="comp_tiebreaker">Criterio di spareggio a parità di punti</label>
		<select name="comp_tiebreaker" id="comp_tiebreaker">
			<?php foreach ( $tiebreakers as $k => $lbl ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $def_tb, $k ); ?>><?php echo esc_html( $lbl ); ?></option>
			<?php endforeach; ?>
		</select>
	</div>

	<div class="form-field">
		<label for="comp_sort_order">Ordine visualizzazione</label>
		<input type="number" name="comp_sort_order" id="comp_sort_order" value="0" step="1">
		<p>Valori più bassi compaiono prima nel selettore competizioni (default 0).</p>
	</div>
	<?php
}
add_action( 'uss_competition_add_form_fields', 'uss_sport_competition_add_fields' );

/**
 * Campi in modifica Competizione esistente (inclusi Rettifiche e Editor Classifica Manuale).
 *
 * @param WP_Term $term Termine competizione corrente.
 * @return void
 */
function uss_sport_competition_edit_fields( $term ) {
	$status       = get_term_meta( $term->term_id, 'comp_status', true ) ?: 'in_corso';
	$hidden       = get_term_meta( $term->term_id, 'comp_hidden', true );
	$season_id    = absint( get_term_meta( $term->term_id, 'comp_season_id', true ) );
	$comp_type    = get_term_meta( $term->term_id, 'comp_type', true ) ?: 'campionato';
	$mode         = get_term_meta( $term->term_id, 'comp_standings_mode', true ) ?: 'auto';
	$tiebreaker   = get_term_meta( $term->term_id, 'comp_tiebreaker', true ) ?: uss_sport_get_option( 'default_tiebreaker', 'h2h_gd_gf' );
	$sort_order   = intval( get_term_meta( $term->term_id, 'comp_sort_order', true ) );
	$adjustments  = get_term_meta( $term->term_id, 'comp_adjustments', true );
	$manual_rows  = get_term_meta( $term->term_id, 'comp_manual_standings', true );

	if ( ! is_array( $adjustments ) ) {
		$adjustments = array();
	}
	if ( ! is_array( $manual_rows ) ) {
		$manual_rows = array();
	}

	$seasons     = get_terms( array( 'taxonomy' => 'uss_season', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'DESC' ) );
	$seasons     = is_wp_error( $seasons ) ? array() : $seasons;
	$statuses    = uss_sport_get_competition_statuses( false );
	$types       = uss_sport_get_competition_types();
	$modes       = uss_sport_get_standings_modes();
	$tiebreakers = uss_sport_get_tiebreaker_modes();

	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	wp_nonce_field( 'uss_sport_save_competition_meta', 'uss_sport_comp_nonce' );
	?>
	<tr class="form-field">
		<th scope="row"><label for="comp_status">Stato Competizione</label></th>
		<td>
			<select name="comp_status" id="comp_status">
				<?php foreach ( $statuses as $k => $lbl ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $status, $k ); ?>><?php echo esc_html( $lbl ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_hidden">Visibilità Pubblica</label></th>
		<td>
			<label>
				<input type="checkbox" name="comp_hidden" id="comp_hidden" value="1" <?php checked( (string) $hidden, '1' ); ?>>
				Nascondi questa competizione dal selettore pubblico
			</label>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_season_id">Stagione collegata</label></th>
		<td>
			<select name="comp_season_id" id="comp_season_id">
				<option value="0">— Nessuna stagione —</option>
				<?php foreach ( $seasons as $s ) : ?>
					<option value="<?php echo esc_attr( $s->term_id ); ?>" <?php selected( $season_id, (int) $s->term_id ); ?>>
						<?php echo esc_html( $s->name ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_type">Tipologia competizione</label></th>
		<td>
			<select name="comp_type" id="comp_type">
				<?php foreach ( $types as $k => $lbl ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $comp_type, $k ); ?>><?php echo esc_html( $lbl ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_standings_mode">Modalità Classifica</label></th>
		<td>
			<select name="comp_standings_mode" id="comp_standings_mode">
				<?php foreach ( $modes as $k => $lbl ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $mode, $k ); ?>><?php echo esc_html( $lbl ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description">Seleziona <strong>Manuale</strong> per i campionati in cui registri solo le partite di Universal Sport Sovizzo.</p>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_tiebreaker">Criterio spareggio</label></th>
		<td>
			<select name="comp_tiebreaker" id="comp_tiebreaker">
				<?php foreach ( $tiebreakers as $k => $lbl ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $tiebreaker, $k ); ?>><?php echo esc_html( $lbl ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row"><label for="comp_sort_order">Ordine visualizzazione</label></th>
		<td>
			<input type="number" name="comp_sort_order" id="comp_sort_order" value="<?php echo esc_attr( $sort_order ); ?>" step="1" class="small-text">
			<span class="description">Valori più bassi vengono mostrati prima nel selettore.</span>
		</td>
	</tr>

	<tr class="form-field">
		<th scope="row">Penalizzazioni / Rettifiche punti</th>
		<td>
			<table class="uss-comp-repeater-table">
				<thead>
					<tr>
						<th>Squadra</th>
						<th>Rettifica PT (es. -1)</th>
						<th>Nota (opzionale)</th>
						<th style="width:36px;"></th>
					</tr>
				</thead>
				<tbody id="uss-adj-tbody" data-next-index="<?php echo esc_attr( count( $adjustments ) ); ?>">
					<?php if ( empty( $adjustments ) ) : ?>
						<tr class="uss-empty-row">
							<td colspan="4"><em>Nessuna penalizzazione o rettifica impostata.</em></td>
						</tr>
					<?php else : ?>
						<?php
						$a_idx = 0;
						foreach ( $adjustments as $adj_team_id => $adj_data ) :
							$pts_adj  = isset( $adj_data['pts_adj'] ) ? intval( $adj_data['pts_adj'] ) : 0;
							$adj_note = isset( $adj_data['note'] ) ? (string) $adj_data['note'] : '';
							?>
							<tr>
								<td>
									<select name="comp_adjustments[<?php echo esc_attr( $a_idx ); ?>][team_id]">
										<option value="0">— Seleziona squadra —</option>
										<?php foreach ( $teams as $t ) : ?>
											<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( (int) $adj_team_id, (int) $t->ID ); ?>>
												<?php echo esc_html( $t->post_title ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</td>
								<td><input type="number" name="comp_adjustments[<?php echo esc_attr( $a_idx ); ?>][pts_adj]" value="<?php echo esc_attr( $pts_adj ); ?>" step="1"></td>
								<td><input type="text" name="comp_adjustments[<?php echo esc_attr( $a_idx ); ?>][note]" value="<?php echo esc_attr( $adj_note ); ?>" class="regular-text"></td>
								<td><button type="button" class="button uss-btn-remove-row" title="Rimuovi">&times;</button></td>
							</tr>
							<?php
							$a_idx++;
						endforeach;
						?>
					<?php endif; ?>
				</tbody>
			</table>
			<p style="margin-top:8px;">
				<button type="button" class="button" id="uss-add-adj-row">+ Aggiungi rettifica squadra</button>
			</p>
		</td>
	</tr>

	<tr class="form-field" id="uss-manual-standings-row" <?php echo ( 'manual' === $mode ) ? '' : 'style="display:none;"'; ?>>
		<th scope="row">Editor Classifica Manuale</th>
		<td>
			<p class="description">Compila le righe della classifica (usata quando la modalità è <strong>Manuale</strong>; aggiornabile anche tramite Importatore JSON).</p>
			<table class="uss-comp-repeater-table">
				<thead>
					<tr>
						<th>Squadra</th>
						<th>PG</th>
						<th>V</th>
						<th>N</th>
						<th>P</th>
						<th>GF</th>
						<th>GS</th>
						<th>DR</th>
						<th>PT</th>
						<th style="width:36px;"></th>
					</tr>
				</thead>
				<tbody id="uss-manual-standings-tbody" data-next-index="<?php echo esc_attr( count( $manual_rows ) ); ?>">
					<?php if ( empty( $manual_rows ) ) : ?>
						<tr class="uss-empty-row">
							<td colspan="10"><em>Nessuna squadra inserita nella classifica manuale.</em></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $manual_rows as $m_idx => $mr ) : ?>
							<?php
							$m_tid = isset( $mr['team_id'] ) ? absint( $mr['team_id'] ) : 0;
							$m_p   = isset( $mr['p'] ) ? intval( $mr['p'] ) : 0;
							$m_w   = isset( $mr['w'] ) ? intval( $mr['w'] ) : 0;
							$m_d   = isset( $mr['d'] ) ? intval( $mr['d'] ) : 0;
							$m_l   = isset( $mr['l'] ) ? intval( $mr['l'] ) : 0;
							$m_gf  = isset( $mr['gf'] ) ? intval( $mr['gf'] ) : 0;
							$m_gs  = isset( $mr['gs'] ) ? intval( $mr['gs'] ) : 0;
							$m_gd  = $m_gf - $m_gs;
							$m_pts = isset( $mr['pts'] ) ? intval( $mr['pts'] ) : 0;
							?>
							<tr class="uss-manual-row">
								<td>
									<select name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][team_id]">
										<option value="0">— Seleziona squadra —</option>
										<?php foreach ( $teams as $t ) : ?>
											<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( $m_tid, (int) $t->ID ); ?>>
												<?php echo esc_html( $t->post_title ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</td>
								<td><input type="number" class="m-p" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][p]" value="<?php echo esc_attr( $m_p ); ?>" min="0"></td>
								<td><input type="number" class="m-w" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][w]" value="<?php echo esc_attr( $m_w ); ?>" min="0"></td>
								<td><input type="number" class="m-d" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][d]" value="<?php echo esc_attr( $m_d ); ?>" min="0"></td>
								<td><input type="number" class="m-l" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][l]" value="<?php echo esc_attr( $m_l ); ?>" min="0"></td>
								<td><input type="number" class="m-gf" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][gf]" value="<?php echo esc_attr( $m_gf ); ?>" min="0"></td>
								<td><input type="number" class="m-gs" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][gs]" value="<?php echo esc_attr( $m_gs ); ?>" min="0"></td>
								<td class="m-gd"><?php echo esc_html( ( $m_gd > 0 ? '+' : '' ) . $m_gd ); ?></td>
								<td><input type="number" class="m-pts" name="comp_manual_standings[<?php echo esc_attr( $m_idx ); ?>][pts]" value="<?php echo esc_attr( $m_pts ); ?>"></td>
								<td><button type="button" class="button uss-btn-remove-row" title="Rimuovi">&times;</button></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<p class="uss-admin-inline-row" style="margin-top:8px;">
				<button type="button" class="button" id="uss-add-manual-row">+ Aggiungi squadra</button>
				<button type="button" class="button" id="uss-calc-manual-pts">Ricalcola PG e PT (3-1-0)</button>
			</p>
		</td>
	</tr>
	<?php
}
add_action( 'uss_competition_edit_form_fields', 'uss_sport_competition_edit_fields', 10, 1 );

/**
 * Salva i term meta di Competizione (gestendo in sicurezza sia Form completo sia Modifica Rapida).
 *
 * @param int $term_id ID del termine competizione.
 * @return void
 */
function uss_sport_save_competition_meta( $term_id ) {
	$tax = get_taxonomy( 'uss_competition' );
	if ( ! $tax || ! current_user_can( $tax->cap->edit_terms ) ) {
		return;
	}

	$action = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';
	if ( ! in_array( $action, array( 'add-tag', 'editedtag', 'inline-save-tax' ), true ) ) {
		return;
	}

	$is_quick_edit = ( 'inline-save-tax' === $action );

	// Nel form standard/aggiunta verifichiamo il nostro nonce; in Quick Edit WP ha già verificato taxinlineeditnonce.
	if ( ! $is_quick_edit ) {
		if ( ! isset( $_POST['uss_sport_comp_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_comp_nonce'] ) ), 'uss_sport_save_competition_meta' ) ) {
			return;
		}
	}

	// Campi comuni a Form completo e Modifica Rapida: Stato e Visibilità
	if ( isset( $_POST['comp_status'] ) ) {
		$status  = sanitize_key( wp_unslash( $_POST['comp_status'] ) );
		$allowed = array_keys( uss_sport_get_competition_statuses( false ) );
		if ( in_array( $status, $allowed, true ) ) {
			update_term_meta( $term_id, 'comp_status', $status );
		}
	}

	if ( isset( $_POST['comp_hidden'] ) && '1' === (string) wp_unslash( $_POST['comp_hidden'] ) ) {
		update_term_meta( $term_id, 'comp_hidden', '1' );
	} else {
		update_term_meta( $term_id, 'comp_hidden', '0' );
	}

	// Se siamo in Modifica Rapida, fermiamoci qui per non azzerare gli altri campi!
	if ( $is_quick_edit ) {
		uss_sport_bump_cache();
		return;
	}

	if ( isset( $_POST['comp_season_id'] ) ) {
		update_term_meta( $term_id, 'comp_season_id', absint( $_POST['comp_season_id'] ) );
	}

	if ( isset( $_POST['comp_type'] ) ) {
		$ctype         = sanitize_key( wp_unslash( $_POST['comp_type'] ) );
		$allowed_types = array_keys( uss_sport_get_competition_types() );
		if ( in_array( $ctype, $allowed_types, true ) ) {
			update_term_meta( $term_id, 'comp_type', $ctype );
		}
	}

	if ( isset( $_POST['comp_standings_mode'] ) ) {
		$mode          = sanitize_key( wp_unslash( $_POST['comp_standings_mode'] ) );
		$allowed_modes = array_keys( uss_sport_get_standings_modes() );
		if ( in_array( $mode, $allowed_modes, true ) ) {
			update_term_meta( $term_id, 'comp_standings_mode', $mode );
			update_term_meta( $term_id, 'comp_has_standings', ( 'none' !== $mode ) ? '1' : '0' );
		}
	}

	if ( isset( $_POST['comp_tiebreaker'] ) ) {
		$tb         = sanitize_key( wp_unslash( $_POST['comp_tiebreaker'] ) );
		$allowed_tb = array_keys( uss_sport_get_tiebreaker_modes() );
		if ( in_array( $tb, $allowed_tb, true ) ) {
			update_term_meta( $term_id, 'comp_tiebreaker', $tb );
		}
	}

	if ( isset( $_POST['comp_sort_order'] ) ) {
		update_term_meta( $term_id, 'comp_sort_order', intval( $_POST['comp_sort_order'] ) );
	}

	// Solo in modifica (editedtag) salviamo repeater Rettifiche e Classifica Manuale
	if ( 'editedtag' === $action ) {
		$clean_adj = array();
		if ( isset( $_POST['comp_adjustments'] ) && is_array( $_POST['comp_adjustments'] ) ) {
			$raw_adj = wp_unslash( $_POST['comp_adjustments'] );
			foreach ( $raw_adj as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$tid     = isset( $row['team_id'] ) ? absint( $row['team_id'] ) : 0;
				$pts_adj = isset( $row['pts_adj'] ) ? intval( $row['pts_adj'] ) : 0;
				$note    = isset( $row['note'] ) ? sanitize_text_field( (string) $row['note'] ) : '';
				if ( $tid > 0 && ( 0 !== $pts_adj || '' !== $note ) ) {
					$clean_adj[ $tid ] = array(
						'pts_adj' => $pts_adj,
						'note'    => $note,
					);
				}
			}
		}
		update_term_meta( $term_id, 'comp_adjustments', $clean_adj );

		$clean_manual = array();
		if ( isset( $_POST['comp_manual_standings'] ) && is_array( $_POST['comp_manual_standings'] ) ) {
			$raw_manual = wp_unslash( $_POST['comp_manual_standings'] );
			$seen_teams = array();
			foreach ( $raw_manual as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$tid = isset( $row['team_id'] ) ? absint( $row['team_id'] ) : 0;
				if ( ! $tid || isset( $seen_teams[ $tid ] ) ) {
					continue;
				}
				$seen_teams[ $tid ] = true;
				$clean_manual[]     = array(
					'team_id' => $tid,
					'p'       => isset( $row['p'] ) ? max( 0, intval( $row['p'] ) ) : 0,
					'w'       => isset( $row['w'] ) ? max( 0, intval( $row['w'] ) ) : 0,
					'd'       => isset( $row['d'] ) ? max( 0, intval( $row['d'] ) ) : 0,
					'l'       => isset( $row['l'] ) ? max( 0, intval( $row['l'] ) ) : 0,
					'gf'      => isset( $row['gf'] ) ? max( 0, intval( $row['gf'] ) ) : 0,
					'gs'      => isset( $row['gs'] ) ? max( 0, intval( $row['gs'] ) ) : 0,
					'pts'     => isset( $row['pts'] ) ? intval( $row['pts'] ) : 0,
				);
			}
		}
		update_term_meta( $term_id, 'comp_manual_standings', $clean_manual );
	}

	uss_sport_bump_cache();
}
add_action( 'created_uss_competition', 'uss_sport_save_competition_meta' );
add_action( 'edited_uss_competition', 'uss_sport_save_competition_meta' );

/**
 * Campi Modifica Rapida per Competizioni (Stato e Visibilità).
 *
 * @param string $column_name Nome colonna corrente.
 * @param string $screen      Schermata corrente.
 * @param string $taxonomy    Tassonomia corrente.
 * @return void
 */
function uss_sport_competition_quick_edit_box( $column_name, $screen, $taxonomy ) {
	if ( 'uss_competition' !== $taxonomy || 'comp_status' !== $column_name ) {
		return;
	}
	$statuses = uss_sport_get_competition_statuses( false );
	?>
	<fieldset class="inline-edit-col-right">
		<div class="inline-edit-col">
			<label class="inline-edit-group">
				<span class="title">Stato</span>
				<select name="comp_status" class="uss-qe-comp-status">
					<?php foreach ( $statuses as $k => $lbl ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $lbl ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="inline-edit-group" style="margin-top:8px;">
				<span class="title">Visibilità</span>
				<input type="checkbox" name="comp_hidden" class="uss-qe-comp-hidden" value="1">
				<span class="checkbox-title">Nascondi dal selettore pubblico</span>
			</label>
		</div>
	</fieldset>
	<?php
}
add_action( 'quick_edit_custom_box', 'uss_sport_competition_quick_edit_box', 10, 3 );

/* ==========================================================================
   2. GIOCATORI (uss_player): METABOX + FILTRI + MODIFICA RAPIDA
   ========================================================================== */

add_action(
	'add_meta_boxes_uss_player',
	function () {
		add_meta_box(
			'uss-player-profile-box',
			'Profilo Giocatore (Calcio Universale)',
			'uss_sport_render_player_metabox',
			'uss_player',
			'normal',
			'high'
		);
	}
);

/**
 * Renderizza il metabox Profilo Giocatore (Ruolo 1..5, Numero abituale, Squadra/e).
 *
 * @param WP_Post $post Post giocatore.
 * @return void
 */
function uss_sport_render_player_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_player', 'uss_sport_player_nonce' );

	$role           = absint( get_post_meta( $post->ID, '_uss_role', true ) );
	$default_number = (string) get_post_meta( $post->ID, '_uss_default_number', true );
	$team_ids       = get_post_meta( $post->ID, '_uss_team_ids', true );
	$team_ids       = is_array( $team_ids ) ? array_map( 'absint', $team_ids ) : array();

	$roles = uss_sport_get_roles( false );
	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_player_role">Ruolo ufficiale (1–5)</label>
			<select id="uss_player_role" name="uss_player_role">
				<option value="0">— Non assegnato —</option>
				<?php foreach ( $roles as $r_val => $r_lbl ) : ?>
					<option value="<?php echo esc_attr( $r_val ); ?>" <?php selected( $role, (int) $r_val ); ?>>
						<?php echo esc_html( $r_lbl ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<span class="description">Usato nella classifica Marcatori e come default quando carichi la rosa in una partita.</span>
		</div>

		<div class="uss-admin-field">
			<label for="uss_player_default_number">Numero di maglia abituale (opzionale)</label>
			<input type="text" id="uss_player_default_number" name="uss_player_default_number" value="<?php echo esc_attr( $default_number ); ?>" maxlength="10" placeholder="es. 51 (1ª cifra = ruolo, 2ª = atleta)">
			<span class="description">Sovrascrivibile partita per partita nella distinta.</span>
		</div>

		<div class="uss-admin-field uss-admin-field--full">
			<label>Squadra / Squadre di appartenenza</label>
			<div class="uss-checkbox-list">
				<?php if ( empty( $teams ) ) : ?>
					<em>Nessuna squadra disponibile. Crea prima almeno una squadra.</em>
				<?php else : ?>
					<?php foreach ( $teams as $t ) : ?>
						<label>
							<input type="checkbox" name="uss_player_team_ids[]" value="<?php echo esc_attr( $t->ID ); ?>" <?php checked( in_array( (int) $t->ID, $team_ids, true ) ); ?>>
							<span><?php echo esc_html( $t->post_title ); ?></span>
						</label>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Salva il Profilo Giocatore (supporta sia Form completo sia Modifica Rapida solo ruolo).
 *
 * @param int $post_id ID del post giocatore.
 * @return void
 */
function uss_sport_save_player_metabox( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// Caso Modifica Rapida (aggiorna solo _uss_role senza toccare squadre o numero)
	$action = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';
	if ( 'inline-save' === $action ) {
		if ( isset( $_POST['uss_qe_player_role'] ) ) {
			$qe_role = absint( $_POST['uss_qe_player_role'] );
			if ( $qe_role >= 0 && $qe_role <= 5 ) {
				update_post_meta( $post_id, '_uss_role', $qe_role );
				uss_sport_bump_cache();
			}
		}
		return;
	}

	if ( ! isset( $_POST['uss_sport_player_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_player_nonce'] ) ), 'uss_sport_save_player' ) ) {
		return;
	}

	$role = isset( $_POST['uss_player_role'] ) ? absint( $_POST['uss_player_role'] ) : 0;
	if ( $role > 5 ) {
		$role = 0;
	}
	update_post_meta( $post_id, '_uss_role', $role );

	$def_num = isset( $_POST['uss_player_default_number'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['uss_player_default_number'] ) ), 0, 10 ) : '';
	update_post_meta( $post_id, '_uss_default_number', $def_num );

	$team_ids = ( isset( $_POST['uss_player_team_ids'] ) && is_array( $_POST['uss_player_team_ids'] ) )
		? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['uss_player_team_ids'] ) ) ) ) )
		: array();
	update_post_meta( $post_id, '_uss_team_ids', $team_ids );

	uss_sport_bump_cache();
}
add_action( 'save_post_uss_player', 'uss_sport_save_player_metabox', 15 );

/**
 * Box Modifica Rapida per Ruolo del Giocatore.
 *
 * @param string $column_name Nome colonna.
 * @param string $post_type   Post type.
 * @return void
 */
function uss_sport_player_quick_edit_box( $column_name, $post_type ) {
	if ( 'uss_player' !== $post_type || 'uss_player_role' !== $column_name ) {
		return;
	}
	$roles = uss_sport_get_roles( false );
	?>
	<fieldset class="inline-edit-col-right">
		<div class="inline-edit-col">
			<label class="inline-edit-group">
				<span class="title">Ruolo</span>
				<select name="uss_qe_player_role" class="uss-qe-player-role">
					<option value="0">— Non assegnato —</option>
					<?php foreach ( $roles as $r_val => $r_lbl ) : ?>
						<option value="<?php echo esc_attr( $r_val ); ?>"><?php echo esc_html( $r_lbl ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
	</fieldset>
	<?php
}
add_action( 'quick_edit_custom_box', 'uss_sport_player_quick_edit_box', 10, 2 );

/**
 * Filtri lista admin per Giocatori (Ruolo 1..5 e Squadra) e Staff (Ruolo Staff e Squadra).
 *
 * @param string $post_type Post type corrente.
 * @return void
 */
function uss_sport_people_admin_filters( $post_type ) {
	if ( ! in_array( $post_type, array( 'uss_player', 'uss_staff' ), true ) ) {
		return;
	}

	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$selected_team = isset( $_GET['uss_filter_team'] ) ? absint( $_GET['uss_filter_team'] ) : 0;
	echo '<select name="uss_filter_team">';
	echo '<option value="0">Tutte le squadre</option>';
	foreach ( $teams as $t ) {
		printf( '<option value="%d"%s>%s</option>', (int) $t->ID, selected( $selected_team, (int) $t->ID, false ), esc_html( $t->post_title ) );
	}
	echo '</select>';

	if ( 'uss_player' === $post_type ) {
		$selected_role = isset( $_GET['uss_filter_role'] ) ? absint( $_GET['uss_filter_role'] ) : 0;
		$roles         = uss_sport_get_roles( false );
		echo '<select name="uss_filter_role">';
		echo '<option value="0">Tutti i ruoli</option>';
		foreach ( $roles as $r_val => $r_lbl ) {
			printf( '<option value="%d"%s>%s</option>', (int) $r_val, selected( $selected_role, (int) $r_val, false ), esc_html( $r_lbl ) );
		}
		echo '</select>';
	} elseif ( 'uss_staff' === $post_type ) {
		$selected_srole = isset( $_GET['uss_filter_staff_role'] ) ? sanitize_key( wp_unslash( $_GET['uss_filter_staff_role'] ) ) : '';
		$sroles         = uss_sport_get_staff_roles( false );
		echo '<select name="uss_filter_staff_role">';
		echo '<option value="">Tutti i ruoli staff</option>';
		foreach ( $sroles as $k => $lbl ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $selected_srole, $k, false ), esc_html( $lbl ) );
		}
		echo '</select>';
	}
}
add_action( 'restrict_manage_posts', 'uss_sport_people_admin_filters' );

/**
 * Applica i filtri Squadra e Ruolo alle liste admin Giocatori e Staff.
 *
 * @param WP_Query $query Query admin corrente.
 * @return void
 */
function uss_sport_people_apply_admin_filters( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}
	$pt = $query->get( 'post_type' );
	if ( ! in_array( $pt, array( 'uss_player', 'uss_staff' ), true ) ) {
		return;
	}

	$meta_query = (array) $query->get( 'meta_query' );
	$modified   = false;

	if ( ! empty( $_GET['uss_filter_team'] ) ) {
		$tid          = absint( $_GET['uss_filter_team'] );
		$meta_query[] = array(
			'key'     => '_uss_team_ids',
			'value'   => 'i:' . $tid . ';',
			'compare' => 'LIKE',
		);
		$modified     = true;
	}

	if ( 'uss_player' === $pt && ! empty( $_GET['uss_filter_role'] ) ) {
		$role = absint( $_GET['uss_filter_role'] );
		if ( $role >= 1 && $role <= 5 ) {
			$meta_query[] = array(
				'key'   => '_uss_role',
				'value' => $role,
			);
			$modified     = true;
		}
	}

	if ( 'uss_staff' === $pt && ! empty( $_GET['uss_filter_staff_role'] ) ) {
		$srole   = sanitize_key( wp_unslash( $_GET['uss_filter_staff_role'] ) );
		$allowed = array_keys( uss_sport_get_staff_roles( false ) );
		if ( in_array( $srole, $allowed, true ) ) {
			$meta_query[] = array(
				'key'   => '_uss_staff_role',
				'value' => $srole,
			);
			$modified     = true;
		}
	}

	if ( $modified ) {
		$query->set( 'meta_query', $meta_query );
	}
}
add_action( 'pre_get_posts', 'uss_sport_people_apply_admin_filters' );

/* ==========================================================================
   3. SQUADRE (uss_team): METABOX DETTAGLI + RIEPILOGO ROSA & STAFF
   ========================================================================== */

add_action(
	'add_meta_boxes_uss_team',
	function () {
		add_meta_box(
			'uss-team-details-box',
			'Dettagli Squadra',
			'uss_sport_render_team_metabox',
			'uss_team',
			'normal',
			'high'
		);
	}
);

/**
 * Renderizza il metabox Dettagli Squadra con riepilogo rosa giocatori e staff collegati.
 *
 * @param WP_Post $post Post squadra.
 * @return void
 */
function uss_sport_render_team_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_team', 'uss_sport_team_nonce' );

	$short_name = (string) get_post_meta( $post->ID, '_uss_team_short', true );
	$colors     = (string) get_post_meta( $post->ID, '_uss_team_colors', true );

	// Recupera giocatori e staff collegati a questa squadra (sola lettura informativa).
	$roster_players = array();
	$roster_staff   = array();
	if ( 'auto-draft' !== $post->post_status ) {
		$all_p = get_posts( array( 'post_type' => 'uss_player', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		foreach ( $all_p as $p ) {
			$tids = get_post_meta( $p->ID, '_uss_team_ids', true );
			if ( is_array( $tids ) && in_array( (int) $post->ID, array_map( 'absint', $tids ), true ) ) {
				$roster_players[] = $p;
			}
		}

		$all_s = get_posts( array( 'post_type' => 'uss_staff', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		foreach ( $all_s as $s ) {
			$tids = get_post_meta( $s->ID, '_uss_team_ids', true );
			if ( is_array( $tids ) && in_array( (int) $post->ID, array_map( 'absint', $tids ), true ) ) {
				$roster_staff[] = $s;
			}
		}
	}
	$roles = uss_sport_get_roles( false );
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_team_short">Sigla breve (opzionale)</label>
			<input type="text" id="uss_team_short" name="uss_team_short" value="<?php echo esc_attr( $short_name ); ?>" maxlength="12" placeholder="es. USS">
		</div>

		<div class="uss-admin-field">
			<label for="uss_team_colors">Colori maglia (opzionale)</label>
			<input type="text" id="uss_team_colors" name="uss_team_colors" value="<?php echo esc_attr( $colors ); ?>" placeholder="es. Blu / Arancione (Regola 10: grigio riservato a portiere e arbitri)">
		</div>
	</div>

	<p class="description" style="margin-top:10px;">Il <strong>logo della squadra</strong> si gestisce tramite il box <em>Immagine in evidenza</em> nella colonna laterale.</p>

	<?php if ( 'auto-draft' !== $post->post_status ) : ?>
		<hr style="margin:16px 0;">
		<div class="uss-admin-grid">
			<div>
				<h4 style="margin:0 0 6px;">Giocatori assegnati (<?php echo esc_html( count( $roster_players ) ); ?>)</h4>
				<?php if ( empty( $roster_players ) ) : ?>
					<p><em>Nessun giocatore assegnato.</em></p>
				<?php else : ?>
					<ul style="margin:0;padding-left:18px;max-height:220px;overflow-y:auto;">
						<?php foreach ( $roster_players as $pl ) : ?>
							<?php
							$r     = absint( get_post_meta( $pl->ID, '_uss_role', true ) );
							$r_txt = isset( $roles[ $r ] ) ? ' — ' . $roles[ $r ] : '';
							?>
							<li>
								<a href="<?php echo esc_url( get_edit_post_link( $pl->ID ) ); ?>"><?php echo esc_html( $pl->post_title ); ?></a><?php echo esc_html( $r_txt ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<div>
				<h4 style="margin:0 0 6px;">Staff Tecnico assegnato (<?php echo esc_html( count( $roster_staff ) ); ?>)</h4>
				<?php if ( empty( $roster_staff ) ) : ?>
					<p><em>Nessun membro staff assegnato.</em></p>
				<?php else : ?>
					<ul style="margin:0;padding-left:18px;">
						<?php foreach ( $roster_staff as $st ) : ?>
							<li><a href="<?php echo esc_url( get_edit_post_link( $st->ID ) ); ?>"><?php echo esc_html( $st->post_title ); ?></a></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
	<?php
}

/**
 * Salva i dettagli squadra.
 *
 * @param int $post_id ID del post squadra.
 * @return void
 */
function uss_sport_save_team_metabox( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['uss_sport_team_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_team_nonce'] ) ), 'uss_sport_save_team' ) ) {
		return;
	}

	$short  = isset( $_POST['uss_team_short'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['uss_team_short'] ) ), 0, 12 ) : '';
	$colors = isset( $_POST['uss_team_colors'] ) ? sanitize_text_field( wp_unslash( $_POST['uss_team_colors'] ) ) : '';

	update_post_meta( $post_id, '_uss_team_short', $short );
	update_post_meta( $post_id, '_uss_team_colors', $colors );

	uss_sport_bump_cache();
}
add_action( 'save_post_uss_team', 'uss_sport_save_team_metabox', 15 );

/* ==========================================================================
   4. STAFF TECNICO (uss_staff): METABOX PROFILO STAFF
   ========================================================================== */

add_action(
	'add_meta_boxes_uss_staff',
	function () {
		add_meta_box(
			'uss-staff-profile-box',
			'Profilo Staff Tecnico',
			'uss_sport_render_staff_metabox',
			'uss_staff',
			'normal',
			'high'
		);
	}
);

/**
 * Renderizza il metabox Profilo Staff Tecnico.
 *
 * @param WP_Post $post Post staff.
 * @return void
 */
function uss_sport_render_staff_metabox( $post ) {
	wp_nonce_field( 'uss_sport_save_staff', 'uss_sport_staff_nonce' );

	$staff_role = (string) get_post_meta( $post->ID, '_uss_staff_role', true );
	if ( '' === $staff_role ) {
		$staff_role = 'allenatore';
	}
	$team_ids = get_post_meta( $post->ID, '_uss_team_ids', true );
	$team_ids = is_array( $team_ids ) ? array_map( 'absint', $team_ids ) : array();

	$roles = uss_sport_get_staff_roles( false );
	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);
	?>
	<div class="uss-admin-grid">
		<div class="uss-admin-field">
			<label for="uss_staff_role">Ruolo Staff</label>
			<select id="uss_staff_role" name="uss_staff_role">
				<?php foreach ( $roles as $k => $lbl ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $staff_role, $k ); ?>>
						<?php echo esc_html( $lbl ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="uss-admin-field uss-admin-field--full">
			<label>Squadra / Squadre di appartenenza</label>
			<div class="uss-checkbox-list">
				<?php if ( empty( $teams ) ) : ?>
					<em>Nessuna squadra disponibile.</em>
				<?php else : ?>
					<?php foreach ( $teams as $t ) : ?>
						<label>
							<input type="checkbox" name="uss_staff_team_ids[]" value="<?php echo esc_attr( $t->ID ); ?>" <?php checked( in_array( (int) $t->ID, $team_ids, true ) ); ?>>
							<span><?php echo esc_html( $t->post_title ); ?></span>
						</label>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Salva il Profilo Staff Tecnico.
 *
 * @param int $post_id ID del post staff.
 * @return void
 */
function uss_sport_save_staff_metabox( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['uss_sport_staff_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uss_sport_staff_nonce'] ) ), 'uss_sport_save_staff' ) ) {
		return;
	}

	$role    = isset( $_POST['uss_staff_role'] ) ? sanitize_key( wp_unslash( $_POST['uss_staff_role'] ) ) : 'allenatore';
	$allowed = array_keys( uss_sport_get_staff_roles( false ) );
	if ( ! in_array( $role, $allowed, true ) ) {
		$role = 'allenatore';
	}
	update_post_meta( $post_id, '_uss_staff_role', $role );

	$team_ids = ( isset( $_POST['uss_staff_team_ids'] ) && is_array( $_POST['uss_staff_team_ids'] ) )
		? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['uss_staff_team_ids'] ) ) ) ) )
		: array();
	update_post_meta( $post_id, '_uss_team_ids', $team_ids );

	uss_sport_bump_cache();
}
add_action( 'save_post_uss_staff', 'uss_sport_save_staff_metabox', 15 );
