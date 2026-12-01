<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    
    <a href="#contenuto-principale" class="skip-link">Salta al contenuto principale</a>

    <header class="top-header">
        <div class="container header-flex">
            <div class="logo-area">
                <a href="<?php echo esc_url( home_url( '/' ) ); ?>" aria-label="Torna alla Home Page">
                    
                    <?php
                    $is_en         = function_exists( 'uss_is_english' ) && uss_is_english();
                    $main_logo_alt = $is_en
                        ? 'Universal Sport Sovizzo - Back to Home page'
                        : 'Universal Sport Sovizzo - Torna alla Home page';
                    $main_logo_img = wp_get_attachment_image(
                        336,
                        'medium_large',
                        false,
                        array(
                            'alt'           => $main_logo_alt,
                            'class'         => 'main-logo',
                            'sizes'         => '184px',
                            'loading'       => 'eager',
                            'fetchpriority' => false,
                            'decoding'      => 'async',
                            'onerror'       => "this.classList.add('hide-on-error'); this.nextElementSibling.classList.add('show-block-on-error');",
                        )
                    );
                    if ( $main_logo_img ) :
                        echo $main_logo_img;
                    else :
                        ?>
                        <img src="/wp-content/uploads/2026/05/USS_Oriz-scaled.png" alt="<?php echo esc_attr( $main_logo_alt ); ?>" class="main-logo" width="2560" height="1184" decoding="async" onerror="this.classList.add('hide-on-error'); this.nextElementSibling.classList.add('show-block-on-error');">
                    <?php endif; ?>
                    
                    <div class="brand-name logo-text-fallback">
                        <span class="yellow">UNIVERSAL</span> 
                        <span class="orange">SPORT</span> 
                        SOVIZZO
                    </div>

                </a>
            </div>
            
            <div class="social-area">
                <a href="https://www.instagram.com/universalsportsovizzo/" target="_blank" rel="noopener noreferrer" aria-label="Visita il nostro profilo Instagram"><i class="fab fa-instagram" aria-hidden="true"></i></a>
                <a href="https://www.tiktok.com/@universalsportsovizzo" target="_blank" rel="noopener noreferrer" aria-label="Visita il nostro profilo TikTok"><i class="fab fa-tiktok" aria-hidden="true"></i></a>
                <a href="https://www.facebook.com/profile.php?id=61587804963864" target="_blank" rel="noopener noreferrer" aria-label="Visita la nostra pagina Facebook"><i class="fab fa-facebook-f" aria-hidden="true"></i></a>
                <a href="https://www.linkedin.com/company/universal-sport-sovizzo/posts/" target="_blank" rel="noopener noreferrer" aria-label="Visita il nostro profilo LinkedIn"><i class="fab fa-linkedin-in" aria-hidden="true"></i></a>
                <a href="https://www.youtube.com/@universalsportsovizzo" target="_blank" rel="noopener noreferrer" aria-label="Visita il nostro canale YouTube"><i class="fab fa-youtube" aria-hidden="true"></i></a>
            </div>
        </div>
    </header>

    <nav class="main-navbar" aria-label="Menu principale">
        <div class="container navbar-container">
            
            <!-- LOGO MOBILE (A sinistra) -->
            <a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="mobile-nav-logo" aria-label="Torna alla Home">
                <?php
                $mobile_logo_img = wp_get_attachment_image(
                    1392,
                    'medium',
                    false,
                    array(
                        'alt'      => 'Universal Sport Sovizzo',
                        'sizes'    => '95px',
                        'loading'  => 'eager',
                        'decoding' => 'async',
                    )
                );
                if ( $mobile_logo_img ) :
                    echo $mobile_logo_img;
                else :
                    ?>
                    <img src="/wp-content/uploads/2026/06/uss_oriz_bianco-scaled.png" alt="Universal Sport Sovizzo" width="2560" height="1184" decoding="async">
                <?php endif; ?>
            </a>

            <!-- Bottone Hamburger (A destra) -->
            <button class="menu-toggle" aria-label="Apri menu" aria-expanded="false">
                <i class="fa-solid fa-bars"></i>
            </button>
            
            <!-- PANNELLO LATERALE OFF-CANVAS -->
            <div class="offcanvas-menu">
                
                <!-- Testata del menu mobile (Stile Vicenza) -->
                <div class="offcanvas-header">
                    <button class="menu-close" aria-label="Chiudi menu">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                    <!-- Logo nella navbar laterale -->
                    <img src="/wp-content/uploads/2026/05/USS_Pitt_bianco_arancione_giallo-scaled.png" 
                        alt="Universal Sport Sovizzo" 
                        class="offcanvas-logo" 
                        width="45" 
                        height="45" 
                        loading="lazy" 
                        decoding="async" 
                        onerror="this.classList.add('hide-on-error'); this.nextElementSibling.classList.add('show-inline-on-error');">

                    <span class="offcanvas-logo-fallback">Universal Sport Sovizzo</span>
                </div>

                <?php
                wp_nav_menu( array(
                    'theme_location' => 'primary',
                    'container'      => false,
                    'menu_class'     => 'nav-links',
                    'fallback_cb'    => 'wp_page_menu', 
                ) );
                ?>
            </div>
        </div>
    </nav>