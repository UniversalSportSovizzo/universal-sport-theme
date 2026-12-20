<?php get_header(); ?>

<main id="contenuto-principale" class="container">
    <?php while ( have_posts() ) : the_post(); ?>
        
        <header class="page-header">
            <h1 class="page-title"><?php the_title(); ?></h1>
            <div class="title-underline"></div>
        </header>

        <article class="page-content">
            <div class="entry-content">
                <?php the_content(); ?>
            </div>
        </article>

    <?php endwhile; ?>
</main>

<?php get_footer(); ?>
