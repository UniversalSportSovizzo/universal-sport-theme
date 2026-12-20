<?php
/**
 * Universal Sport Sovizzo - Shortcode Library
 * Questo file contiene tutti gli shortcode personalizzati del tema.
 */

// ==========================================================================
// 1. GESTIONE SPONSOR
// ==========================================================================
/**
 * Lista sponsor con gerarchia.
 * @param livello (opzionale) - Il nome dello slug della tassonomia (es: "main", "official").
 * @param dimensione (opzionale) - La classe CSS per la dimensione (es: "medium", "large").
 * Esempio: [lista_sponsor livello="main" dimensione="large"]
 */
function universal_sport_sponsors_shortcode($atts) {
    $a = shortcode_atts( array(
        'livello' => '',
        'dimensione' => 'medium'
    ), $atts );

    $is_en      = function_exists( 'uss_is_english' ) && uss_is_english();
    $cache_ver  = get_option( 'uss_sponsors_cache_ver', 1 );
    $cache_key  = 'uss_spn_' . md5( $a['livello'] . '|' . $a['dimensione'] . '|' . ( $is_en ? 'en' : 'it' ) . '|' . $cache_ver );
    $cached     = get_transient( $cache_key );
    if ( false !== $cached ) {
        return $cached;
    }

    $args = array(
        'post_type'              => 'sponsor',
        'posts_per_page'         => -1,
        'orderby'                => 'title',
        'order'                  => 'ASC',
        'no_found_rows'          => true,
        'update_post_term_cache' => false,
    );

    if ( !empty($a['livello']) ) {
        $args['tax_query'] = array(
            array(
                'taxonomy' => 'livello_sponsor',
                'field'    => 'slug',
                'terms'    => sanitize_text_field($a['livello']),
            ),
        );
    }

    $sponsor_query = new WP_Query( $args );
    $output = '<div class="dynamic-sponsor-grid">';
    
    if ( $sponsor_query->have_posts() ) {
        while ( $sponsor_query->have_posts() ) {
            $sponsor_query->the_post();
            
            if ( has_post_thumbnail() ) {
                $sponsor_url = trim( wp_strip_all_tags( get_the_content() ) );
                $sponsor_name = get_the_title(); 
                
                $output .= '<div class="dynamic-sponsor-logo size-' . esc_attr($a['dimensione']) . '" title="' . esc_attr( $sponsor_name ) . '">';
                
                $alt_text = $sponsor_name;
                if ( empty( $sponsor_url ) || ! filter_var( $sponsor_url, FILTER_VALIDATE_URL ) ) {
                    $alt_text = 'Logo ' . $sponsor_name;
                }
                
                if ( ! empty( $sponsor_url ) && filter_var( $sponsor_url, FILTER_VALIDATE_URL ) ) {
                    $output .= '<a href="' . esc_url( $sponsor_url ) . '" target="_blank" rel="noopener noreferrer" title="Visita il sito di ' . esc_attr( $sponsor_name ) . '">';
                }
                
                $output .= get_the_post_thumbnail( get_the_ID(), 'medium_large', array( 'alt' => $alt_text ) );
                
                if ( ! empty( $sponsor_url ) && filter_var( $sponsor_url, FILTER_VALIDATE_URL ) ) {
                    $output .= '</a>';
                }
                
                $output .= '</div>';
            }
        }
        wp_reset_postdata(); 
    } else {
        $output .= '<p class="text-center">Stiamo aggiornando questa sezione. Torna presto!</p>';
    }
    
    $output .= '</div>';
    set_transient( $cache_key, $output, 12 * HOUR_IN_SECONDS );
    return $output;
}
add_shortcode( 'lista_sponsor', 'universal_sport_sponsors_shortcode' );

// ==========================================================================
// 2. NEWS ED EVENTI (HOME)
// ==========================================================================
/**
 * Visualizza le ultime news pubblicate nel blog.
 * @param limite - Numero di articoli da mostrare.
 * Esempio: [ultime_news limite="4"]
 */
