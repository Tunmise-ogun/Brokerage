<?php
if ( ! defined( 'ABSPATH' ) ) exit;
get_header();
?>
<main id="primary" class="site-main bos-property-archive">
    <?php if ( function_exists( 'elementor_theme_do_location' ) && elementor_theme_do_location( 'archive' ) ) : ?>
    <?php else : ?>
        <header class="page-header"><h1>Properties</h1><p>Browse available homes, land, and commercial listings.</p></header>
        <?php echo do_shortcode( '[bos_property_list include_under_offer="1"]' ); ?>
    <?php endif; ?>
</main>
<?php get_footer(); ?>
