<?php
/**
 * Template Singola Partita — Match Center (uss_match)
 */
get_header();
?>

<main id="contenuto-principale" class="container page-content single-news-main uss-single-match">
	<?php
	if ( have_posts() ) :
		while ( have_posts() ) :
			the_post();

			$match_id = get_the_ID();
			$is_en    = function_exists( 'uss_sport_is_english' ) && uss_sport_is_english();

			// 1. Squadre e loghi
			$home_id   = absint( get_post_meta( $match_id, '_uss_home_team_id', true ) );
			$away_id   = absint( get_post_meta( $match_id, '_uss_away_team_id', true ) );
			$home_name = $home_id ? get_the_title( $home_id ) : '';
			$away_name = $away_id ? get_the_title( $away_id ) : '';
			$home_logo = $home_id ? get_the_post_thumbnail( $home_id, 'medium', array( 'alt' => $home_name, 'decoding' => 'async' ) ) : '';
			$away_logo = $away_id ? get_the_post_thumbnail( $away_id, 'medium', array( 'alt' => $away_name, 'decoding' => 'async' ) ) : '';

			// 2. Stato, data/ora, punteggio e parziali
			$status      = (string) get_post_meta( $match_id, '_uss_status', true ) ?: 'scheduled';
			$home_score  = (string) get_post_meta( $match_id, '_uss_home_score', true );
			$away_score  = (string) get_post_meta( $match_id, '_uss_away_score', true );
			$is_played   = in_array( $status, array( 'played', 'forfeit' ), true ) && '' !== $home_score && '' !== $away_score;
			$is_past_tab = in_array( $status, array( 'played', 'forfeit', 'cancelled' ), true );

			$dt_raw     = (string) get_post_meta( $match_id, '_uss_match_date', true ) ?: get_post_field( 'post_date', $match_id );
			$ts         = strtotime( $dt_raw );
			$match_date = $ts ? date_i18n( $is_en ? 'j F Y' : 'j F Y', $ts ) : '';
			$match_time = $ts ? date_i18n( 'H:i', $ts ) : '';

			$round_label = trim( (string) get_post_meta( $match_id, '_uss_round_label', true ) );
			$match_notes = trim( (string) get_post_meta( $match_id, '_uss_notes', true ) );

			$periods = get_post_meta( $match_id, '_uss_periods', true );
			$periods = is_array( $periods ) ? $periods : array();

			$decided_by  = isset( $periods['decided_by'] ) ? (string) $periods['decided_by'] : 'regular';
			$status_note = isset( $periods['status_note'] ) ? trim( (string) $periods['status_note'] ) : '';
			$og_home     = isset( $periods['own_goals_home'] ) ? intval( $periods['own_goals_home'] ) : 0;
			$og_away     = isset( $periods['own_goals_away'] ) ? intval( $periods['own_goals_away'] ) : 0;

			// Costruzione dinamica colonne parziali (1°T..4°T + TS/Rig. solo se disputati)
			$period_cols = array(
				'q1' => '1° T',
				'q2' => '2° T',
				'q3' => '3° T',
				'q4' => '4° T',
			);
			$has_periods = false;
			foreach ( $period_cols as $pk => $plbl ) {
				if ( '' !== (string) ( $periods[ $pk . '_home' ] ?? '' ) || '' !== (string) ( $periods[ $pk . '_away' ] ?? '' ) ) {
					$has_periods = true;
					break;
				}
			}
			if ( '' !== (string) ( $periods['ot1_home'] ?? '' ) || '' !== (string) ( $periods['ot1_away'] ?? '' ) ) {
				$period_cols['ot1'] = $is_en ? 'OT 1' : '1° TS';
				$has_periods        = true;
			}
			if ( '' !== (string) ( $periods['ot2_home'] ?? '' ) || '' !== (string) ( $periods['ot2_away'] ?? '' ) ) {
				$period_cols['ot2'] = $is_en ? 'OT 2' : '2° TS';
				$has_periods        = true;
			}
			if ( '' !== (string) ( $periods['pens_home'] ?? '' ) || '' !== (string) ( $periods['pens_away'] ?? '' ) ) {
				$period_cols['pens'] = $is_en ? 'Pens' : 'Rig.';
				$has_periods         = true;
			}

			// 3. Competizione, Stagione, Luogo
			$comps            = wp_get_object_terms( $match_id, 'uss_competition' );
			$parent_comp_slug = '';
			$comp_display     = '';
			$match_comp_ids   = array();
			if ( ! is_wp_error( $comps ) && ! empty( $comps ) ) {
				$parent_term = null;
				$child_term  = null;
				foreach ( $comps as $ct ) {
					if ( 0 === (int) $ct->parent ) {
						$parent_term = $ct;
					} else {
						$child_term = $ct;
					}
				}
				if ( $parent_term && $child_term ) {
					$parent_comp_slug = $parent_term->slug;
					$comp_display     = $parent_term->name . ' — ' . $child_term->name;
					$match_comp_ids   = array( (int) $child_term->term_id, (int) $parent_term->term_id );
				} elseif ( $parent_term ) {
					$parent_comp_slug = $parent_term->slug;
					$comp_display     = $parent_term->name;
					$match_comp_ids   = array( (int) $parent_term->term_id );
				} elseif ( $child_term ) {
					$p_obj            = get_term( (int) $child_term->parent, 'uss_competition' );
					$parent_comp_slug = ( $p_obj && ! is_wp_error( $p_obj ) ) ? $p_obj->slug : $child_term->slug;
					$comp_display     = $child_term->name;
					$match_comp_ids   = array( (int) $child_term->term_id );
					if ( $p_obj && ! is_wp_error( $p_obj ) ) {
						$match_comp_ids[] = (int) $p_obj->term_id;
					}
				}
			}

			$seasons     = wp_get_object_terms( $match_id, 'uss_season' );
			$season_name = ( ! is_wp_error( $seasons ) && ! empty( $seasons ) ) ? $seasons[0]->name : '';

			$venues       = wp_get_object_terms( $match_id, 'uss_venue' );
			$venue_name   = '';
			$venue_addr   = '';
			$venue_lat    = '';
			$venue_lng    = '';
			$venue_iframe = '';
			$venue_notes  = '';
			$maps_dir_url = '';
			if ( ! is_wp_error( $venues ) && ! empty( $venues ) ) {
				$vt           = $venues[0];
				$venue_name   = $vt->name;
				$venue_addr   = (string) get_term_meta( $vt->term_id, 'venue_address', true );
				$venue_lat    = (string) get_term_meta( $vt->term_id, 'venue_lat', true );
				$venue_lng    = (string) get_term_meta( $vt->term_id, 'venue_lng', true );
				$venue_iframe = (string) get_term_meta( $vt->term_id, 'venue_map_iframe', true );
				$venue_notes  = (string) get_term_meta( $vt->term_id, 'venue_notes', true );

				if ( '' !== $venue_lat && '' !== $venue_lng ) {
					$maps_dir_url = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $venue_lat . ',' . $venue_lng );
				} elseif ( '' !== $venue_addr ) {
					$maps_dir_url = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $venue_addr );
				}
			}

			// URL di ritorno dinamico verso il Page Template corretto
			$default_comp = uss_sport_get_default_competition_slug();
			$back_args    = array();
			if ( '' !== $parent_comp_slug && $parent_comp_slug !== $default_comp ) {
				$back_args['comp'] = $parent_comp_slug;
			}
			$back_url = uss_sport_get_view_url( $is_past_tab ? 'results' : 'fixtures', $back_args );

			// 4. Distinte e Staff
			$home_roster = $home_id ? uss_sport_get_match_players( $match_id, $home_id, false ) : array();
			$away_roster = $away_id ? uss_sport_get_match_players( $match_id, $away_id, false ) : array();
			$staff_home  = get_post_meta( $match_id, '_uss_staff_home', true );
			$staff_away  = get_post_meta( $match_id, '_uss_staff_away', true );
			$staff_home  = is_array( $staff_home ) ? array_values( array_filter( array_map( 'absint', $staff_home ) ) ) : array();
			$staff_away  = is_array( $staff_away ) ? array_values( array_filter( array_map( 'absint', $staff_away ) ) ) : array();

			$has_home_col = ( ! empty( $home_roster ) || ! empty( $staff_home ) );
			$has_away_col = ( ! empty( $away_roster ) || ! empty( $staff_away ) );
			$roster_cols  = ( $has_home_col ? 1 : 0 ) + ( $has_away_col ? 1 : 0 );

			// 5. Collegamenti Sito
			$links                  = get_post_meta( $match_id, '_uss_links', true );
			$links                  = is_array( $links ) ? $links : array();
			$news_id                = isset( $links['news_id'] ) ? absint( $links['news_id'] ) : 0;
			$gallery_id             = isset( $links['gallery_id'] ) ? absint( $links['gallery_id'] ) : 0;
			$tec_event_id           = isset( $links['tec_event_id'] ) ? absint( $links['tec_event_id'] ) : 0;
			$youtube_url            = isset( $links['youtube_url'] ) ? trim( (string) $links['youtube_url'] ) : '';
			$youtube_highlights_url = isset( $links['youtube_highlights_url'] ) ? trim( (string) $links['youtube_highlights_url'] ) : '';

			if ( $news_id && 'publish' !== get_post_status( $news_id ) ) {
				$news_id = 0;
			}
			// Fallback intelligente: se la partita non ha una News diretta, usa l'articolo collegato al torneo/girone.
			if ( 0 === $news_id && ! empty( $match_comp_ids ) && function_exists( 'uss_sport_get_competition_news_id' ) ) {
				$news_id = uss_sport_get_competition_news_id( $match_comp_ids );
			}
			if ( $gallery_id && 'publish' !== get_post_status( $gallery_id ) ) {
				$gallery_id = 0;
			}
			if ( $tec_event_id && 'publish' !== get_post_status( $tec_event_id ) ) {
				$tec_event_id = 0;
			}
			$has_links_section = ( $news_id > 0 || $gallery_id > 0 || $tec_event_id > 0 || '' !== $youtube_url || '' !== $youtube_highlights_url );

			// Sottotitolo extra per d.t.s. / d.c.r.
			$score_sub = '';
			if ( 'played' === $status ) {
				if ( 'ot' === $decided_by ) {
					$score_sub = $is_en ? 'After extra time (AET)' : 'Dopo i tempi supplementari (d.t.s.)';
				} elseif ( 'pens' === $decided_by && '' !== (string) ( $periods['pens_home'] ?? '' ) && '' !== (string) ( $periods['pens_away'] ?? '' ) ) {
					$score_sub = sprintf(
						$is_en ? '%d–%d on penalties' : '%d–%d ai calci di rigore (d.c.r.)',
						intval( $periods['pens_home'] ),
						intval( $periods['pens_away'] )
					);
				}
			}
			?>

			<!-- TESTATA -->
			<header class="page-header">
				<h1 class="page-title"><?php the_title(); ?></h1>
				<?php if ( '' !== $comp_display || '' !== $round_label ) : ?>
					<p class="uss-match-kicker">
						<?php
						$kicker_parts = array_filter( array( $comp_display, $round_label ) );
						echo esc_html( implode( ' • ', $kicker_parts ) );
						?>
					</p>
				<?php endif; ?>
				<div class="title-underline"></div>

				<a href="<?php echo esc_url( $back_url ); ?>" class="back-link-match">
					<i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
					<?php
					if ( $is_past_tab ) {
						echo esc_html( $is_en ? 'Back to results' : 'Torna alle partite giocate' );
					} else {
						echo esc_html( $is_en ? 'Back to fixtures' : 'Torna alle prossime partite' );
					}
					?>
				</a>
			</header>

			<!-- EVENTUALE BANNER STATO SPECIALE -->
			<?php if ( in_array( $status, array( 'postponed', 'cancelled', 'forfeit' ), true ) ) : ?>
				<div class="uss-match-banner uss-match-banner--<?php echo esc_attr( $status ); ?>" role="status">
					<div class="uss-match-banner-title">
						<?php if ( 'postponed' === $status ) : ?>
							<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
							<span><?php echo esc_html( $is_en ? 'Match postponed' : 'Partita rimandata' ); ?></span>
						<?php elseif ( 'cancelled' === $status ) : ?>
							<i class="fa-solid fa-ban" aria-hidden="true"></i>
							<span><?php echo esc_html( $is_en ? 'Match cancelled' : 'Partita annullata' ); ?></span>
						<?php elseif ( 'forfeit' === $status ) : ?>
							<i class="fa-solid fa-gavel" aria-hidden="true"></i>
							<span><?php echo esc_html( $is_en ? 'Result awarded by forfeit' : 'Risultato assegnato a tavolino' ); ?></span>
						<?php endif; ?>
					</div>
					<?php if ( '' !== $status_note ) : ?>
						<p class="uss-match-banner-note"><?php echo esc_html( $status_note ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<!-- SCOREBOARD HERO -->
			<section class="uss-match-hero" aria-label="<?php echo esc_attr( $is_en ? 'Match scoreboard' : 'Tabellone risultato' ); ?>">
				<div class="uss-match-logos">
					<div class="uss-match-team-side uss-match-team-side--home">
						<strong class="uss-match-team-name"><?php echo esc_html( $home_name ); ?></strong>
						<?php echo $home_logo; ?>
					</div>

					<div class="uss-match-center-wrap">
						<?php if ( $is_played ) : ?>
							<span class="uss-dynamic-center is-score"><?php echo esc_html( $home_score . ' - ' . $away_score ); ?></span>
						<?php elseif ( 'cancelled' === $status ) : ?>
							<span class="uss-dynamic-center is-time">—</span>
						<?php else : ?>
							<span class="uss-dynamic-center is-time<?php echo 'postponed' === $status ? ' is-postponed' : ''; ?>"><?php echo esc_html( $match_time ); ?></span>
						<?php endif; ?>
						<?php if ( '' !== $score_sub ) : ?>
							<span class="uss-score-sub"><?php echo esc_html( $score_sub ); ?></span>
						<?php endif; ?>
					</div>

					<div class="uss-match-team-side uss-match-team-side--away">
						<?php echo $away_logo; ?>
						<strong class="uss-match-team-name"><?php echo esc_html( $away_name ); ?></strong>
					</div>
				</div>

				<?php if ( in_array( $status, array( 'scheduled', 'postponed' ), true ) && function_exists( 'uss_sport_get_match_ics_url' ) ) : ?>
					<div class="uss-match-ics-wrap">
						<a href="<?php echo esc_url( uss_sport_get_match_ics_url( $match_id ) ); ?>" class="uss-calendar-btn">
							<i class="fa-regular fa-calendar-plus" aria-hidden="true"></i>
							<?php echo esc_html( $is_en ? 'Add match to calendar (.ics)' : 'Aggiungi partita al calendario' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</section>

			<!-- TABELLINO FORMAZIONI E STAFF TECNICO -->
			<?php if ( $roster_cols > 0 ) : ?>
				<?php
				$staff_roles_map = uss_sport_get_staff_roles( $is_en );
				$grid_mod        = ( 2 === $roster_cols ) ? 'uss-rosters-grid--two' : 'uss-rosters-grid--single';

				$roster_sides = array();
				if ( $has_home_col ) {
					$roster_sides[] = array(
						'team_name' => $home_name,
						'rows'      => $home_roster,
						'staff_ids' => $staff_home,
						'own_goals' => $og_home,
					);
				}
				if ( $has_away_col ) {
					$roster_sides[] = array(
						'team_name' => $away_name,
						'rows'      => $away_roster,
						'staff_ids' => $staff_away,
						'own_goals' => $og_away,
					);
				}
				?>
				<section class="uss-match-rosters <?php echo esc_attr( $grid_mod ); ?>" aria-label="<?php echo esc_attr( $is_en ? 'Lineups and technical staff' : 'Formazioni e staff tecnico' ); ?>">
					<?php foreach ( $roster_sides as $rs ) : ?>
						<div class="uss-roster-col">
							<h2 class="uss-roster-team-caption"><?php echo esc_html( $rs['team_name'] ); ?></h2>

							<?php if ( ! empty( $rs['staff_ids'] ) ) : ?>
								<div class="uss-staff-card">
									<div class="uss-staff-card-title"><?php echo esc_html( $is_en ? 'Technical Staff' : 'Staff Tecnico' ); ?></div>
									<p class="uss-staff-list">
										<?php
										foreach ( $rs['staff_ids'] as $sid ) :
											$s_name = get_the_title( $sid );
											if ( ! $s_name ) {
												continue;
											}
											$s_role_key = (string) get_post_meta( $sid, '_uss_staff_role', true );
											$s_role_lbl = isset( $staff_roles_map[ $s_role_key ] ) ? $staff_roles_map[ $s_role_key ] : ( $is_en ? 'Staff' : 'Staff' );
											?>
											<span class="uss-staff-line">
												<span class="uss-staff-role"><?php echo esc_html( $s_role_lbl ); ?>:</span>
												<span class="uss-no-link-name"><?php echo esc_html( $s_name ); ?></span>
											</span>
										<?php endforeach; ?>
									</p>
								</div>
							<?php endif; ?>

							<?php if ( ! empty( $rs['rows'] ) ) : ?>
								<div class="uss-roster-table-card">
									<table class="uss-roster-public-table">
										<thead class="sr-only">
											<tr>
												<th>#</th>
												<th><?php echo esc_html( $is_en ? 'Player' : 'Giocatore' ); ?></th>
												<th><?php echo esc_html( $is_en ? 'Goals' : 'Gol' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $rs['rows'] as $i => $row ) : ?>
												<?php
												$num_txt = '' !== trim( (string) $row['jersey_number'] ) ? trim( (string) $row['jersey_number'] ) : '-';
												$p_name  = (string) $row['player_name'];
												$goals   = intval( $row['goals'] );
												$is_cap  = ! empty( $row['is_captain'] );
												$is_vcap = ! empty( $row['is_vice_captain'] );

												if ( $is_en ) {
													$aria = 'Number ' . $num_txt . ', ' . $p_name . '. ';
													if ( $goals > 0 ) {
														$aria .= ( 1 === $goals ) ? 'Has scored 1 goal.' : sprintf( 'Has scored %d goals.', $goals );
													} else {
														$aria .= 'No goals scored.';
													}
												} else {
													$aria = 'Numero ' . $num_txt . ', ' . $p_name . '. ';
													if ( $goals > 0 ) {
														$aria .= ( 1 === $goals ) ? 'Ha segnato 1 gol.' : sprintf( 'Ha segnato %d gol.', $goals );
													} else {
														$aria .= 'Nessun gol segnato.';
													}
												}
												$tr_cls = ( $i % 2 === 0 ) ? 'odd' : 'even';
												?>
												<tr class="<?php echo esc_attr( $tr_cls ); ?>" aria-label="<?php echo esc_attr( $aria ); ?>" tabindex="0">
													<td class="data-number"><?php echo esc_html( $num_txt ); ?></td>
													<td class="data-name">
														<span class="uss-no-link-name"><?php echo esc_html( $p_name ); ?></span>
														<?php if ( $is_cap ) : ?>
															<span class="uss-cap-badge" title="<?php echo esc_attr( $is_en ? 'Captain' : 'Capitano' ); ?>">K</span>
														<?php elseif ( $is_vcap ) : ?>
															<span class="uss-cap-badge uss-cap-badge--vice" title="<?php echo esc_attr( $is_en ? 'Vice-captain' : 'Vicecapitano' ); ?>">VK</span>
														<?php endif; ?>
													</td>
													<td class="data-goals-icons">
														<?php if ( $goals > 0 ) : ?>
															<span class="uss-goal-multiplier"><?php echo esc_html( $goals ); ?></span>
															<i class="fa-regular fa-futbol uss-goal-ball" aria-hidden="true"></i>
														<?php endif; ?>
													</td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
									<?php if ( $rs['own_goals'] > 0 ) : ?>
										<p class="uss-owngoal-note">
											<?php
											echo esc_html(
												$is_en
													? sprintf( 'Includes %d own goal(s) in favour.', $rs['own_goals'] )
													: sprintf( 'Include %d autogol a favore.', $rs['own_goals'] )
											);
											?>
										</p>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</section>
			<?php endif; ?>

			<!-- SEZIONI MODERNE: PARZIALI, DETTAGLI + LUOGO/MAPPA, COLLEGAMENTI -->
			<div class="uss-match-sections">

				<?php if ( 'played' === $status && $has_periods ) : ?>
					<section class="uss-match-card uss-results-card">
						<h2><i class="fa-solid fa-futbol" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Period Scores' : 'Risultati Parziali' ); ?></h2>
						<div class="uss-quarters-scoreboard" style="--uss-q-cols: <?php echo esc_attr( count( $period_cols ) + 1 ); ?>;">
							<div class="uss-quarters-row uss-quarters-header">
								<div class="q-team-col"><?php echo esc_html( $is_en ? 'Team' : 'Squadra' ); ?></div>
								<?php foreach ( $period_cols as $pk => $plbl ) : ?>
									<div class="q-period-col"><?php echo esc_html( $plbl ); ?></div>
								<?php endforeach; ?>
								<div class="q-period-col q-total-col"><?php echo esc_html( $is_en ? 'Total' : 'Totale' ); ?></div>
							</div>

							<div class="uss-quarters-row">
								<div class="q-team-col">
									<?php echo $home_logo; ?>
									<span><?php echo esc_html( $home_name ); ?></span>
								</div>
								<?php foreach ( $period_cols as $pk => $plbl ) : ?>
									<?php $val = ( '' !== (string) ( $periods[ $pk . '_home' ] ?? '' ) ) ? $periods[ $pk . '_home' ] : '-'; ?>
									<div class="q-period-col"><?php echo esc_html( $val ); ?></div>
								<?php endforeach; ?>
								<div class="q-period-col q-total-col"><?php echo esc_html( '' !== $home_score ? $home_score : '-' ); ?></div>
							</div>

							<div class="uss-quarters-row">
								<div class="q-team-col">
									<?php echo $away_logo; ?>
									<span><?php echo esc_html( $away_name ); ?></span>
								</div>
								<?php foreach ( $period_cols as $pk => $plbl ) : ?>
									<?php $val = ( '' !== (string) ( $periods[ $pk . '_away' ] ?? '' ) ) ? $periods[ $pk . '_away' ] : '-'; ?>
									<div class="q-period-col"><?php echo esc_html( $val ); ?></div>
								<?php endforeach; ?>
								<div class="q-period-col q-total-col"><?php echo esc_html( '' !== $away_score ? $away_score : '-' ); ?></div>
							</div>
						</div>
					</section>
				<?php endif; ?>

				<!-- GRIGLIA 40/60 DETTAGLI E LUOGO -->
				<div class="uss-match-info-grid<?php echo '' === $venue_name ? ' uss-match-info-grid--single' : ''; ?>">
					<section class="uss-match-card">
						<h2><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Details' : 'Dettagli' ); ?></h2>
						<div class="uss-match-info-content">
							<?php if ( '' !== $match_date ) : ?>
								<div class="uss-info-row">
									<span class="uss-info-label"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Date' : 'Data' ); ?></span>
									<span class="uss-info-value"><?php echo esc_html( $match_date ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $match_time ) : ?>
								<div class="uss-info-row">
									<span class="uss-info-label"><i class="fa-regular fa-clock" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Time' : 'Ora' ); ?></span>
									<span class="uss-info-value"><?php echo esc_html( $match_time ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $comp_display ) : ?>
								<div class="uss-info-row">
									<span class="uss-info-label"><i class="fa-solid fa-trophy" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Competition' : 'Competizione' ); ?></span>
									<span class="uss-info-value"><?php echo esc_html( $comp_display ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $season_name ) : ?>
								<div class="uss-info-row">
									<span class="uss-info-label"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Season' : 'Stagione' ); ?></span>
									<span class="uss-info-value"><?php echo esc_html( $season_name ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $round_label ) : ?>
								<div class="uss-info-row">
									<span class="uss-info-label"><i class="fa-solid fa-list-ol" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Round' : 'Turno' ); ?></span>
									<span class="uss-info-value"><?php echo esc_html( $round_label ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $match_notes ) : ?>
								<div class="uss-match-notes-box">
									<p><?php echo nl2br( esc_html( $match_notes ) ); ?></p>
								</div>
							<?php endif; ?>
						</div>
					</section>

					<?php if ( '' !== $venue_name ) : ?>
						<section class="uss-match-card">
							<h2><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Venue' : 'Luogo' ); ?></h2>
							<div class="uss-match-info-content">
								<div class="uss-venue-badge-title">
									<strong><?php echo esc_html( $venue_name ); ?></strong>
								</div>

								<?php if ( '' !== $venue_iframe ) : ?>
									<div class="uss-custom-venue-map uss-match-venue-map">
										<?php
										// Passa attraverso the_content affinché Complianz GDPR applichi il blocco preventivo iframe Google Maps.
										echo apply_filters( 'the_content', $venue_iframe );
										?>
									</div>
								<?php endif; ?>

								<?php if ( '' !== $venue_addr ) : ?>
									<p class="uss-venue-address">
										<i class="fa-solid fa-map-pin" aria-hidden="true"></i>
										<span><?php echo esc_html( $venue_addr ); ?></span>
									</p>
								<?php endif; ?>

								<?php if ( '' !== $venue_notes ) : ?>
									<p class="uss-venue-notes"><?php echo esc_html( $venue_notes ); ?></p>
								<?php endif; ?>

								<?php if ( '' !== $maps_dir_url ) : ?>
									<div class="uss-venue-actions">
										<a href="<?php echo esc_url( $maps_dir_url ); ?>" target="_blank" rel="noopener noreferrer" class="uss-directions-btn">
											<i class="fa-solid fa-diamond-turn-right" aria-hidden="true"></i>
											<?php echo esc_html( $is_en ? 'Get directions' : 'Indicazioni stradali' ); ?>
										</a>
									</div>
								<?php endif; ?>
							</div>
						</section>
					<?php endif; ?>
				</div>

				<!-- COLLEGAMENTI NATIVI CON IL RESTO DEL SITO -->
				<?php if ( $has_links_section ) : ?>
					<section class="uss-match-card uss-match-links-card">
						<h2><i class="fa-solid fa-photo-film" aria-hidden="true"></i> <?php echo esc_html( $is_en ? 'Media & Related Content' : 'Cronaca, Foto e Video' ); ?></h2>

						<?php
						if ( function_exists( 'uss_sport_render_videos_section' ) ) {
							echo uss_sport_render_videos_section( $youtube_url, $youtube_highlights_url, $is_en );
						}
						?>

						<?php
						$linked_cards = array();
						if ( $news_id > 0 ) {
							$linked_cards[] = array(
								'kicker' => $is_en ? 'Match Report / News' : 'Articolo News',
								'icon'   => 'fa-solid fa-newspaper',
								'title'  => get_the_title( $news_id ),
								'url'    => get_permalink( $news_id ),
								'thumb'  => has_post_thumbnail( $news_id ) ? get_the_post_thumbnail( $news_id, 'medium_large', array( 'loading' => 'lazy' ) ) : '',
								'cta'    => $is_en ? 'Read article' : 'Leggi articolo',
							);
						}
						if ( $gallery_id > 0 ) {
							$linked_cards[] = array(
								'kicker' => $is_en ? 'Photo Gallery' : 'Galleria Fotografica',
								'icon'   => 'fa-solid fa-images',
								'title'  => get_the_title( $gallery_id ),
								'url'    => get_permalink( $gallery_id ),
								'thumb'  => has_post_thumbnail( $gallery_id ) ? get_the_post_thumbnail( $gallery_id, 'medium_large', array( 'loading' => 'lazy' ) ) : '',
								'cta'    => $is_en ? 'View gallery' : 'Guarda le foto',
							);
						}
						if ( $tec_event_id > 0 ) {
							$linked_cards[] = array(
								'kicker' => $is_en ? 'Calendar Event' : 'Evento in Calendario',
								'icon'   => 'fa-solid fa-calendar-days',
								'title'  => get_the_title( $tec_event_id ),
								'url'    => get_permalink( $tec_event_id ),
								'thumb'  => has_post_thumbnail( $tec_event_id ) ? get_the_post_thumbnail( $tec_event_id, 'medium_large', array( 'loading' => 'lazy' ) ) : '',
								'cta'    => $is_en ? 'View event' : 'Vedi evento',
							);
						}
						?>

						<?php if ( ! empty( $linked_cards ) ) : ?>
							<div class="uss-linked-cards-grid">
								<?php foreach ( $linked_cards as $lc ) : ?>
									<article class="uss-linked-card">
										<?php if ( '' !== $lc['thumb'] ) : ?>
											<a href="<?php echo esc_url( $lc['url'] ); ?>" class="uss-linked-card-thumb" aria-hidden="true" tabindex="-1">
												<?php echo $lc['thumb']; ?>
											</a>
										<?php endif; ?>
										<div class="uss-linked-card-body">
											<span class="uss-linked-card-kicker"><i class="<?php echo esc_attr( $lc['icon'] ); ?>" aria-hidden="true"></i> <?php echo esc_html( $lc['kicker'] ); ?></span>
											<h3><a href="<?php echo esc_url( $lc['url'] ); ?>"><?php echo esc_html( $lc['title'] ); ?></a></h3>
											<a href="<?php echo esc_url( $lc['url'] ); ?>" class="uss-linked-card-cta"><?php echo esc_html( $lc['cta'] ); ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
										</div>
									</article>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</section>
				<?php endif; ?>

			</div>

			<?php
		endwhile;
	endif;
	?>
</main>

<?php get_footer(); ?>