function uss_ultime_news_shortcode($atts) {
    $a = shortcode_atts( array( 'limite' => 4 ), $atts );
    
    $args = array(
        'post_type'      => 'post',
        'posts_per_page' => intval($a['limite']),
        'post_status'    => 'publish'
    );
    
    // MAGIA ANTI-DOPPIONE: Se siamo in un articolo singolo, escludilo dai risultati
    if ( is_single() && get_post_type() === 'post' ) {
        $args['post__not_in'] = array( get_the_ID() );
    }

    $query = new WP_Query($args);
    $output = '<div class="news-home-grid news-home-grid--latest-news">';

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $titolo = get_the_title();
            $link = get_permalink();
            $data = get_the_date('d M Y'); 
            $riassunto = wp_trim_words(get_the_excerpt(), 15, '...'); 
            $thumb_id = get_post_thumbnail_id( get_the_ID() );
            if ( $thumb_id ) {
                $alt_text      = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
                $immagine_html = wp_get_attachment_image(
                    $thumb_id,
                    'medium_large',
                    false,
                    array(
                        'alt'      => $alt_text,
                        'loading'  => 'lazy',
                        'decoding' => 'async',
                        'sizes'    => '(max-width: 992px) 100vw, 485px',
                    )
                );
            } else {
                $immagine_html = '<div class="news-home-img-placeholder">Nessuna immagine</div>';
            }

            $output .= '<article class="news-home-card news-home-card--vertical">';
            $output .= '<div class="news-home-img"><a href="' . esc_url($link) . '">' . $immagine_html . '</a></div>';
            $output .= '<div class="news-home-content">';
            $output .= '<span class="news-home-date">' . esc_html($data) . '</span>';
            $output .= '<h3><a href="' . esc_url($link) . '" class="news-home-title-link">' . esc_html($titolo) . '</a></h3>';
            $output .= '<p class="news-home-excerpt">' . esc_html($riassunto) . '</p>';
            $output .= '<a href="' . esc_url($link) . '" class="read-more">Leggi tutto</a>';
            $output .= '</div></article>';
        }
        wp_reset_postdata();
    } else {
        $output .= '<p class="text-center news-home-empty">Nessuna news pubblicata al momento.</p>';
    }
    $output .= '</div>';
    return $output;
}
add_shortcode('ultime_news', 'uss_ultime_news_shortcode');

// ==========================================================================
// 6. UTILITÀ TESTUALI
// ==========================================================================
/**
 * Shortcode per inserire icone FontAwesome nei testi.
 * @param nome - Il nome dell'icona (es: "fa-arrow-right", "fa-video", "fa-camera").
 * @param stile - Lo stile dell'icona (es: "fa-solid", "fa-regular").
 * @param colore - Il colore (es: "var(--secondary-orange)" o "#ff0000").
 * Esempio: [icona nome="fa-arrow-right" colore="var(--secondary-orange)"] Testo...
 */
function uss_icona_shortcode($atts) {
    $a = shortcode_atts( array(
        'nome'   => 'fa-arrow-right', // Icona di default se non specifichi nulla
        'stile'  => 'fa-solid',       // Stile di default
        'colore' => 'inherit'         // Colore di default (prende quello del testo)
    ), $atts );
    
    return '<i class="' . esc_attr($a['stile']) . ' ' . esc_attr($a['nome']) . '" style="color: ' . esc_attr($a['colore']) . '; margin-right: 5px;"></i>';
}
add_shortcode('icona', 'uss_icona_shortcode');

/* ==========================================================================
   SHORTCODE HOME PAGE: EVENTI SPLIT LAYOUT + CALENDARIO AJAX
   Uso: [eventi_home_split limite="2"]
   ========================================================================== */
