<?php
/**
 * Shared renderer for the Order Confirmation output.
 *
 * Single source of truth for turning a set of attributes (template, colors,
 * section visibility) plus a resolved order into the confirmation markup. Both
 * the Gutenberg block (build/render.php) and the Elementor widget route through
 * here so the two surfaces stay pixel-for-pixel identical and share the same
 * templates in includes/templates/.
 *
 * @package WC_Custom_Thank_You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WCCTY_Order_Confirmation_Renderer', false ) ) {
	return;
}

/**
 * Renders the Order Confirmation for the block and the Elementor widget.
 */
final class WCCTY_Order_Confirmation_Renderer {

	/**
	 * Base wrapper class the shared stylesheet is scoped to.
	 *
	 * The block editor generates this class automatically for the block (from the
	 * block name), and the SCSS in src/style.scss nests every rule under it. The
	 * Elementor widget has no such auto-generated class, so it must add this one
	 * to its wrapper for the shared CSS (build/style-index.css) to apply.
	 *
	 * @var string
	 */
	const STYLE_WRAPPER_CLASS = 'wp-block-wccty-block-wc-custom-thank-you';

	/**
	 * Templates that ship with the plugin. Whitelisted so the selected value is
	 * always safe to use inside a file path.
	 *
	 * @var string[]
	 */
	const ALLOWED_TEMPLATES = array( 'default', 'woocommerce', 'hero' );

	/**
	 * Section-visibility attributes and their defaults. Defaults keep every
	 * section visible so existing placements are unaffected.
	 *
	 * @var array<string,bool>
	 */
	const VISIBILITY_DEFAULTS = array(
		'showCustomerDetails'     => true,
		'showBillingAddress'      => true,
		'showShippingAddress'     => true,
		'showOrderNote'           => true,
		'showOrderItems'          => true,
		'showOrderTotals'         => true,
		'showPaymentMethod'       => true,
		'showPaymentInstructions' => true,
		'showDownloads'           => true,
		'showProductImages'       => true,
		'showSku'                 => false,
	);

	/**
	 * Map of CSS custom property to the attribute that supplies its value.
	 *
	 * @var array<string,string>
	 */
	const COLOR_MAP = array(
		'--wccty-accent-color'         => 'accentColor',
		'--wccty-accent-text-color'    => 'accentTextColor',
		'--wccty-section-bg'           => 'sectionBackgroundColor',
		'--wccty-payment-bg'           => 'paymentBackgroundColor',
		'--wccty-payment-border-color' => 'paymentBorderColor',
		'--wccty-payment-text-color'   => 'paymentTextColor',
	);

	/**
	 * Whether a real order confirmation has been rendered on this request.
	 *
	 * Lets WCCTY_Frontend detect the confirmation output (block or widget) and
	 * skip the legacy WooCommerce thank-you template to avoid duplicate details.
	 *
	 * @var bool
	 */
	private static $has_rendered_order = false;

	/**
	 * Whether the [wc_custom_thankyou] shortcode has output the confirmation on this request.
	 *
	 * @var bool
	 */
	private static $shortcode_rendered = false;

	/**
	 * Record that the shortcode has output the confirmation and run the thank-you hooks.
	 *
	 * @return void
	 */
	public static function mark_shortcode_rendered() {
		self::$shortcode_rendered = true;
	}

	/**
	 * Whether the shortcode has output the confirmation on this request.
	 *
	 * @return bool
	 */
	public static function has_rendered_shortcode() {
		return self::$shortcode_rendered;
	}

	/**
	 * Whether a real order confirmation has been rendered on this request.
	 *
	 * @return bool
	 */
	public static function has_rendered_order() {
		return self::$has_rendered_order;
	}

	/**
	 * Whether page content is being rendered for something other than display.
	 *
	 * SEO plugins render it in the document head to build a description, for example.
	 * The confirmation must stay out of that: it holds customer details, and its notices
	 * and thank-you hooks run only once, so the visible page would miss them.
	 *
	 * @return bool
	 */
	public static function is_background_render() {
		return doing_action( 'wp_head' ) || doing_filter( 'get_the_excerpt' );
	}

