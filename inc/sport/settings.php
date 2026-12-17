<?php
/**
 * Universal Sport Sovizzo - WP Admin Settings Page (Calcio Universale)
 *
 * Gestisce le impostazioni globali del modulo sportivo (coabitazione Homepage,
 * squadra principale, competizione/stagione di default, spareggi, immagine OG
 * e svuotamento manuale cache O(1)).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra il sottomenu "Impostazioni" sotto "Calcio Universale".
 *
 * @return void
 */
function uss_sport_register_settings_page() {
	add_submenu_page(
		'uss-sport',
		'Impostazioni Calcio Universale',
		'Impostazioni',
		'manage_options',
		'uss-sport-settings',
		'uss_sport_render_settings_page'
	);
}
add_action( 'admin_menu', 'uss_sport_register_settings_page', 30 );

/**
 * Registra l'opzione uss_sport_settings con callback di sanitizzazione dedicata.
 *
 * @return void
 */
function uss_sport_register_settings() {
	register_setting(
		'uss_sport_settings_group',
		'uss_sport_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'uss_sport_sanitize_settings',
			'default'           => uss_sport_get_default_settings(),
		)
	);
}
add_action( 'admin_init', 'uss_sport_register_settings' );

/**
 * Sanitizza tutti i campi delle impostazioni e invalida la cache O(1) al salvataggio.
 *
 * @param mixed $input Valori inviati dal form.
 * @return array
 */
function uss_sport_sanitize_settings( $input ) {
	$defaults = uss_sport_get_default_settings();
	if ( ! is_array( $input ) ) {
		return $defaults;
	}

	$clean = array();

	$clean['enable_home_widget'] = ! empty( $input['enable_home_widget'] ) ? 1 : 0;

	$team_id = isset( $input['primary_team_id'] ) ? absint( $input['primary_team_id'] ) : 0;
	if ( $team_id > 0 && 'uss_team' !== get_post_type( $team_id ) ) {
		$team_id = 0;
	}
	$clean['primary_team_id'] = $team_id;

	$comp_slug = isset( $input['default_competition'] ) ? sanitize_title( (string) $input['default_competition'] ) : 'auto';
	if ( '' === $comp_slug || 'auto' === $comp_slug ) {
		$clean['default_competition'] = 'auto';
	} else {
		$term                         = get_term_by( 'slug', $comp_slug, 'uss_competition' );
		$clean['default_competition'] = ( $term && ! is_wp_error( $term ) ) ? $term->slug : 'auto';
	}

	$season_slug = isset( $input['default_season'] ) ? sanitize_title( (string) $input['default_season'] ) : 'auto';
	if ( '' === $season_slug || 'auto' === $season_slug ) {
		$clean['default_season'] = 'auto';
	} else {
		$term                    = get_term_by( 'slug', $season_slug, 'uss_season' );
		$clean['default_season'] = ( $term && ! is_wp_error( $term ) ) ? $term->slug : 'auto';
	}

	$tiebreaker                   = isset( $input['default_tiebreaker'] ) ? sanitize_key( (string) $input['default_tiebreaker'] ) : 'h2h_gd_gf';
	$allowed_tiebreakers          = array_keys( uss_sport_get_tiebreaker_modes() );
	$clean['default_tiebreaker']  = in_array( $tiebreaker, $allowed_tiebreakers, true ) ? $tiebreaker : 'h2h_gd_gf';

	$og_id = isset( $input['default_og_image_id'] ) ? absint( $input['default_og_image_id'] ) : 0;
	if ( $og_id > 0 && ! wp_attachment_is_image( $og_id ) ) {
		$og_id = 0;
	}
	$clean['default_og_image_id'] = $og_id;

	uss_sport_bump_cache();

	return $clean;
}

/**
 * Carica la Media Library di WordPress solo sulla schermata Impostazioni Calcio Universale.
 *
 * @param string $hook_suffix Suffisso pagina admin corrente.
 * @return void
 */
function uss_sport_enqueue_settings_assets( $hook_suffix ) {
	if ( 'calcio-universale_page_uss-sport-settings' !== $hook_suffix ) {
		return;
	}
	wp_enqueue_media();
}
add_action( 'admin_enqueue_scripts', 'uss_sport_enqueue_settings_assets' );

/**
 * Azione admin_post per svuotare manualmente la cache O(1) del modulo sportivo.
 *
 * @return void
 */
function uss_sport_handle_flush_cache_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Permessi insufficienti.' );
	}

	check_admin_referer( 'uss_sport_flush_cache_action', 'uss_sport_flush_cache_nonce' );

	uss_sport_bump_cache();

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'          => 'uss-sport-settings',
				'cache_flushed' => '1',
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}
add_action( 'admin_post_uss_sport_flush_cache', 'uss_sport_handle_flush_cache_action' );

