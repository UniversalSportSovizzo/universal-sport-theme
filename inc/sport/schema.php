<?php
/**
 * Universal Sport Sovizzo - Sport Module Database Schema & Roster DAL
 *
 * Gestisce la tabella normalizzata wp_uss_match_players (distinte, presenze,
 * numeri di maglia, ruoli 1..5 e gol) con creazione automatica via dbDelta(),
 * integrità referenziale su before_delete_post e query con JOIN su wp_posts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restituisce il nome completo della tabella distinte/prestazioni.
 *
 * @return string
 */
function uss_sport_get_match_players_table() {
	global $wpdb;
	return $wpdb->prefix . 'uss_match_players';
}

/**
 * Verifica se la tabella wp_uss_match_players esiste fisicamente nel DB.
 *
 * @return bool
 */
function uss_sport_match_players_table_exists() {
	global $wpdb;
	$table = uss_sport_get_match_players_table();
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	return ( $found === $table );
}

/**
 * Crea o aggiorna la tabella wp_uss_match_players tramite dbDelta().
 * Schema snellito per il Calcio Universale: solo presenza, maglia, ruolo 1..5,
 * gol, rigori, capitano/vicecapitano e ordinamento.
 *
 * @return void
 */
function uss_sport_install_schema() {
	global $wpdb;

	$table_name      = uss_sport_get_match_players_table();
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table_name} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		match_id bigint(20) unsigned NOT NULL,
		team_id bigint(20) unsigned NOT NULL,
		player_id bigint(20) unsigned NOT NULL,
		jersey_number varchar(10) NOT NULL DEFAULT '',
		role_group tinyint(1) unsigned NOT NULL DEFAULT 0,
		played tinyint(1) unsigned NOT NULL DEFAULT 1,
		goals smallint(5) unsigned NOT NULL DEFAULT 0,
		penalty_goals smallint(5) unsigned NOT NULL DEFAULT 0,
		is_captain tinyint(1) unsigned NOT NULL DEFAULT 0,
		is_vice_captain tinyint(1) unsigned NOT NULL DEFAULT 0,
		sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		UNIQUE KEY match_team_player (match_id, team_id, player_id),
		KEY idx_match_team (match_id, team_id),
		KEY idx_player (player_id),
		KEY idx_team_role (team_id, role_group)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	update_option( 'uss_sport_db_version', USS_SPORT_DB_VERSION, true );
}

/**
 * Verifica la versione dello schema DB e installa/aggiorna se necessario.
 *
 * @return void
 */
function uss_sport_maybe_install_schema() {
	$installed = get_option( 'uss_sport_db_version', '' );
	if ( USS_SPORT_DB_VERSION !== $installed || ( is_admin() && ! uss_sport_match_players_table_exists() ) ) {
		uss_sport_install_schema();
	}
}
add_action( 'init', 'uss_sport_maybe_install_schema', 5 );

/**
 * Pulisce le righe orfane dalla tabella wp_uss_match_players quando una partita
 * viene eliminata definitivamente dal DB.
 *
 * @param int $post_id ID del post in eliminazione.
 * @return void
 */
function uss_sport_cleanup_match_players_on_delete( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || 'uss_match' !== get_post_type( $post_id ) ) {
		return;
	}

	if ( ! uss_sport_match_players_table_exists() ) {
		return;
	}

	global $wpdb;
	$table = uss_sport_get_match_players_table();
	$wpdb->delete( $table, array( 'match_id' => $post_id ), array( '%d' ) );
	uss_sport_bump_cache();
}
add_action( 'before_delete_post', 'uss_sport_cleanup_match_players_on_delete' );

/**
 * Sostituisce integralmente le righe distinta di una partita in wp_uss_match_players.
 * Deduplica automaticamente per coppia (team_id, player_id).
 *
 * @param int   $match_id ID del post uss_match.
 * @param array $rows     Elenco righe (team_id, player_id, jersey_number, role_group, played, goals, penalty_goals, is_captain, is_vice_captain, sort_order).
 * @return int Numero di righe inserite.
 */
