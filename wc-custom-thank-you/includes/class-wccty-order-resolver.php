<?php
/**
 * Order resolution and validation.
 *
 * Single source of truth for turning the current request into a validated
 * WC_Order. Both the frontend (legacy template / shortcode) and the Order
 * Confirmation block route through this helper so order resolution and the
 * security check stay consistent.
 *
 * @package WC_Custom_Thank_You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WCCTY_Order_Resolver', false ) ) {
	return;
}

/**
 * Resolves and validates the WooCommerce order for the current request.
 */
final class WCCTY_Order_Resolver {

	/**
	 * Request parameters that are never carried over to another URL.
	 *
	 * @var string[]
	 */
	const EXCLUDED_PARAMETERS = array( 'order', 'key', 'add-to-cart', 'remove_coupon', 'remove_item', 'undo_item', 'wc-ajax' );

	/**
	 * Order the request has a valid key for, but whose customer has not been verified.
	 *
	 * @var WC_Order|null
	 */
	private static $unverified_order = null;

	/**
	 * How the visitor must identify themselves: 'login', 'email', or '' when they need not.
	 *
	 * @var string
	 */
	private static $verification_type = '';

	/**
	 * Resolve and validate the order for the current request.
	 *
	 * Returns a valid WC_Order only when the request carries an order key that
	 * matches the resolved order, and the visitor passes the same identity checks
	 * WooCommerce applies to its order-received page. The result is memoized for the whole request.
	 *
	 * @return WC_Order|false
	 */
	public static function get_order_from_request() {
		static $resolved = false;
		static $order    = false;

		if ( $resolved ) {
			return $order;
		}

		$resolved = true;

		if ( ! function_exists( 'wc_get_order' ) ) {
			$order = false;
			return $order;
		}

		$order_id  = self::get_order_id_from_request();
		$order_key = self::get_order_key_from_request();

		// Derive the ID from the key when the request only carries a key.
		if ( ! $order_id && '' !== $order_key && function_exists( 'wc_get_order_id_by_order_key' ) ) {
			$order_id = absint( wc_get_order_id_by_order_key( $order_key ) );
		}

		// Apply the same filters WooCommerce core applies on its thank you page.
		$order_id  = absint( apply_filters( 'woocommerce_thankyou_order_id', $order_id ) );
		$order_key = wc_clean( apply_filters( 'woocommerce_thankyou_order_key', $order_key ) );

		if ( $order_id <= 0 || ! is_string( $order_key ) || '' === $order_key ) {
			$order = false;
			return $order;
		}

		$maybe_order = wc_get_order( $order_id );

		// Require a valid order whose key matches (timing-safe comparison).
		if (
			$maybe_order instanceof WC_Order
			&& $maybe_order->get_id() === $order_id
			&& hash_equals( (string) $maybe_order->get_order_key(), (string) $order_key )
		) {
			self::$verification_type = self::get_required_verification( $maybe_order );

			if ( '' !== self::$verification_type ) {
				self::$unverified_order = $maybe_order;
			} else {
				$order = $maybe_order;
			}
		}

		return $order;
	}

	/**
	 * Whether the request is about an order.
	 *
	 * True for any request with both an order ID and a key, even when they do not match, as
	 * WooCommerce then shows its general message. With a key alone, the key must belong to an
	 * order, because other features use a `key` parameter too.
	 *
	 * @return bool
	 */
	public static function request_has_order() {
		if ( '' === self::get_order_key_from_request() ) {
			return false;
		}

		return self::get_order_id_from_request() > 0
			|| false !== self::get_order_from_request()
			|| null !== self::$unverified_order;
	}

