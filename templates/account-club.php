<?php
/**
 * Content of the "Introduce friends" account page.
 *
 * Included by WCCC_Account_Page::render() with these variables:
 * $enabled, $message, $link, $link_gated, $stats, $rows, $statuses, $show_form,
 * $form_message, $rewards.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wccc-club">

	<?php if ( ! $enabled ) : ?>
		<p class="woocommerce-info wccc-off"><?php echo esc_html( $message ); ?></p>
	<?php endif; ?>

	<?php if ( $enabled ) : ?>

		<div class="wccc-box wccc-link-box">
			<h2><?php esc_html_e( 'Your invitation link', 'wc-customer-club' ); ?></h2>
			<p class="wccc-help">
				<?php
				printf(
					/* translators: 1: referrer reward, 2: invited friend's gift */
					esc_html__( 'When a friend registers through your link and their first order is completed, %1$s is added to your wallet and %2$s to your friend\'s wallet.', 'wc-customer-club' ),
					esc_html( $rewards['referrer'] ),
					esc_html( $rewards['invitee'] )
				);
				?>
			</p>
			<p class="wccc-help">
				<?php
				printf(
					/* translators: 1: minimum order amount, 2: order status, 3: number of days */
					esc_html__( 'The first order must be at least %1$s and reach the status "%2$s" within %3$s days of registration.', 'wc-customer-club' ),
					esc_html( $rewards['minimum'] ),
					esc_html( $rewards['status'] ),
					esc_html( number_format_i18n( $rewards['days'] ) )
				);
				?>
			</p>
			<?php if ( '' !== $link ) : ?>
				<div class="wccc-link-row">
					<input type="text" class="wccc-link-input" id="wccc-link" value="<?php echo esc_url( $link ); ?>" readonly />
					<button type="button" class="button wccc-copy" data-target="#wccc-link"><?php esc_html_e( 'Copy link', 'wc-customer-club' ); ?></button>
					<button type="button" class="button wccc-share" data-target="#wccc-link" hidden><?php esc_html_e( 'Share', 'wc-customer-club' ); ?></button>
				</div>
				<p class="wccc-feedback" role="status" aria-live="polite"></p>
			<?php elseif ( $link_gated ) : ?>
				<p class="woocommerce-info wccc-gated">
					<?php
					printf(
						/* translators: %s: order status that counts as a purchase */
						esc_html__( 'Your invitation link will appear here as soon as your first order reaches the status "%s". Until then it is not issued yet. After your first purchase, come back to this page.', 'wc-customer-club' ),
						esc_html( $rewards['status'] )
					);
					?>
				</p>
			<?php else : ?>
				<p class="woocommerce-error"><?php esc_html_e( 'Your invitation link could not be created. Please contact the store.', 'wc-customer-club' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="wccc-stats">
			<div class="wccc-stat">
				<span class="wccc-stat-number"><?php echo esc_html( number_format_i18n( (int) $stats['total'] ) ); ?></span>
				<span class="wccc-stat-label"><?php esc_html_e( 'Friends introduced', 'wc-customer-club' ); ?></span>
			</div>
			<div class="wccc-stat">
				<span class="wccc-stat-number"><?php echo esc_html( number_format_i18n( (int) $stats['pending'] ) ); ?></span>
				<span class="wccc-stat-label"><?php esc_html_e( 'Waiting for first purchase', 'wc-customer-club' ); ?></span>
			</div>
			<div class="wccc-stat">
				<span class="wccc-stat-number"><?php echo esc_html( WCCC_Format::price( $stats['earned'] ) ); ?></span>
				<span class="wccc-stat-label"><?php esc_html_e( 'Rewards received', 'wc-customer-club' ); ?></span>
			</div>
		</div>

		<?php if ( $show_form ) : ?>
			<div class="wccc-box">
				<h2><?php esc_html_e( 'Were you introduced by a friend?', 'wc-customer-club' ); ?></h2>
				<p class="wccc-help"><?php esc_html_e( 'If you did not register through an invitation link, enter your friend\'s code here before your first order.', 'wc-customer-club' ); ?></p>
				<p class="wccc-help wccc-once-warning">
					<strong><?php esc_html_e( 'Important: the referrer can be entered only once and can never be changed or removed afterwards. Please check the code carefully before saving. If it is wrong, the store can correct it only in special cases.', 'wc-customer-club' ); ?></strong>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wccc-manual-form">
					<input type="hidden" name="action" value="wccc_set_referrer" />
					<?php wp_nonce_field( 'wccc_set_referrer', 'wccc_nonce' ); ?>
					<p class="wccc-link-row">
						<label class="screen-reader-text" for="wccc-referrer"><?php esc_html_e( 'Referrer code or link', 'wc-customer-club' ); ?></label>
						<input type="text" id="wccc-referrer" name="wccc_referrer" class="wccc-link-input" value="" autocomplete="off" />
						<button type="submit" class="button"><?php esc_html_e( 'Save', 'wc-customer-club' ); ?></button>
					</p>
				</form>
			</div>
		<?php elseif ( '' !== $form_message ) : ?>
			<p class="woocommerce-info"><?php echo esc_html( $form_message ); ?></p>
		<?php endif; ?>

		<?php if ( $rows ) : ?>
			<div class="wccc-box">
				<h2><?php esc_html_e( 'Your friends', 'wc-customer-club' ); ?></h2>
				<div class="wccc-table-wrap">
					<table class="wccc-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Friend', 'wc-customer-club' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'wc-customer-club' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Your reward', 'wc-customer-club' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $rows as $row ) : ?>
								<?php
								$friend = get_userdata( (int) $row->invitee_id );
								$label  = isset( $statuses[ $row->status ] ) ? $statuses[ $row->status ] : $row->status;
								?>
								<tr>
									<td data-label="<?php esc_attr_e( 'Friend', 'wc-customer-club' ); ?>"><?php echo esc_html( $friend ? WCCC_Format::masked_name( $friend ) : __( 'Customer', 'wc-customer-club' ) ); ?></td>
									<td data-label="<?php esc_attr_e( 'Status', 'wc-customer-club' ); ?>"><?php echo esc_html( $label ); ?></td>
									<td data-label="<?php esc_attr_e( 'Your reward', 'wc-customer-club' ); ?>"><?php echo esc_html( (int) $row->referrer_paid ? WCCC_Format::price( $row->referrer_amount ) : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		<?php endif; ?>

	<?php endif; ?>
</div>