	/**
	 * Normalize the selected template to one of the whitelisted values.
	 *
	 * @param array $attributes Attributes bag.
	 * @return string
	 */
	public static function get_template( $attributes ) {
		$template = isset( $attributes['template'] ) ? sanitize_key( $attributes['template'] ) : 'default';

		if ( ! in_array( $template, self::ALLOWED_TEMPLATES, true ) ) {
			$template = 'default';
		}

		return $template;
	}

	/**
	 * Wrapper class for the selected template (e.g. "wccty-template-default").
	 *
	 * @param array $attributes Attributes bag.
	 * @return string
	 */
	public static function get_template_class( $attributes ) {
		return 'wccty-template-' . self::get_template( $attributes );
	}

	/**
	 * Sanitize a color value for use inside an inline CSS custom property.
	 *
	 * Accepts more than hex, because the editor's color picker stores theme-palette
	 * colors as CSS variables (e.g. Astra uses var(--ast-global-color-0)). Also
	 * allows rgb()/hsl() and named colors. Each value must match a single color
	 * token exactly, so it cannot inject extra declarations (no ; { } sneaks in).
	 *
	 * @param string $value Raw color value.
	 * @return string Sanitized value, or empty string when it is not a valid color.
	 */
	public static function sanitize_color( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		$hex = sanitize_hex_color( $value );
		if ( $hex ) {
			return $hex;
		}

		// Theme-palette CSS variable: var(--name) or var(--name, fallback).
		if ( preg_match( '/^var\(\s*--[A-Za-z0-9_-]+\s*(?:,\s*[^;{}()]+)?\)$/', $value ) ) {
			return $value;
		}

		// rgb()/rgba()/hsl()/hsla() with only numeric / percentage components.
		if ( preg_match( '/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.,%\/\s]+\)$/i', $value ) ) {
			return $value;
		}

		// Named color keyword (e.g. "rebeccapurple").
		if ( preg_match( '/^[A-Za-z]+$/', $value ) ) {
			return $value;
		}

		return '';
	}

	/**
	 * Build the inline style string of CSS custom properties for the wrapper.
	 *
	 * Only attributes the merchant has actually set are emitted, so the output
	 * never hardcodes default colors — the SCSS fallbacks (and the theme's
	 * styling) apply until overridden.
	 *
	 * @param array $attributes Attributes bag.
	 * @return string Style declarations (with trailing ";") or empty string.
	 */
	public static function build_color_style( $attributes ) {
		$style_parts = array();

		foreach ( self::COLOR_MAP as $css_var => $attribute_key ) {
			if ( empty( $attributes[ $attribute_key ] ) ) {
				continue;
			}

			$color_value = self::sanitize_color( $attributes[ $attribute_key ] );

			if ( '' !== $color_value ) {
				$style_parts[] = $css_var . ':' . $color_value;
			}
		}

		if ( empty( $style_parts ) ) {
			return '';
		}

		return implode( ';', $style_parts ) . ';';
	}

	/**
	 * Resolve the section-visibility flags, applying defaults for anything unset.
	 *
	 * @param array $attributes Attributes bag.
	 * @return array<string,bool>
	 */
	public static function get_visibility( $attributes ) {
		$show = array();

		foreach ( self::VISIBILITY_DEFAULTS as $key => $default ) {
			$show[ $key ] = isset( $attributes[ $key ] ) ? (bool) $attributes[ $key ] : $default;
		}

		return $show;
	}

