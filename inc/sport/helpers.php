<?php
/**
 * Universal Sport Sovizzo - Sport Module Helpers & Cache O(1)
 *
 * Funzioni condivise, vocabolari di dominio Calcio Universale EISI,
 * sanitizzazione iframe mappe e gestione cache transient con version-bump O(1).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restituisce i valori predefiniti delle impostazioni del modulo sportivo.
 *
 * @return array
 */
function uss_sport_get_default_settings() {
	return array(
		'primary_team_id'     => 0,
		'default_competition' => 'auto',
		'default_season'      => 'auto',
		'default_tiebreaker'  => 'h2h_gd_gf',
		'default_og_image_id' => 0,
	);
}

/**
 * Restituisce tutte le impostazioni del modulo sportivo unite ai default.
 *
 * @return array
 */
function uss_sport_get_settings() {
	$saved = get_option( 'uss_sport_settings', array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, uss_sport_get_default_settings() );
}

/**
 * Legge una singola opzione del modulo sportivo.
 *
 * @param string $key     Chiave dell'opzione.
 * @param mixed  $default Valore di fallback opzionale.
 * @return mixed
 */
function uss_sport_get_option( $key, $default = null ) {
	$settings = uss_sport_get_settings();
	if ( array_key_exists( $key, $settings ) ) {
		return $settings[ $key ];
	}
	return $default;
}

/**
 * Restituisce l'ID della squadra principale configurata nelle impostazioni.
 *
 * @return int
 */
function uss_sport_get_primary_team_id() {
	return absint( uss_sport_get_option( 'primary_team_id', 0 ) );
}

/**
 * Restituisce lo slug della competizione predefinita (esplicita o "auto": ultima In corso, poi più recente visibile).
 *
 * @return string
 */
function uss_sport_get_default_competition_slug() {
	$configured = sanitize_title( (string) uss_sport_get_option( 'default_competition', 'auto' ) );

	if ( '' !== $configured && 'auto' !== $configured ) {
		$term = get_term_by( 'slug', $configured, 'uss_competition' );
		if ( $term && ! is_wp_error( $term ) ) {
			return $term->slug;
		}
	}

	// Modalità automatica: cerca la prima competizione padre visibile con stato "in_corso", altrimenti la più recente visibile.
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
		return '';
	}

	// Ordina per sort_order ASC, poi term_id DESC (più recente prima).
	usort(
		$terms,
		function ( $a, $b ) {
			$ord_a = (int) get_term_meta( $a->term_id, 'comp_sort_order', true );
			$ord_b = (int) get_term_meta( $b->term_id, 'comp_sort_order', true );
			if ( $ord_a !== $ord_b ) {
				return $ord_a - $ord_b;
			}
			return $b->term_id - $a->term_id;
		}
	);

	foreach ( $terms as $term ) {
		$status = get_term_meta( $term->term_id, 'comp_status', true );
		if ( '' === $status || 'in_corso' === $status ) {
			return $term->slug;
		}
	}

	return $terms[0]->slug;
}

/* ==========================================================================
   VOCABOLARI DI DOMINIO (CALCIO UNIVERSALE EISI)
   ========================================================================== */

/**
 * I 5 ruoli ufficiali base del Calcio Universale (senza sottovarianti).
 *
 * @param bool $english Se true restituisce etichette in inglese.
 * @return array<int, string>
 */
function uss_sport_get_roles( $english = false ) {
	if ( $english ) {
		return array(
			1 => 'Role 1',
			2 => 'Role 2',
			3 => 'Role 3',
			4 => 'Role 4',
			5 => 'Role 5',
		);
	}

	return array(
		1 => 'Ruolo 1',
		2 => 'Ruolo 2',
		3 => 'Ruolo 3',
		4 => 'Ruolo 4',
		5 => 'Ruolo 5',
	);
}

/**
 * Stati ufficiali di una partita.
 *
 * @param bool $english Se true restituisce etichette in inglese.
 * @return array<string, string>
 */
function uss_sport_get_match_statuses( $english = false ) {
	if ( $english ) {
		return array(
			'scheduled' => 'Scheduled',
			'played'    => 'Played',
			'postponed' => 'Postponed',
			'cancelled' => 'Cancelled',
			'forfeit'   => 'Forfeit (6-0)',
		);
	}

	return array(
		'scheduled' => 'Programmata',
		'played'    => 'Giocata',
		'postponed' => 'Rimandata',
		'cancelled' => 'Annullata',
		'forfeit'   => 'A tavolino',
	);
}

/**
 * Stati di una competizione.
 *
 * @param bool $english Se true restituisce etichette in inglese.
 * @return array<string, string>
 */
