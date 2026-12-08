<?php
/**
 * Rentals listed in a rental email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/rentpilot-rental-items.php.
 *
 * @package RentPilot\Templates
 * @version 1.0.0
 *
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals Rentals.
 * @var string[]                                                            $columns Time columns to show: pickup, return.
 */

defined( 'ABSPATH' ) || exit;
?>
<div style="margin-bottom: 24px;">
	<table class="td font-family" cellspacing="0" cellpadding="6" style="width: 100%;" border="1">
		<thead>
			<tr>
				<th class="td text-align-left" scope="col"><?php esc_html_e( 'Product', 'rentpilot' ); ?></th>
				<th class="td text-align-left" scope="col"><?php esc_html_e( 'Quantity', 'rentpilot' ); ?></th>
				<?php if ( in_array( 'pickup', $columns, true ) ) : ?>
					<th class="td text-align-left" scope="col"><?php esc_html_e( 'Pickup', 'rentpilot' ); ?></th>
				<?php endif; ?>
				<?php if ( in_array( 'return', $columns, true ) ) : ?>
					<th class="td text-align-left" scope="col"><?php esc_html_e( 'Return', 'rentpilot' ); ?></th>
				<?php endif; ?>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rentals as $rentpilot_rental ) : ?>
				<tr>
					<td class="td text-align-left"><?php echo esc_html( $rentpilot_rental['name'] ); ?></td>
					<td class="td text-align-left"><?php echo esc_html( (string) $rentpilot_rental['qty'] ); ?></td>
					<?php if ( in_array( 'pickup', $columns, true ) ) : ?>
						<td class="td text-align-left"><?php echo esc_html( $rentpilot_rental['pickup'] ); ?></td>
					<?php endif; ?>
					<?php if ( in_array( 'return', $columns, true ) ) : ?>
						<td class="td text-align-left"><?php echo esc_html( $rentpilot_rental['return'] ); ?></td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