/**
 * Renderizza la schermata Impostazioni di Calcio Universale.
 *
 * @return void
 */
function uss_sport_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Permessi insufficienti.' );
	}

	$settings = uss_sport_get_settings();

	$teams = get_posts(
		array(
			'post_type'      => 'uss_team',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	$competitions = get_terms(
		array(
			'taxonomy'   => 'uss_competition',
			'hide_empty' => false,
			'parent'     => 0,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $competitions ) ) {
		$competitions = array();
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

	$tiebreakers      = uss_sport_get_tiebreaker_modes();
	$og_image_id      = absint( $settings['default_og_image_id'] );
	$og_image_preview = $og_image_id ? wp_get_attachment_image_url( $og_image_id, 'medium' ) : '';
	$sp_active        = uss_sport_is_sportspress_active();
	$match_slug       = uss_sport_get_match_rewrite_slug();
	$table_ok         = uss_sport_match_players_table_exists();
	$roster_rows      = uss_sport_count_published_match_players();
	$cache_ver        = uss_sport_get_cache_version();
	$redirects        = get_option( 'uss_sport_slug_redirects', array() );
	if ( ! is_array( $redirects ) ) {
		$redirects = array();
	}
	?>
	<div class="wrap">
		<h1>Impostazioni — Calcio Universale</h1>

		<?php if ( isset( $_GET['cache_flushed'] ) && '1' === $_GET['cache_flushed'] ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><strong>Cache sportiva svuotata</strong> (nuova versione O(1): <code><?php echo esc_html( $cache_ver ); ?></code>).</p>
			</div>
		<?php endif; ?>

		<?php settings_errors(); ?>

		<form method="post" action="options.php">
			<?php settings_fields( 'uss_sport_settings_group' ); ?>

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row">Coabitazione Homepage</th>
						<td>
							<label for="uss_sport_enable_home_widget">
								<input type="checkbox"
									   id="uss_sport_enable_home_widget"
									   name="uss_sport_settings[enable_home_widget]"
									   value="1"
									   <?php checked( (int) $settings['enable_home_widget'], 1 ); ?>>
								<strong>Attiva nuovo modulo in Homepage</strong>
							</label>
							<p class="description">
								Spento di default per garantire la coabitazione sicura con SportsPress fino al completamento della Fase 3.
								Finché resta spento, la Homepage continua a mostrare invariato il widget esistente.
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="uss_sport_primary_team_id">Squadra principale</label></th>
						<td>
							<select id="uss_sport_primary_team_id" name="uss_sport_settings[primary_team_id]">
								<option value="0">— Seleziona squadra —</option>
								<?php foreach ( $teams as $team ) : ?>
									<option value="<?php echo esc_attr( $team->ID ); ?>" <?php selected( (int) $settings['primary_team_id'], (int) $team->ID ); ?>>
										<?php echo esc_html( $team->post_title ); ?> (ID #<?php echo esc_html( $team->ID ); ?>)
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Sostituisce il vecchio ID squadra hardcoded (<code>377</code>) per widget Homepage, vista partite, marcatori ed evidenziazione classifica.</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="uss_sport_default_competition">Competizione predefinita</label></th>
						<td>
							<select id="uss_sport_default_competition" name="uss_sport_settings[default_competition]">
								<option value="auto" <?php selected( $settings['default_competition'], 'auto' ); ?>>Automatica (ultima competizione In corso)</option>
								<?php foreach ( $competitions as $comp ) : ?>
									<option value="<?php echo esc_attr( $comp->slug ); ?>" <?php selected( $settings['default_competition'], $comp->slug ); ?>>
										<?php echo esc_html( $comp->name ); ?> (<?php echo esc_html( $comp->slug ); ?>)
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Sostituisce <code>uss_get_default_comp()</code> hardcoded in <code>functions.php</code>.</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="uss_sport_default_season">Stagione predefinita</label></th>
						<td>
							<select id="uss_sport_default_season" name="uss_sport_settings[default_season]">
								<option value="auto" <?php selected( $settings['default_season'], 'auto' ); ?>>Automatica (stagione più recente)</option>
								<?php foreach ( $seasons as $season ) : ?>
									<option value="<?php echo esc_attr( $season->slug ); ?>" <?php selected( $settings['default_season'], $season->slug ); ?>>
										<?php echo esc_html( $season->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="uss_sport_default_tiebreaker">Criterio spareggio predefinito</label></th>
						<td>
							<select id="uss_sport_default_tiebreaker" name="uss_sport_settings[default_tiebreaker]">
								<?php foreach ( $tiebreakers as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['default_tiebreaker'], $key ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Applicato di default alle nuove competizioni (sempre sovrascrivibile per singola competizione).</p>
						</td>
					</tr>

					<tr>
						<th scope="row">Immagine Open Graph di default (WhatsApp / Social)</th>
						<td>
							<input type="hidden" id="uss_sport_default_og_image_id" name="uss_sport_settings[default_og_image_id]" value="<?php echo esc_attr( $og_image_id ); ?>">
							<div id="uss-sport-og-preview" style="margin-bottom:10px;">
								<?php if ( $og_image_preview ) : ?>
									<img src="<?php echo esc_url( $og_image_preview ); ?>" alt="Anteprima immagine Open Graph" style="max-width:260px;height:auto;border:1px solid #ddd;border-radius:4px;display:block;">
								<?php endif; ?>
							</div>
							<button type="button" class="button" id="uss-sport-og-select">Seleziona immagine dalla Libreria</button>
							<button type="button" class="button" id="uss-sport-og-remove" <?php echo $og_image_id ? '' : 'style="display:none;"'; ?>>Rimuovi</button>
							<p class="description">Usata come anteprima WhatsApp/Open Graph per le partite senza immagine in evidenza e senza galleria fotografica collegata.</p>
						</td>
					</tr>
				</tbody>
			</table>

			<?php submit_button( 'Salva impostazioni' ); ?>
		</form>

		<hr>

		<h2>Stato Coabitazione, Database e Cache O(1)</h2>
		<table class="widefat striped" style="max-width:800px;margin-bottom:16px;">
			<tbody>
				<tr>
					<th style="width:280px;">Stato plugin SportsPress</th>
					<td>
						<?php if ( $sp_active ) : ?>
							<strong style="color:#d63638;">Attivo (modalità coabitazione)</strong>
						<?php else : ?>
							<strong style="color:#00a32a;">Disattivato (modulo custom attivo su <code>/partita/</code>)</strong>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>URL base partite (<code>uss_match</code>)</th>
					<td><code>/<?php echo esc_html( $match_slug ); ?>/{slug}/</code></td>
				</tr>
				<tr>
					<th>Tabella <code><?php echo esc_html( uss_sport_get_match_players_table() ); ?></code></th>
					<td>
						<?php if ( $table_ok ) : ?>
							<strong style="color:#00a32a;">Installata</strong> (schema v<?php echo esc_html( get_option( 'uss_sport_db_version', USS_SPORT_DB_VERSION ) ); ?> — <?php echo esc_html( $roster_rows ); ?> righe su partite pubblicate)
						<?php else : ?>
							<strong style="color:#d63638;">Non trovata</strong>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>Versione cache O(1)</th>
					<td><code><?php echo esc_html( $cache_ver ); ?></code></td>
				</tr>
				<tr>
					<th>Redirect 301 slug storici registrati</th>
					<td>
						<?php if ( empty( $redirects ) ) : ?>
							Nessuno
						<?php else : ?>
							<ul style="margin:0;">
								<?php foreach ( $redirects as $old_s => $new_s ) : ?>
									<li><code>/partita/<?php echo esc_html( $old_s ); ?>/</code> &rarr; <code>/partita/<?php echo esc_html( $new_s ); ?>/</code> <?php echo $sp_active ? '<em>(si attiverà allo switch)</em>' : '<strong>(attivo)</strong>'; ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="uss_sport_flush_cache">
			<?php wp_nonce_field( 'uss_sport_flush_cache_action', 'uss_sport_flush_cache_nonce' ); ?>
			<?php submit_button( 'Svuota cache sportiva', 'secondary', 'submit', false ); ?>
		</form>
	</div>

	<script>
	jQuery(function($) {
		var frame;
		$('#uss-sport-og-select').on('click', function(e) {
			e.preventDefault();
			if (frame) {
				frame.open();
				return;
			}
			frame = wp.media({
				title: 'Seleziona Immagine Open Graph di default',
				button: { text: 'Usa questa immagine' },
				library: { type: 'image' },
				multiple: false
			});
			frame.on('select', function() {
				var attachment = frame.state().get('selection').first().toJSON();
				$('#uss_sport_default_og_image_id').val(attachment.id);
				var previewUrl = (attachment.sizes && attachment.sizes.medium) ? attachment.sizes.medium.url : attachment.url;
				$('#uss-sport-og-preview').html('<img src="' + previewUrl + '" alt="" style="max-width:260px;height:auto;border:1px solid #ddd;border-radius:4px;display:block;">');
				$('#uss-sport-og-remove').show();
			});
			frame.open();
		});
		$('#uss-sport-og-remove').on('click', function(e) {
			e.preventDefault();
			$('#uss_sport_default_og_image_id').val('0');
			$('#uss-sport-og-preview').empty();
			$(this).hide();
		});
	});
	</script>
	<?php
}