function uss_sport_get_competition_statuses( $english = false ) {
	if ( $english ) {
		return array(
			'in_corso'     => 'In progress',
			'non_iniziata' => 'Upcoming',
			'finita'       => 'Finished',
		);
	}

	return array(
		'in_corso'     => 'In corso',
		'non_iniziata' => 'Non iniziata',
		'finita'       => 'Conclusa',
	);
}

/**
 * Tipologie di competizione supportate.
 *
 * @return array<string, string>
 */
function uss_sport_get_competition_types() {
	return array(
		'campionato'          => 'Campionato (girone unico)',
		'torneo_gironi'       => 'Torneo a gironi + fase finale',
		'rassegna_amichevole' => 'Rassegna / Amichevole',
	);
}

/**
 * Modalità di calcolo classifica per competizione/girone.
 *
 * @return array<string, string>
 */
function uss_sport_get_standings_modes() {
	return array(
		'auto'   => 'Automatica (calcolata dalle partite)',
		'manual' => 'Manuale / Importabile JSON',
		'none'   => 'Nessuna classifica',
	);
}

/**
 * Criteri di spareggio a parità di punti.
 *
 * @return array<string, string>
 */
function uss_sport_get_tiebreaker_modes() {
	return array(
		'h2h_gd_gf' => 'Punti → Scontri diretti (classifica avulsa) → Differenza Reti → Gol Fatti',
		'gd_gf_h2h' => 'Punti → Differenza Reti → Gol Fatti → Scontri diretti',
	);
}

/**
 * Ruoli dello staff tecnico (da Referto Gara / Lista R).
 *
 * @param bool $english Se true restituisce etichette in inglese.
 * @return array<string, string>
 */
function uss_sport_get_staff_roles( $english = false ) {
	if ( $english ) {
		return array(
			'allenatore'        => 'Coach',
			'vice_allenatore'   => 'Assistant Coach',
			'primo_dirigente'   => 'Team Manager',
			'secondo_dirigente' => 'Assistant Manager',
			'dirigente'         => 'Manager',
		);
	}

	return array(
		'allenatore'        => 'Allenatore',
		'vice_allenatore'   => 'Vice Allenatore',
		'primo_dirigente'   => 'Primo Dirigente',
		'secondo_dirigente' => 'Secondo Dirigente',
		'dirigente'         => 'Dirigente',
	);
}

/**
 * Deduce il ruolo base (1..5) dalla prima cifra del numero di maglia (regola EISI a 2 cifre).
 *
 * @param string|int $jersey_number Numero maglia (es. "51", "12").
 * @return int Valore 1..5 oppure 0 se non determinabile.
 */
function uss_sport_infer_role_from_number( $jersey_number ) {
	$digits = preg_replace( '/[^0-9]/', '', (string) $jersey_number );
	if ( '' === $digits ) {
		return 0;
	}
	$first_digit = (int) substr( $digits, 0, 1 );
	return ( $first_digit >= 1 && $first_digit <= 5 ) ? $first_digit : 0;
}

/**
 * Normalizza una stringa per il matching intelligente (minuscolo, senza accenti/punteggiatura/preposizioni comuni).
 *
 * @param string $value           Testo originale.
 * @param bool   $strip_stopwords Se true rimuove preposizioni italiane (utile per nomi campi/palestre).
 * @return string
 */
function uss_sport_normalize_key( $value, $strip_stopwords = false ) {
	$str = trim( (string) $value );
	if ( '' === $str ) {
		return '';
	}
	$str = remove_accents( $str );
	$str = function_exists( 'mb_strtolower' ) ? mb_strtolower( $str, 'UTF-8' ) : strtolower( $str );
	$str = preg_replace( '/[^a-z0-9\s]/', ' ', $str );
	$str = preg_replace( '/\s+/', ' ', trim( $str ) );

	if ( $strip_stopwords ) {
		$tokens    = explode( ' ', $str );
		$stopwords = array( 'di', 'del', 'dello', 'della', 'dei', 'degli', 'delle', 'da', 'in', 'a', 'al', 'allo', 'alla', 'il', 'lo', 'la', 'i', 'gli', 'le' );
		$filtered  = array_values( array_diff( $tokens, $stopwords ) );
		if ( ! empty( $filtered ) ) {
			$str = implode( ' ', $filtered );
		}
	}

	return $str;
}

/* ==========================================================================
   SANITIZZAZIONE DEDICATA IFRAME GOOGLE MAPS (WHITELIST)
   ========================================================================== */

/**
 * Sanitizza un codice embed Google Maps <iframe> (o un URL embed diretto)
 * accettando esclusivamente URL HTTPS Google Maps Embed per compatibilità Complianz GDPR.
 *
 * @param string $raw   Input utente (tag <iframe> o URL https://www.google.com/maps/embed...).
 * @param string $title Titolo accessibile opzionale per l'attributo title dell'iframe.
 * @return string Tag <iframe> pulito oppure stringa vuota se non valido.
 */