	/**
	 * How the visitor must identify themselves before seeing the order.
	 *
	 * An order key alone is not enough: links leak through browser history, referrers and
	 * forwarded messages. This mirrors WC_Shortcode_Checkout::order_received(), including
	 * its filters, so a store's existing customizations also apply here.
	 *
	 * @param WC_Order $order Order whose key has already been validated.
	 * @return string 'login', 'email', or an empty string when the order can be shown.
	 */
	private static function get_required_verification( $order ) {
		if ( current_user_can( 'read_private_shop_orders' ) ) {
			return '';
		}

		$customer_id = (int) $order->get_customer_id();

		if ( $customer_id && get_current_user_id() === $customer_id ) {
			return '';
		}

		/** This filter is documented in woocommerce/includes/shortcodes/class-wc-shortcode-checkout.php. */
		if ( $customer_id && apply_filters( 'woocommerce_order_received_verify_known_shoppers', true ) ) {
			return 'login';
		}

		$billing_email = (string) $order->get_billing_email();

		// Without a billing email there is nothing to verify against.
		if ( '' === $billing_email ) {
			return '';
		}

		/** This filter is documented in woocommerce/src/Internal/Utilities/Users.php. */
		$grace_period = (int) apply_filters( 'woocommerce_order_email_verification_grace_period', 10 * MINUTE_IN_SECONDS, $order, 'order-received' );
		$date_created = $order->get_date_created();

		if ( $date_created instanceof WC_DateTime && time() - $date_created->getTimestamp() <= $grace_period ) {
			return '';
		}

		$customer      = WC()->session ? WC()->session->get( 'customer' ) : null;
		$session_email = is_array( $customer ) && isset( $customer['email'] ) ? (string) $customer['email'] : '';
		$required      = 0 !== strcasecmp( $session_email, $billing_email ) && 0 !== strcasecmp( self::get_submitted_email(), $billing_email );

		/** This filter is documented in woocommerce/src/Internal/Utilities/Users.php. */
		return apply_filters( 'woocommerce_order_email_verification_required', $required, $order, 'order-received' ) ? 'email' : '';
	}

