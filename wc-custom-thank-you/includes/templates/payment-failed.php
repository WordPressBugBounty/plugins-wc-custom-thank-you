<?php
/**
 * Order Confirmation block — notice shown above every layout when the payment failed.
 *
 * Rendered by WCCTY_Order_Confirmation_Renderer, which provides $wccty_order.
 *
 * @package WC_Custom_Thank_You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wccty_failed_default = __( 'Your payment could not be processed, so this order is not complete. Please try again.', 'wc-custom-thank-you' );

/** This filter is documented in woocommerce/templates/checkout/thankyou.php. */
$wccty_failed_text = apply_filters( 'woocommerce_thankyou_order_failed_text', $wccty_failed_default, $wccty_order );
$wccty_failed_text = is_string( $wccty_failed_text ) ? $wccty_failed_text : $wccty_failed_default;

?>
<div class="wccty-payment-failed" role="alert">
	<p class="woocommerce-thankyou-order-failed"><?php echo wp_kses_post( $wccty_failed_text ); ?></p>
	<?php if ( $wccty_order->needs_payment() ) : ?>
		<p class="woocommerce-thankyou-order-failed-actions">
			<a class="<?php echo esc_attr( 'button pay ' . wc_wp_theme_get_element_class_name( 'button' ) ); ?>" href="<?php echo esc_url( $wccty_order->get_checkout_payment_url() ); ?>"><?php esc_html_e( 'Pay for this order', 'wc-custom-thank-you' ); ?></a>
		</p>
	<?php endif; ?>
</div>