	/**
	 * Render the Order Confirmation markup.
	 *
	 * @param array         $attributes         Attributes bag (template, colors, visibility, heroTitle).
	 * @param string        $inner_content      Pre-rendered custom content (block inner blocks); may be empty.
	 * @param string        $wrapper_attributes HTML attribute string for the outer element (class/style/id/etc.).
	 * @param WC_Order|null $order              Explicit order to render; when null, it is resolved from the request.
	 * @param bool          $is_preview         When true (e.g. Elementor editor) a missing order shows a hint, not an error.
	 * @return string
	 */
	public static function render( $attributes, $inner_content = '', $wrapper_attributes = '', $order = null, $is_preview = false ) {
		$attributes    = is_array( $attributes ) ? $attributes : array();
		$inner_content = (string) $inner_content;

		if ( ! $is_preview && self::is_background_render() ) {
			return '';
		}

		// A shortcode earlier on the page already showed the order, or the form asking the
		// visitor to identify themselves, so only the merchant's nested content is missing.
		if ( ! $is_preview && self::$shortcode_rendered ) {
			return self::render_nested_content_only( $inner_content, $wrapper_attributes );
		}

		// Check if WooCommerce is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return self::render_message(
				$wrapper_attributes,
				__( 'WooCommerce is not installed or activated. This block requires WooCommerce to function.', 'wc-custom-thank-you' )
			);
		}

		/*
		 * Resolve and validate the order for this request.
		 *
		 * Shared with the frontend (legacy template / shortcode) via
		 * WCCTY_Order_Resolver so order resolution and the security check stay
		 * consistent: a valid order requires a matching order key. An explicit
		 * order (used for editor previews) bypasses the request lookup.
		 */
		if ( ! $order instanceof WC_Order ) {
			$order = class_exists( 'WCCTY_Order_Resolver' ) ? WCCTY_Order_Resolver::get_order_from_request() : false;
		}

		// Check if order exists.
		if ( ! $order instanceof WC_Order ) {
			if ( $is_preview ) {
				return self::render_message(
					$wrapper_attributes,
					__( 'Order Confirmation — this area displays the customer\'s order details (items, totals, and addresses) on your Thank You page. There is no order to preview here yet.', 'wc-custom-thank-you' )
				);
			}

			$verification = class_exists( 'WCCTY_Order_Resolver' ) ? WCCTY_Order_Resolver::get_verification_markup() : '';

			if ( '' !== $verification ) {
				// Counts as the confirmation, so the form is not appended a second time.
				self::$has_rendered_order = true;

				return '<div ' . wp_kses_data( $wrapper_attributes ) . '>' . $verification . '</div>';
			}

			return self::render_message(
				$wrapper_attributes,
				__( 'No order found. Please complete a purchase to view order details.', 'wc-custom-thank-you' )
			);
		}

		// Signal real (non-preview) confirmation output so the frontend can avoid
		// duplicating the legacy WooCommerce thank-you template. Set before rendering,
		// because a shortcode in the hero heading can ask while the template runs.
		if ( ! $is_preview ) {
			self::$has_rendered_order = true;
		}

		return self::render_order( $attributes, $inner_content, $wrapper_attributes, $order, $is_preview );
	}

	/**
	 * Run WooCommerce's `woocommerce_before_thankyou` hook, once per request.
	 *
	 * WooCommerce fires it from checkout/thankyou.php, which this output replaces. Gateways
	 * use it to bring the order up to date, so it must run before the order is read.
	 *
	 * @param WC_Order $order Resolved order.
	 * @return string Output of the hooked callbacks.
	 */
	private static function run_before_thankyou( $order ) {
		// Also covers WooCommerce's own template, which the shortcode and automatic output use.
		if ( did_action( 'woocommerce_before_thankyou' ) ) {
			return '';
		}

		ob_start();

		/** This action is documented in woocommerce/templates/checkout/thankyou.php. */
		do_action( 'woocommerce_before_thankyou', $order->get_id() );

		return WCCTY_Shortcode_Guard::neutralize( trim( (string) ob_get_clean() ) );
	}

	/**
	 * The payment gateway's own thank-you output for this order, captured for the templates.
	 *
	 * WooCommerce's order-received surfaces fire `woocommerce_thankyou_{gateway}` and print
	 * whatever the gateway hooked onto it — bank details, a payment reference, a QR code. An
	 * on-hold order is not paid yet, so for offline gateways this is the most important thing
	 * on the page; the templates place it inside the confirmation layout rather than leaving
	 * it to be appended after the page content.
	 *
	 * The output is trusted exactly the way core treats it on the thank-you page and in the
	 * Order Confirmation block: markup from server-side callbacks plugins registered, not user
	 * input. It is not passed through kses, which would strip `data:` image URIs (inline QR
	 * codes) and any scripts a gateway legitimately adds.
	 *
	 * The hook always fires, once per request, even when the merchant hides the section:
	 * gateways also use it to confirm payments. WooCommerce's PayPal gateway does, for example.
	 *
	 * Take-once semantics: the first placement that shows the output consumes it, so a page with
	 * two confirmation placements (block and widget, say) prints the instructions once.
	 *
	 * @param WC_Order $order      Resolved order.
	 * @param bool     $is_preview Editor preview renders a placeholder and fire no hooks.
	 * @param bool     $show       Whether this placement shows the section.
	 * @return string
	 */
	private static function take_payment_instructions( $order, $is_preview, $show ) {
		if ( $is_preview ) {
			return ! $show ? '' : '<p class="wccty-payment-instructions__placeholder">' . esc_html__(
				'Payment instructions from the customer’s payment method — bank details, a payment reference, or a QR code — appear here while the order awaits payment.',
				'wc-custom-thank-you'
			) . '</p>';
		}

		static $output = null;

		if ( null === $output ) {
			$output         = '';
			$payment_method = (string) $order->get_payment_method();

			if ( '' !== $payment_method ) {
				ob_start();

				/** This action is documented in woocommerce/templates/checkout/thankyou.php. */
				do_action( 'woocommerce_thankyou_' . $payment_method, $order->get_id() );

				$output = trim( (string) ob_get_clean() );
			}
		}

		if ( ! $show ) {
			return '';
		}

		$instructions = $output;
		$output       = '';

		return $instructions;
	}

	/**
	 * Render just the merchant's nested content, when the order is already on the page.
	 *
	 * That content usually thanks the customer, so it is left out unless there is an order
	 * to show and its payment has not failed.
	 *
	 * @param string $inner_content      Pre-rendered nested content; may be empty.
	 * @param string $wrapper_attributes HTML attribute string for the outer element.
	 * @return string
	 */
	private static function render_nested_content_only( $inner_content, $wrapper_attributes ) {
		if ( '' === trim( $inner_content ) ) {
			return '';
		}

		$order = WCCTY_Order_Resolver::get_order_from_request();

		// Read it again: the hooks the shortcode ran may have changed the status.
		$order = $order ? wc_get_order( $order->get_id() ) : false;

		if ( ! $order instanceof WC_Order || $order->has_status( 'failed' ) ) {
			return '';
		}

		return '<div ' . wp_kses_data( $wrapper_attributes ) . '><div class="wccty-custom-content">' . $inner_content . '</div></div>';
	}

	/**
	 * Render a wrapped, single-message notice (error / preview hint).
	 *
	 * @param string $wrapper_attributes HTML attribute string for the outer element.
	 * @param string $message            Message text.
	 * @return string
	 */
	private static function render_message( $wrapper_attributes, $message ) {
		ob_start();
		?>
		<div <?php echo wp_kses_data( $wrapper_attributes ); ?>>
			<div class="order-confirmation-error">
				<p><?php echo esc_html( $message ); ?></p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Assemble the display data and render the selected template partial.
	 *
	 * @param array    $attributes         Attributes bag.
	 * @param string   $inner_content      Pre-rendered custom content; may be empty.
	 * @param string   $wrapper_attributes HTML attribute string for the outer element.
	 * @param WC_Order $order              Resolved order.
	 * @param bool     $is_preview         Whether this is an editor preview render.
	 * @return string
	 */
	private static function render_order( $attributes, $inner_content, $wrapper_attributes, $order, $is_preview = false ) {
		// Template partials read these $wccty_* variables from the local scope.
		$wccty_attributes    = $attributes;
		$wccty_inner_content = $inner_content;
		$wccty_template      = self::get_template( $attributes );
		$wccty_order         = $order;

		// Section visibility. block.json / the widget controls supply the same defaults.
		$wccty_show = self::get_visibility( $attributes );

		// Same order as WooCommerce: this hook runs before the gateway's own.
		$wccty_before_thankyou = $is_preview ? '' : self::run_before_thankyou( $order );

		// Gateway payment instructions, rendered inside the layout by each template.
		$wccty_payment_instructions = self::take_payment_instructions( $order, $is_preview, $wccty_show['showPaymentInstructions'] );

		// The hooks may have updated the order or confirmed its payment, so read the order again.
		if ( ! $is_preview ) {
			$wccty_current_order = wc_get_order( $order->get_id() );

			if ( $wccty_current_order instanceof WC_Order ) {
				$wccty_order = $wccty_current_order;
			}
		}

		// The editor preview uses a real order, but should show the normal layout.
		$wccty_is_failed = ! $is_preview && $wccty_order->has_status( 'failed' );

		/*
		 * Assemble the display data. Gathering lives in WCCTY_Order_Presenter (and is
		 * filterable via `wccty_order_confirmation_data`), so the templates stay focused
		 * on presentation.
		 */
		$wccty_data             = WCCTY_Order_Presenter::get_data( $wccty_order );
		$wccty_order_data       = $wccty_data['order'];
		$wccty_billing_address  = $wccty_data['billing'];
		$wccty_shipping_address = $wccty_data['shipping'];
		$wccty_items            = $wccty_data['items'];
		$wccty_order_totals     = $wccty_data['totals'];
		$wccty_downloads        = isset( $wccty_data['downloads'] ) && is_array( $wccty_data['downloads'] ) ? $wccty_data['downloads'] : array();

		// Derived section visibility.
		$wccty_show_addresses = $wccty_show['showBillingAddress'] || $wccty_show['showShippingAddress'];
		$wccty_show_details   = $wccty_show['showCustomerDetails'] || $wccty_show_addresses;

		// Presentation-ready order items, shared by every template.
		$wccty_items_display = WCCTY_Order_Presenter::get_items_display(
			$wccty_order,
			$wccty_show['showProductImages'],
			$wccty_show['showSku']
		);

		// Formatted order date, shared by every template.
		$wccty_date_format = get_option( 'date_format' );
		if ( ! is_string( $wccty_date_format ) || '' === $wccty_date_format ) {
			$wccty_date_format = 'F j, Y';
		}

		$wccty_order_date = '';
		if ( $wccty_order_data['date_created'] instanceof WC_DateTime ) {
			$wccty_order_date = $wccty_order_data['date_created']->date_i18n( $wccty_date_format );
		}
		if ( '' === $wccty_order_date ) {
			$wccty_order_date = __( 'N/A', 'wc-custom-thank-you' );
		}

		// Locate the selected template partial (whitelisted above; fall back to default).
		$wccty_template_file = defined( 'WC_CUSTOM_THANKYOU_PATH' )
			? WC_CUSTOM_THANKYOU_PATH . 'includes/templates/' . $wccty_template . '.php'
			: '';

		if ( ! $wccty_template_file || ! is_readable( $wccty_template_file ) ) {
			$wccty_template_file = defined( 'WC_CUSTOM_THANKYOU_PATH' )
				? WC_CUSTOM_THANKYOU_PATH . 'includes/templates/default.php'
				: '';
		}

		// Guard the whole template, not single fields, so every order-derived value and any
		// gateway output is covered. Inner content stays outside: it is merchant-authored,
		// and shortcodes in it are expected to run.
		$wccty_confirmation = '';
		if ( $wccty_template_file && is_readable( $wccty_template_file ) ) {
			ob_start();

			if ( $wccty_is_failed ) {
				require WC_CUSTOM_THANKYOU_PATH . 'includes/templates/payment-failed.php';
			}

			require $wccty_template_file;
			$wccty_confirmation = WCCTY_Shortcode_Guard::neutralize( (string) ob_get_clean() );
		}

		ob_start();
		?>
		<div <?php echo wp_kses_data( $wrapper_attributes ); ?>>
			<?php // The merchant's nested content thanks the customer for the order, so it is left out when the payment failed. ?>
			<?php if ( ! $wccty_is_failed && '' !== trim( $wccty_inner_content ) ) : ?>
				<?php
				/*
				 * Merchant-authored nested blocks (headings, buttons, upsells, patterns, etc.).
				 * Already rendered and sanitized by the block editor / core, so it is output as-is.
				 */
				?>
				<div class="wccty-custom-content">
					<?php echo $wccty_inner_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Inner block content is rendered and escaped by WordPress core. ?>
				</div>
			<?php endif; ?>

			<?php echo $wccty_before_thankyou; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook output, printed as WooCommerce prints it. ?>

			<?php echo $wccty_confirmation; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template partials escape their own output. ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