function uss_sport_sanitize_map_iframe( $raw, $title = '' ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}

	$src = '';

	// Caso 1: HTML contenente un tag <iframe ... src="...">
	if ( stripos( $raw, '<iframe' ) !== false ) {
		if ( preg_match( '/<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1/is', $raw, $m ) ) {
			$src = html_entity_decode( trim( $m[2] ), ENT_QUOTES, 'UTF-8' );
		}
	} else {
		// Caso 2: URL diretto incollato dall'utente
		$src = html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
	}

	if ( '' === $src ) {
		return '';
	}

	$parsed = wp_parse_url( $src );
	if ( ! is_array( $parsed ) ) {
		return '';
	}

	$scheme = isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : '';
	$host   = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
	$path   = isset( $parsed['path'] ) ? $parsed['path'] : '';

	$allowed_hosts = array(
		'www.google.com',
		'maps.google.com',
		'google.com',
		'www.google.it',
		'maps.google.it',
		'google.it',
	);

	if ( 'https' !== $scheme || ! in_array( $host, $allowed_hosts, true ) ) {
		return '';
	}

	if ( 0 !== strpos( $path, '/maps/embed' ) ) {
		return '';
	}

	$clean_src = esc_url_raw( $src, array( 'https' ) );
	if ( '' === $clean_src ) {
		return '';
	}

	$iframe_title = trim( (string) $title );
	if ( '' === $iframe_title ) {
		$iframe_title = 'Mappa del campo di gioco';
	}

	return sprintf(
		'<iframe src="%s" width="600" height="300" style="border:0;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade" title="%s"></iframe>',
		esc_url( $clean_src ),
		esc_attr( $iframe_title )
	);
}

/* ==========================================================================
   SANITIZZAZIONE URL YOUTUBE (WHITELIST)
   ========================================================================== */

/**
 * Sanitizza un URL YouTube accettando solo domini ufficiali YouTube (http/https).
 *
 * @param string $raw URL grezzo inserito dall'utente.
 * @return string URL sanitizzato oppure stringa vuota se non valido.
 */
function uss_sport_sanitize_youtube_url( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}

	$parsed = wp_parse_url( $raw );
	if ( ! is_array( $parsed ) ) {
		return '';
	}

	$host          = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
	$allowed_hosts = array(
		'www.youtube.com',
		'youtube.com',
		'm.youtube.com',
		'youtu.be',
		'www.youtube-nocookie.com',
	);

	if ( ! in_array( $host, $allowed_hosts, true ) ) {
		return '';
	}

	return esc_url_raw( $raw, array( 'https', 'http' ) );
}

/**
 * Analizza un URL YouTube sanitizzato e determina se è una playlist (?list=...),
 * un singolo video incorporabile (via oEmbed) oppure un link esterno (es. canale).
 *
 * @param string $raw_url URL YouTube grezzo.
 * @return array{kind:string, embeddable:bool, url:string, embed_html:string, playlist_url:string, is_channel:bool}|null
 */
function uss_sport_parse_youtube_media( $raw_url ) {
	$url = uss_sport_sanitize_youtube_url( (string) $raw_url );
	if ( '' === $url ) {
		return null;
	}

	$parsed = wp_parse_url( $url );
	$query  = array();
	if ( ! empty( $parsed['query'] ) ) {
		parse_str( (string) $parsed['query'], $query );
	}

	// 1. Playlist YouTube (?list=PL... o watch?v=...&list=PL...)
	if ( ! empty( $query['list'] ) && is_string( $query['list'] ) ) {
		$list_id = preg_replace( '/[^A-Za-z0-9_-]/', '', $query['list'] );
		if ( strlen( $list_id ) >= 10 ) {
			$embed_src    = 'https://www.youtube.com/embed/videoseries?list=' . rawurlencode( $list_id );
			$playlist_url = 'https://www.youtube.com/playlist?list=' . rawurlencode( $list_id );
			$embed_html   = sprintf(
				'<iframe width="560" height="315" src="%s" title="%s" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen loading="lazy"></iframe>',
				esc_url( $embed_src ),
				esc_attr( 'YouTube playlist' )
			);

			return array(
				'kind'         => 'playlist',
				'embeddable'   => true,
				'url'          => $url,
				'embed_html'   => $embed_html,
				'playlist_url' => $playlist_url,
				'is_channel'   => false,
			);
		}
	}

	// 2. Singolo video incorporabile via oEmbed nativo di WordPress
	$oembed_html = wp_oembed_get( $url );
	if ( $oembed_html ) {
		return array(
			'kind'         => 'video',
			'embeddable'   => true,
			'url'          => $url,
			'embed_html'   => $oembed_html,
			'playlist_url' => '',
			'is_channel'   => false,
		);
	}

	// 3. Fallback esterno non incorporabile (es. link al canale /@..., /channel/..., /c/...)
	$path       = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';
	$is_channel = (bool) preg_match( '#^/(@|channel/|c/|user/)#i', $path );

	return array(
		'kind'         => 'external',
		'embeddable'   => false,
		'url'          => $url,
		'embed_html'   => '',
		'playlist_url' => '',
		'is_channel'   => $is_channel,
	);
}

