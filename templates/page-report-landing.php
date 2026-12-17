<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$plugin = BA_Plugin::instance();

get_header();
?>
<main id="primary" class="site-main ba-report-template">
	<?php echo $plugin->render_report_landing_shortcode(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</main>
<?php
get_footer();
