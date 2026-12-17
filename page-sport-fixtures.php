<?php
/* Template Name: Sport: Prossime Partite */
get_header();
?>

<main id="contenuto-principale" class="container page-content uss-sport-page">
	<?php
	while ( have_posts() ) :
		the_post();
		if ( function_exists( 'uss_sport_render_page' ) ) {
			uss_sport_render_page( 'fixtures' );
		}
	endwhile;
	?>
</main>

<?php get_footer(); ?>