/* ==========================================================================
   CACHE TRANSIENT CON INVALIDAZIONE O(1) (VERSION-BUMP)
   ========================================================================== */

/**
 * Restituisce la versione corrente della cache sportiva.
 *
 * @return int
 */
function uss_sport_get_cache_version() {
	$ver = (int) get_option( 'uss_sport_cache_ver', 1 );
	return $ver > 0 ? $ver : 1;
}

/**
 * Imposta o disattiva la modalità sospensione batch dell'invalidazione cache O(1).
 * Usato dall'importatore JSON per evitare bump multipli e invalidare una sola volta a fine import.
 *
 * @param bool $enabled True per sospendere i bump automatici durante il batch.
 * @return void
 */
function uss_sport_set_batch_cache_mode( $enabled ) {
	$GLOBALS['uss_sport_batch_cache_suppressed'] = (bool) $enabled;
}

/**
 * Verifica se la sospensione batch dell'invalidazione cache è attiva.
 *
 * @return bool
 */
function uss_sport_is_batch_cache_suppressed() {
	return ! empty( $GLOBALS['uss_sport_batch_cache_suppressed'] );
}

/**
 * Invalida in O(1) tutte le cache transient del modulo sportivo incrementando la versione.
 *
 * @param int $object_id ID opzionale passato dagli hook di WordPress.
 * @return int Nuova versione cache.
 */
function uss_sport_bump_cache( $object_id = 0 ) {
	if ( uss_sport_is_batch_cache_suppressed() ) {
		return uss_sport_get_cache_version();
	}

	if ( $object_id ) {
		$current_filter = current_filter();
		$post_hooks     = array( 'trashed_post', 'untrashed_post', 'deleted_post' );
		if ( in_array( $current_filter, $post_hooks, true ) ) {
			$pt = get_post_type( (int) $object_id );
			if ( ! in_array( $pt, array( 'uss_match', 'uss_team', 'uss_player', 'uss_staff', 'post' ), true ) ) {
				return uss_sport_get_cache_version();
			}
		}
	}

	$next = time();
	$prev = uss_sport_get_cache_version();
	if ( $next <= $prev ) {
		$next = $prev + 1;
	}
	update_option( 'uss_sport_cache_ver', $next, true );
	return $next;
}

/**
 * Genera una chiave transient compatibile col limite WordPress (<= 172 char)
 * includendo automaticamente la versione cache O(1).
 *
 * @param string $prefix Prefisso breve (es. 'standings', 'scorers', 'home').
 * @param array  $params Parametri della vista/query.
 * @return string
 */
function uss_sport_cache_key( $prefix, array $params = array() ) {
	$clean_prefix = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $prefix ) );
	$payload      = wp_json_encode( $params ) . '|v' . uss_sport_get_cache_version();
	return 'uss_sp_' . substr( $clean_prefix, 0, 12 ) . '_' . md5( $payload );
}

// Aggancio automatico invalidazione O(1) su modifiche a CPT e tassonomie sportive.
add_action( 'save_post_uss_match', 'uss_sport_bump_cache' );
add_action( 'save_post_uss_team', 'uss_sport_bump_cache' );
add_action( 'save_post_uss_player', 'uss_sport_bump_cache' );
add_action( 'save_post_uss_staff', 'uss_sport_bump_cache' );
add_action( 'trashed_post', 'uss_sport_bump_cache' );
add_action( 'untrashed_post', 'uss_sport_bump_cache' );
add_action( 'deleted_post', 'uss_sport_bump_cache' );
add_action( 'created_uss_competition', 'uss_sport_bump_cache' );
add_action( 'edited_uss_competition', 'uss_sport_bump_cache' );
add_action( 'delete_uss_competition', 'uss_sport_bump_cache' );
add_action( 'created_uss_season', 'uss_sport_bump_cache' );
add_action( 'edited_uss_season', 'uss_sport_bump_cache' );
add_action( 'delete_uss_season', 'uss_sport_bump_cache' );
add_action( 'created_uss_venue', 'uss_sport_bump_cache' );
add_action( 'edited_uss_venue', 'uss_sport_bump_cache' );
add_action( 'delete_uss_venue', 'uss_sport_bump_cache' );