	/**
	 * Email address submitted through WooCommerce's verification form.
	 *
	 * @return string Empty string unless the form was submitted with a valid nonce.
	 */
	private static function get_submitted_email() {
		if ( ! isset( $_POST['email'], $_POST['check_submission'] ) || ! is_string( $_POST['email'] ) || ! is_string( $_POST['check_submission'] ) ) {
			return '';
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['check_submission'] ) ), 'wc_verify_email' ) ) {
			return '';
		}

		return sanitize_email( wp_unslash( $_POST['email'] ) );
	}

	/**
	 * URL showing an order on the given page, keeping what the payment gateway sent back.
	 *
	 * @param string $page_url  Page URL.
	 * @param int    $order_id  Order ID.
	 * @param string $order_key Order key.
	 * @return string
	 */
	public static function get_order_url( $page_url, $order_id, $order_key ) {
		return self::add_return_parameters(
			add_query_arg(
				array(
					'order' => $order_id,
					'key'   => $order_key,
				),
				$page_url
			)
		);
	}

	/**
	 * Add the current request's extra parameters, such as a gateway's transaction ID.
	 *
	 * Gateways read these on the thank-you hooks. WordPress's own query variables are left
	 * out because they decide which page is displayed, and WooCommerce's cart actions
	 * because they would run again.
	 *
	 * @param string $url URL that already has a query string.
	 * @return string
	 */
	private static function add_return_parameters( $url ) {
		global $wp;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passed on unchanged and URL-encoded, never used here.
		$parameters = array_diff_key( wp_unslash( $_GET ), array_flip( $wp->public_query_vars ), array_flip( self::EXCLUDED_PARAMETERS ) );

		if ( empty( $parameters ) ) {
			return $url;
		}

		// Parameters belong before any fragment, which browsers do not send.
		$parts = explode( '#', $url, 2 );

		// Unlike add_query_arg(), this also encodes the parameter names.
		$parts[0] .= '&' . http_build_query( $parameters, '', '&', PHP_QUERY_RFC3986 );

		return implode( '#', $parts );
	}

	/**
	 * Form the visitor must complete before the requested order can be shown.
	 *
	 * @return string Form markup, or an empty string when no verification is pending.
	 */
	public static function get_verification_markup() {
		self::get_order_from_request();

		$order = self::$unverified_order;

		if ( null === $order ) {
			return '';
		}

		$url       = $order->get_checkout_order_received_url();
		$permalink = is_singular() ? get_permalink( get_queried_object_id() ) : false;

		// Return to the page being viewed, unless it is WooCommerce's own endpoint.
		if ( $permalink && ! is_wc_endpoint_url( 'order-received' ) ) {
			$url = self::get_order_url( $permalink, $order->get_id(), $order->get_order_key() );
		} else {
			$url = self::add_return_parameters( $url );
		}

		ob_start();

		echo '<div class="woocommerce">';

		if ( 'login' === self::$verification_type && is_user_logged_in() ) {
			// WooCommerce's login form prints nothing for a visitor who is already logged in.
			wc_print_notice(
				sprintf(
					/* translators: 1: opening logout link, 2: closing logout link. */
					esc_html__( 'This order belongs to a different account. %1$sLog out%2$s, then log in to that account to view it.', 'wc-custom-thank-you' ),
					'<a href="' . esc_url( wp_logout_url( $url ) ) . '">',
					'</a>'
				),
				'notice'
			);
		} elseif ( 'login' === self::$verification_type ) {
			// Includes the reason when a login attempt has just failed.
			wc_print_notices();
			wc_print_notice( esc_html__( 'Please log in to your account to view this order.', 'wc-custom-thank-you' ), 'notice' );
			woocommerce_login_form( array( 'redirect' => $url ) );
		} else {
			wc_get_template(
				'checkout/form-verify-email.php',
				array(
					'failed_submission' => ! empty( $_POST['email'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only selects an error message.
					'verify_url'        => $url,
				)
			);
		}

		echo '</div>';

		return WCCTY_Shortcode_Guard::neutralize( (string) ob_get_clean() );
	}

	/**
	 * Get the sanitized order ID from the request.
	 *
	 * Checks the custom Thank You page parameter (`order`) first, then the core
	 * order-received endpoint (query var and query string), so the same helper
	 * works whether the request lands on the custom page or the WC endpoint.
	 *
	 * @return int
	 */
	public static function get_order_id_from_request() {
		$order_id = filter_input(
			INPUT_GET,
			'order',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
				),
			)
		);

		if ( is_int( $order_id ) && $order_id > 0 ) {
			return $order_id;
		}

		if ( function_exists( 'get_query_var' ) ) {
			$order_received = absint( get_query_var( 'order-received' ) );

			if ( $order_received > 0 ) {
				return $order_received;
			}
		}

		global $wp;

		if ( isset( $wp->query_vars['order-received'] ) ) {
			$order_received = absint( $wp->query_vars['order-received'] );

			if ( $order_received > 0 ) {
				return $order_received;
			}
		}

		$order_received_get = filter_input(
			INPUT_GET,
			'order-received',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
				),
			)
		);

		if ( is_int( $order_received_get ) && $order_received_get > 0 ) {
			return $order_received_get;
		}

		return 0;
	}

	/**
	 * Get the sanitized, format-validated order key from the request.
	 *
	 * @return string
	 */
	public static function get_order_key_from_request() {
		$order_key = filter_input( INPUT_GET, 'key', FILTER_UNSAFE_RAW );

		if ( ! is_string( $order_key ) || '' === $order_key ) {
			return '';
		}

		$order_key = sanitize_text_field( $order_key );

		if ( '' === $order_key ) {
			return '';
		}

		// Only allow the characters used by WooCommerce order keys.
		if ( 64 < strlen( $order_key ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $order_key ) ) {
			return '';
		}

		return $order_key;
	}
}