add_shortcode('eventi_home_split', 'shortcode_eventi_split_layout_custom');
function shortcode_eventi_split_layout_custom($atts) {
    $a = shortcode_atts(array(
        'limite' => 2
    ), $atts);

    // Carica lo script AJAX del mini-calendario solo quando questo shortcode è effettivamente usato
    wp_enqueue_script( 'universal-sport-mini-calendar' );

    ob_start();
    ?>
    <div class="eventi-split-container">
        
        <!-- COLONNA SINISTRA: Lista Eventi -->
        <div class="eventi-lista-compatta">
            <?php
            $upcoming_events = function_exists( 'uss_get_upcoming_events' ) ? uss_get_upcoming_events( intval( $a['limite'] ) ) : array();

            if ( ! empty( $upcoming_events ) ) {
                global $post;
                foreach ( $upcoming_events as $post ) {
                    setup_postdata( $post );
                    $event_id = $post->ID;
                    
                    $start_date = get_post_meta($event_id, '_EventStartDate', true);
                    $formatted_date = strtoupper(date_i18n('d M Y', strtotime($start_date)));
                    $formatted_time = date_i18n('H:i', strtotime($start_date));
                    $testo_pulito = wp_strip_all_tags(get_the_excerpt($event_id));
                    $excerpt = mb_strimwidth($testo_pulito, 0, 70, '...');
                    
                    $link = get_permalink($event_id);
                    $title = get_the_title($event_id);
                    $image_url = get_the_post_thumbnail_url($event_id, 'medium'); 

                    $event_status = get_post_meta($event_id, '_tribe_events_status', true);
                    $is_postponed = ('postponed' === $event_status);
                    $card_classes = 'evento-compatto-card' . ($is_postponed ? ' evento-compatto-card--postponed' : '');

                    echo '<article class="' . esc_attr($card_classes) . '">';
                    
                    if ($image_url) {
                        echo '<a href="' . esc_url($link) . '" class="evento-compatto-img" style="background-image: url(' . esc_url($image_url) . ');" aria-label="' . esc_attr('Locandina evento: ' . $title) . '"></a>';
                    } else {
                        echo '<a href="' . esc_url($link) . '" class="evento-compatto-img placeholder-img" aria-label="' . esc_attr('Vai all\'evento: ' . $title) . '"><i class="fas fa-calendar-alt" aria-hidden="true"></i></a>';
                    }
                    
                    echo '<div class="evento-compatto-info">';
                    if ($is_postponed) {
                        $postponed_label = function_exists('uss_get_postponed_event_label') ? uss_get_postponed_event_label() : 'Rimandato a data da destinarsi';
                        echo '<span class="evento-compatto-status evento-compatto-status--postponed" role="status"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> ' . esc_html($postponed_label) . '</span>';
                    }
                    echo '<span class="evento-compatto-data">' . esc_html($formatted_date) . ' - ' . esc_html($formatted_time) . '</span>';
                    echo '<h3 class="evento-compatto-titolo"><a href="' . esc_url($link) . '">' . esc_html($title) . '</a></h3>';
                    if (!empty($excerpt)) {
                        echo '<p class="evento-compatto-excerpt">' . esc_html($excerpt) . '</p>';
                    }
                    echo '<a href="' . esc_url($link) . '" class="read-more">Scopri di più &rarr;</a>';
                    echo '</div>';
                    
                    echo '</article>';
                }
                wp_reset_postdata();
            } else {
                echo '<p>Nessun appuntamento in programma.</p>';
            }
            ?>
        </div>

        <!-- COLONNA DESTRA: Calendario AJAX -->
        <div class="eventi-calendario-widget">
            <div id="uss-calendar-ajax-wrap" class="uss-calendar-ajax-wrap">
                <?php 
                // Al primo caricamento della pagina, stampa il mese corrente
                echo uss_generate_mini_calendar( wp_date('n'), wp_date('Y') ); 
                ?>
            </div>
        </div>

    </div>
    <?php
    return ob_get_clean();
}

?>