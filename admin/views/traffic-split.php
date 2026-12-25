<?php
/**
 * RG-4: split traffic between tests on one page.
 *
 * Variables: $post_id, $cfg, $error, $rwgc_nav_current.
 *
 * @package ReactWooGeoOptimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$rwgo_ok      = is_array( $cfg ) && ! empty( $cfg['experiment_key'] ) && current_user_can( 'edit_post', (int) $post_id );
$rwgo_group   = $rwgo_ok ? RWGO_Stacking_Admin::page_group( (int) $post_id, $cfg ) : array();
$rwgo_paid    = RWGO_Stacking::stacking_allowed();
$rwgo_layer   = null;
foreach ( $rwgo_group as $rwgo_g ) {
	if ( ! empty( $rwgo_g['cfg']['layer'] ) ) {
		$rwgo_layer = RWGO_Layers::get( (string) $rwgo_g['cfg']['layer'] );
		break;
	}
}
$rwgo_current = array();
if ( null !== $rwgo_layer ) {
	foreach ( $rwgo_layer['allocations'] as $rwgo_a ) {
		$rwgo_current[ $rwgo_a['key'] ] = (int) $rwgo_a['share'];
	}
}
$rwgo_suggest = array();
foreach ( RWGO_Layers::suggest( wp_list_pluck( $rwgo_group, 'key' ) ) as $rwgo_a ) {
	$rwgo_suggest[ $rwgo_a['key'] ] = (int) $rwgo_a['share'];
}
$rwgo_errors = array(
	'allocation_not_confirmed' => __( 'Tick the box to confirm the split. Nothing has changed yet.', 'reactwoo-geo-optimise' ),
	'allocation_invalid'       => __( 'The shares must be whole numbers from 1 to 100, and add up to 100 or less.', 'reactwoo-geo-optimise' ),
	'test_in_other_layer'      => __( 'One of these tests already shares traffic with a different page. End or pause it first.', 'reactwoo-geo-optimise' ),
	'plan'                     => __( 'Running two tests on one page needs a paid Geo Optimise plan.', 'reactwoo-geo-optimise' ),
);
?>
<div class="wrap rwgc-wrap rwgc-suite rwgo-wrap rwgo-wrap--traffic-split">
	<h1><?php esc_html_e( 'Split visitors between tests on this page', 'reactwoo-geo-optimise' ); ?></h1>
	<?php RWGO_Admin::render_inner_nav( $rwgc_nav_current ); ?>

	<?php if ( ! $rwgo_ok ) : ?>
		<div class="rwgc-card"><p><?php esc_html_e( 'This test could not be loaded or you do not have permission.', 'reactwoo-geo-optimise' ); ?></p></div>
	<?php else : ?>
		<?php if ( '' !== $error && isset( $rwgo_errors[ $error ] ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $rwgo_errors[ $error ] ); ?></p></div>
		<?php endif; ?>

		<div class="rwgo-card rwgo-section">
			<p class="rwgo-section__lead">
				<?php
				/* translators: %s: page title */
				echo esc_html( sprintf( __( 'More than one test changes "%s". If one visitor saw both, neither result could be trusted, so each visitor takes part in one of them only. Choose how many visitors each test gets.', 'reactwoo-geo-optimise' ), get_the_title( (int) ( $cfg['source_page_id'] ?? 0 ) ) ) );
				?>
			</p>

			<?php if ( ! $rwgo_paid ) : ?>
				<p><?php echo esc_html( $rwgo_errors['plan'] ); ?></p>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rwgo-tests' ) ); ?>"><?php esc_html_e( 'Back to tests', 'reactwoo-geo-optimise' ); ?></a></p>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rwgo-split-form">
				<input type="hidden" name="action" value="rwgo_traffic_split" />
				<input type="hidden" name="rwgo_experiment_id" value="<?php echo (int) $post_id; ?>" />
				<?php wp_nonce_field( RWGO_Stacking_Admin::NONCE ); ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Test', 'reactwoo-geo-optimise' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'reactwoo-geo-optimise' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Share of visitors', 'reactwoo-geo-optimise' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $rwgo_group as $rwgo_g ) : ?>
						<?php $rwgo_val = $rwgo_current[ $rwgo_g['key'] ] ?? $rwgo_suggest[ $rwgo_g['key'] ] ?? 0; ?>
						<tr>
							<td><label for="rwgo-share-<?php echo esc_attr( $rwgo_g['key'] ); ?>"><?php echo esc_html( $rwgo_g['title'] ); ?></label></td>
							<td><?php echo esc_html( 'active' === ( $rwgo_g['cfg']['status'] ?? '' ) ? __( 'Running', 'reactwoo-geo-optimise' ) : __( 'Not started', 'reactwoo-geo-optimise' ) ); ?></td>
							<td>
								<input type="number" min="0" max="100" step="1" class="small-text rwgo-split-share" id="rwgo-share-<?php echo esc_attr( $rwgo_g['key'] ); ?>" name="rwgo_share[<?php echo esc_attr( $rwgo_g['key'] ); ?>]" value="<?php echo (int) $rwgo_val; ?>" /> %
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<th scope="row" colspan="2"><?php esc_html_e( 'Not in any test (see the original page)', 'reactwoo-geo-optimise' ); ?></th>
							<td><output class="rwgo-split-holdout" aria-live="polite"></output></td>
						</tr>
					</tfoot>
				</table>
				<p class="description"><?php esc_html_e( 'Set a test to 0% to leave it out; it will be paused. Fewer visitors per test means each takes longer to reach a result.', 'reactwoo-geo-optimise' ); ?></p>

				<h2 class="rwgo-section__title"><?php esc_html_e( 'What happens when you confirm', 'reactwoo-geo-optimise' ); ?></h2>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'Each visitor takes part in one of these tests at most, using the shares above.', 'reactwoo-geo-optimise' ); ?></li>
					<li><?php esc_html_e( 'Returning visitors stay in the same test as long as the shares do not change.', 'reactwoo-geo-optimise' ); ?></li>
					<li><?php esc_html_e( 'Results for these tests start again from now. Earlier results stay in the reports, but are not used to pick a winner, because visitors were split differently before.', 'reactwoo-geo-optimise' ); ?></li>
					<li><?php esc_html_e( 'Changing the shares later restarts the results again.', 'reactwoo-geo-optimise' ); ?></li>
				</ul>
				<p>
					<label><input type="checkbox" name="rwgo_confirm_split" value="1" required /> <?php esc_html_e( 'I understand, and want to use this split.', 'reactwoo-geo-optimise' ); ?></label>
				</p>
				<p><button type="submit" class="button button-primary rwgo-btn rwgo-btn--primary"><?php esc_html_e( 'Confirm split and start', 'reactwoo-geo-optimise' ); ?></button>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rwgo-tests' ) ); ?>"><?php esc_html_e( 'Cancel', 'reactwoo-geo-optimise' ); ?></a></p>
			</form>
			<script>
			( function () {
				var form = document.querySelector( '.rwgo-split-form' );
				if ( ! form ) { return; }
				var out = form.querySelector( '.rwgo-split-holdout' );
				function update() {
					var total = 0;
					form.querySelectorAll( '.rwgo-split-share' ).forEach( function ( el ) { total += Math.max( 0, parseInt( el.value, 10 ) || 0 ); } );
					out.textContent = total > 100 ? <?php echo wp_json_encode( __( 'Over 100% — reduce a share', 'reactwoo-geo-optimise' ) ); ?> : ( 100 - total ) + '%';
				}
				form.addEventListener( 'input', update );
				update();
			}() );
			</script>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>