function uss_sport_replace_match_players( $match_id, array $rows ) {
	global $wpdb;

	$match_id = absint( $match_id );
	if ( ! $match_id ) {
		return 0;
	}

	if ( ! uss_sport_match_players_table_exists() ) {
		uss_sport_install_schema();
	}

	$table = uss_sport_get_match_players_table();

	// Pulisce le righe precedenti della partita.
	$wpdb->delete( $table, array( 'match_id' => $match_id ), array( '%d' ) );

	$inserted = 0;
	$seen     = array();
	$order    = 0;

	foreach ( $rows as $row ) {
		$team_id   = isset( $row['team_id'] ) ? absint( $row['team_id'] ) : 0;
		$player_id = isset( $row['player_id'] ) ? absint( $row['player_id'] ) : 0;

		if ( ! $team_id || ! $player_id ) {
			continue;
		}

		$dedup_key = $team_id . ':' . $player_id;
		if ( isset( $seen[ $dedup_key ] ) ) {
			continue;
		}
		$seen[ $dedup_key ] = true;

		$jersey = isset( $row['jersey_number'] ) ? sanitize_text_field( (string) $row['jersey_number'] ) : '';
		$jersey = substr( trim( $jersey ), 0, 10 );

		$role = isset( $row['role_group'] ) ? absint( $row['role_group'] ) : 0;
		if ( $role < 1 || $role > 5 ) {
			$role = uss_sport_infer_role_from_number( $jersey );
		}

		$played          = isset( $row['played'] ) ? ( $row['played'] ? 1 : 0 ) : 1;
		$goals           = isset( $row['goals'] ) ? max( 0, intval( $row['goals'] ) ) : 0;
		$penalty_goals   = isset( $row['penalty_goals'] ) ? max( 0, intval( $row['penalty_goals'] ) ) : 0;
		$is_captain      = ! empty( $row['is_captain'] ) ? 1 : 0;
		$is_vice_captain = ( ! $is_captain && ! empty( $row['is_vice_captain'] ) ) ? 1 : 0;
		$sort_order      = isset( $row['sort_order'] ) ? max( 0, intval( $row['sort_order'] ) ) : $order;

		$ok = $wpdb->insert(
			$table,
			array(
				'match_id'        => $match_id,
				'team_id'         => $team_id,
				'player_id'       => $player_id,
				'jersey_number'   => $jersey,
				'role_group'      => $role,
				'played'          => $played,
				'goals'           => $goals,
				'penalty_goals'   => $penalty_goals,
				'is_captain'      => $is_captain,
				'is_vice_captain' => $is_vice_captain,
				'sort_order'      => $sort_order,
			),
			array( '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d' )
		);

		if ( false !== $ok ) {
			$inserted++;
		}
		$order++;
	}

	return $inserted;
}

/**
 * Legge le righe distinta di una singola partita con JOIN obbligatorio su wp_posts.
 * Nel frontend filtra sempre post_status = 'publish' (escludendo bozze e cestino).
 *
 * @param int  $match_id            ID della partita.
 * @param int  $team_id             Opzionale: filtra per singola squadra.
 * @param bool $include_unpublished True solo nel backend/editor admin per bozze.
 * @return array<int, array<string, mixed>>
 */
function uss_sport_get_match_players( $match_id, $team_id = 0, $include_unpublished = false ) {
	global $wpdb;

	$match_id = absint( $match_id );
	$team_id  = absint( $team_id );
	if ( ! $match_id || ! uss_sport_match_players_table_exists() ) {
		return array();
	}

	$table       = uss_sport_get_match_players_table();
	$status_cond = $include_unpublished
		? "AND m.post_status NOT IN ('trash', 'auto-draft')"
		: "AND m.post_status = 'publish'";

	if ( $team_id > 0 ) {
		$sql = $wpdb->prepare(
			"SELECT mp.*, p.post_title AS player_name
			 FROM {$table} mp
			 INNER JOIN {$wpdb->posts} m ON m.ID = mp.match_id AND m.post_type = 'uss_match' {$status_cond}
			 INNER JOIN {$wpdb->posts} p ON p.ID = mp.player_id AND p.post_type = 'uss_player' AND p.post_status = 'publish'
			 WHERE mp.match_id = %d AND mp.team_id = %d
			 ORDER BY mp.sort_order ASC, mp.id ASC",
			$match_id,
			$team_id
		);
	} else {
		$sql = $wpdb->prepare(
			"SELECT mp.*, p.post_title AS player_name
			 FROM {$table} mp
			 INNER JOIN {$wpdb->posts} m ON m.ID = mp.match_id AND m.post_type = 'uss_match' {$status_cond}
			 INNER JOIN {$wpdb->posts} p ON p.ID = mp.player_id AND p.post_type = 'uss_player' AND p.post_status = 'publish'
			 WHERE mp.match_id = %d
			 ORDER BY mp.team_id ASC, mp.sort_order ASC, mp.id ASC",
			$match_id
		);
	}

	$results = $wpdb->get_results( $sql, ARRAY_A );
	return is_array( $results ) ? $results : array();
}

/**
 * Conta le righe totali (su partite pubblicate) presenti in wp_uss_match_players.
 *
 * @return int
 */
function uss_sport_count_published_match_players() {
	global $wpdb;
	if ( ! uss_sport_match_players_table_exists() ) {
		return 0;
	}
	$table = uss_sport_get_match_players_table();
	return (int) $wpdb->get_var(
		"SELECT COUNT(*)
		 FROM {$table} mp
		 INNER JOIN {$wpdb->posts} m ON m.ID = mp.match_id AND m.post_type = 'uss_match' AND m.post_status = 'publish'"
	);
}

/**
 * Query aggregata marcatori/presenze direttamente su wp_uss_match_players
 * con JOIN rigoroso su wp_posts (solo partite pubblicate e con stato 'played').
 *
 * @param array $args Parametri: team_id (int), competition_term_ids (int[]), season_term_id (int), min_goals (int), limit (int).
 * @return array<int, array<string, mixed>>
 */
function uss_sport_query_scorers( array $args = array() ) {
	global $wpdb;

	if ( ! uss_sport_match_players_table_exists() ) {
		return array();
	}

	$defaults = array(
		'team_id'              => 0,
		'competition_term_ids' => array(),
		'season_term_id'       => 0,
		'min_goals'            => 1,
		'limit'                => 100,
	);
	$a = wp_parse_args( $args, $defaults );

	$table  = uss_sport_get_match_players_table();
	$joins  = array(
		"INNER JOIN {$wpdb->posts} m ON m.ID = mp.match_id AND m.post_type = 'uss_match' AND m.post_status = 'publish'",
		"INNER JOIN {$wpdb->postmeta} ms ON ms.post_id = m.ID AND ms.meta_key = '_uss_status' AND ms.meta_value = 'played'",
		"INNER JOIN {$wpdb->posts} p ON p.ID = mp.player_id AND p.post_type = 'uss_player' AND p.post_status = 'publish'",
	);
	$where  = array( 'mp.played = 1' );
	$params = array();

	$team_id = absint( $a['team_id'] );
	if ( $team_id > 0 ) {
		$where[]  = 'mp.team_id = %d';
		$params[] = $team_id;
	}

	$comp_ids = array_values( array_filter( array_map( 'absint', (array) $a['competition_term_ids'] ) ) );
	if ( ! empty( $comp_ids ) ) {
		$placeholders = implode( ',', array_fill( 0, count( $comp_ids ), '%d' ) );
		$where[]      = "EXISTS (
			SELECT 1
			FROM {$wpdb->term_relationships} tr_c
			INNER JOIN {$wpdb->term_taxonomy} tt_c ON tt_c.term_taxonomy_id = tr_c.term_taxonomy_id
			WHERE tr_c.object_id = m.ID
			  AND tt_c.taxonomy = 'uss_competition'
			  AND tt_c.term_id IN ({$placeholders})
		)";
		$params       = array_merge( $params, $comp_ids );
	}

	$season_id = absint( $a['season_term_id'] );
	if ( $season_id > 0 ) {
		$where[]  = "EXISTS (
			SELECT 1
			FROM {$wpdb->term_relationships} tr_s
			INNER JOIN {$wpdb->term_taxonomy} tt_s ON tt_s.term_taxonomy_id = tr_s.term_taxonomy_id
			WHERE tr_s.object_id = m.ID
			  AND tt_s.taxonomy = 'uss_season'
			  AND tt_s.term_id = %d
		)";
		$params[] = $season_id;
	}

	$having    = '';
	$min_goals = max( 0, intval( $a['min_goals'] ) );
	if ( $min_goals > 0 ) {
		$having   = 'HAVING total_goals >= %d';
		$params[] = $min_goals;
	}

	$limit_sql = '';
	$limit     = intval( $a['limit'] );
	if ( $limit > 0 ) {
		$limit_sql = 'LIMIT %d';
		$params[]  = $limit;
	}

	$sql = "SELECT mp.player_id,
			       p.post_title AS player_name,
			       SUM(mp.goals) AS total_goals,
			       COUNT(DISTINCT mp.match_id) AS appearances,
			       MAX(mp.role_group) AS latest_role
			FROM {$table} mp
			" . implode( "\n", $joins ) . '
			WHERE ' . implode( ' AND ', $where ) . "
			GROUP BY mp.player_id, p.post_title
			{$having}
			ORDER BY total_goals DESC, appearances ASC, player_name ASC
			{$limit_sql}";

	if ( ! empty( $params ) ) {
		$sql = $wpdb->prepare( $sql, $params );
	}

	$rows = $wpdb->get_results( $sql, ARRAY_A );
	return is_array( $rows ) ? $rows : array();
}
