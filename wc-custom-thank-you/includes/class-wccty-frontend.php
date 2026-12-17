<?php
/**
 * Frontend functionality (redirect + content rendering).
 *
 * @package WC_Custom_Thank_You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WCCTY_Frontend', false ) ) {
	return;
}

/**
 * Frontend hooks for the custom Thank You page.
 */
final class WCCTY_Frontend {

	/**
	 * Option name storing the page ID.
	 *
	 * @var string
	 */
	const OPTION_PAGE_ID = 'woocommerce_custom_thankyou_page_id';

	/**
	 * WooCommerce's confirmation for this request, kept so its hooks run only once.
	 *
	 * @var string|null
	 */
	private $thankyou_markup = null;

	/**
	 * Mark where that confirmation starts and ends, to find repeats in the page content.
	 *
	 * @var string
	 */
	const MARKUP_START = '<!-- wccty-thankyou -->';
	const MARKUP_END   = '<!-- /wccty-thankyou -->';

	/**
	 * Whether the order confirmation block has been rendered on this request.
	 *
	 * @var bool
	 */
	private $order_confirmation_block_rendered = false;

	/**
	 * Order whose general thank-you hook is waiting for the confirmation to render.
	 *
	 * @var WC_Order|null
	 */
	private $pending_actions_order = null;

	/**
	 * Output of that hook, attached to the confirmation block.
	 *
	 * @var string
	 */
	private $attached_actions_output = '';

	/**
	 * Marks that output in the page, to tell whether it is still there.
	 *
	 * @var string
	 */
	const ACTIONS_MARKER = '<!-- wccty-thankyou-actions -->';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'template_redirect', array( $this, 'maybe_redirect_after_purchase' ) );
		add_action( 'template_redirect', array( $this, 'prevent_order_caching' ) );

		// Append thankyou markup to the custom page content.
		add_filter( 'the_content', array( $this, 'append_thankyou_to_page_content' ), 999 );
		add_filter( 'the_content', array( $this, 'remove_repeated_thankyou_markup' ), 1000 );

		// Detect whether the order confirmation block is present so we can avoid duplicating output.
		add_filter( 'render_block', array( $this, 'maybe_flag_order_confirmation_block' ), 10, 2 );

		// Never skip the general thank-you hook, even if the expected block was not displayed.
		add_action( 'wp_footer', array( $this, 'print_pending_thankyou_actions' ), 5 );

		// Make WooCommerce treat the custom page as "order received" and "checkout".
		add_filter( 'woocommerce_is_order_received_page', array( $this, 'is_order_received_page' ) );
		add_filter( 'woocommerce_is_checkout', array( $this, 'is_checkout' ) );

		// Shortcode for FSE / explicit placement.
		add_shortcode( 'wc_custom_thankyou', array( $this, 'shortcode_thankyou' ) );
	}

	/**
	 * Get configured Thank You page ID.
	 *
	 * @return int
	 */
	private function get_page_id() {
		return absint( get_option( self::OPTION_PAGE_ID ) );
	}

	/**
	 * Check whether current request is for the configured Thank You page.
	 *
	 * @return bool
	 */
	private function is_custom_thankyou_page() {
		$page_id = $this->get_page_id();

		return ( $page_id > 0 ) && is_page( $page_id );
	}

	/**
	 * Make WooCommerce treat the custom Thank You page as a checkout page.
	 *
	 * This allows WooCommerce to enqueue its usual checkout styles and scripts.
	 *
	 * @param bool $is_checkout Original value.
	 * @return bool
	 */
	public function is_checkout( $is_checkout ) {
		if ( $this->is_custom_thankyou_page() ) {
			return true;
		}

		return $is_checkout;
	}

	/**
	 * Checks if the page shown is the Custom Thank You page and returns true in that case.
	 *
	 * @param  bool $is_order_received_page Original value from the filter.
	 * @return bool
	 */
	public function is_order_received_page( $is_order_received_page ) {
		if ( $this->is_custom_thankyou_page() ) {
			return true;
		}

		return $is_order_received_page;
	}

	/**
	 * Redirect customer from the core order received endpoint to the custom page.
	 *
	 * @return void
	 */
	public function maybe_redirect_after_purchase() {
		// Only act on the core "order-received" endpoint.
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$page_id = $this->get_page_id();
		if ( ! $page_id ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-received' ) );
		if ( ! $order_id ) {
			return;
		}

		$order_key = WCCTY_Order_Resolver::get_order_key_from_request();
		if ( '' === $order_key ) {
			return;
		}

		$redirect = get_permalink( $page_id );
		if ( ! $redirect ) {
			return;
		}

		wp_safe_redirect( WCCTY_Order_Resolver::get_order_url( $redirect, $order_id, $order_key ) );
		exit;
	}

	/**
	 * Keep order details out of page caches, which would serve them without any checks.
	 *
	 * WooCommerce does this for its own checkout pages only.
	 *
	 * @return void
	 */
	public function prevent_order_caching() {
		// The key alone is enough to show an order, so the ID is not required here.
		if ( '' === WCCTY_Order_Resolver::get_order_key_from_request() ) {
			return;
		}

		WC_Cache_Helper::set_nocache_constants();
		nocache_headers();
	}

	/**
	 * Append the WooCommerce thank you markup to the content of the custom page.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function append_thankyou_to_page_content( $content ) {
		static $handled = false;

		// Only run once per request, on the configured Thank You page.
		if ( $handled || ! $this->is_custom_thankyou_page() || WCCTY_Order_Confirmation_Renderer::is_background_render() ) {
			return $content;
		}

		$handled = true;

		if ( ! WCCTY_Order_Resolver::request_has_order() ) {
			return $content;
		}

		// The shortcode already output the confirmation and fired the thank-you hooks.
		if ( WCCTY_Order_Confirmation_Renderer::has_rendered_shortcode() ) {
			return $content;
		}

		// If the page already contains the order confirmation block, do not append the legacy template output.
		if ( $this->request_uses_order_confirmation_block() ) {
			$order = WCCTY_Order_Resolver::get_order_from_request();

			if ( $order ) {
				$actions_output = $this->run_or_defer_thankyou_actions( $order );

				if ( '' !== $actions_output ) {
					return $content . $actions_output;
				}
			}

			return $content;
		}

		$markup = $this->get_thankyou_markup();

		if ( '' === $markup ) {
			// If something went wrong, at least return the original content.
			return $content;
		}

		return $content . $markup;
	}

	/**
	 * Flag when the order confirmation block is rendered.
	 *
	 * This helps us avoid appending the legacy WooCommerce thankyou template when the page
	 * already renders order details via the block (including when the block is inside a
	 * reusable block or pattern).
	 *
	 * Also runs the general thank-you hook, if it was waiting for this block.
	 *
	 * @param string $block_content Rendered block content.
	 * @param array  $block         Full block, including name and attrs.
	 * @return string
	 */
	public function maybe_flag_order_confirmation_block( $block_content, $block ) {
		if ( empty( $block['blockName'] ) || 'wccty/block-wc-custom-thank-you' !== $block['blockName'] ) {
			return $block_content;
		}

		if ( ! $this->is_custom_thankyou_page() ) {
			return $block_content;
		}

		if ( WCCTY_Order_Confirmation_Renderer::is_background_render() ) {
			return $block_content;
		}

		$this->order_confirmation_block_rendered = true;

		$output = $this->run_pending_thankyou_actions();

		if ( '' === $output ) {
			return $block_content;
		}

		$this->attached_actions_output = $output;

		return $block_content . self::ACTIONS_MARKER . $output;
	}

	/**
	 * Run the general thank-you hook now, or wait until the confirmation has rendered.
	 *
	 * In a block theme, the block can come after the page content in the template. The
	 * payment method's hook runs inside the block and may confirm the payment, so the general
	 * hook has to follow it, as in WooCommerce.
	 *
	 * @param WC_Order $order Order instance.
	 * @return string Output of the hook, or an empty string when it has to wait.
	 */
	private function run_or_defer_thankyou_actions( $order ) {
		if ( $this->order_confirmation_block_rendered || WCCTY_Order_Confirmation_Renderer::has_rendered_order() ) {
			return $this->maybe_run_thankyou_actions_without_template( $order );
		}

		$this->pending_actions_order = $order;

		return '';
	}

	/**
	 * Run the general thank-you hook if it is still waiting.
	 *
	 * @return string Output of the hook.
	 */
	private function run_pending_thankyou_actions() {
		if ( null === $this->pending_actions_order ) {
			return '';
		}

		$order                       = $this->pending_actions_order;
		$this->pending_actions_order = null;

		return $this->maybe_run_thankyou_actions_without_template( $order );
	}

	/**
	 * Print the general thank-you hook's output when it is not on the page yet.
	 *
	 * Either the expected block never rendered, or WordPress discarded the section it was in,
	 * as it does with a query's "No results" content. Tracking code must not get lost with it.
	 *
	 * @return void
	 */
	public function print_pending_thankyou_actions() {
		// The finished block template, which WordPress prints just before the footer hooks.
		$page = isset( $GLOBALS['template_html'] ) ? $GLOBALS['template_html'] : null;

		if ( '' !== $this->attached_actions_output && is_string( $page ) && false === strpos( $page, self::ACTIONS_MARKER ) ) {
			echo $this->attached_actions_output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook output, printed as WooCommerce prints it.
		}

		echo $this->run_pending_thankyou_actions(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook output, printed as WooCommerce prints it.
	}

	/**
	 * Check if this request is rendering the order confirmation block on the custom Thank You page.
	 *
	 * @return bool
	 */
	private function request_uses_order_confirmation_block() {
		if ( $this->order_confirmation_block_rendered ) {
			return true;
		}

		// The Order Confirmation Elementor widget (and the block) flag the shared
		// renderer when they output real order details, so we detect either one.
		if ( class_exists( 'WCCTY_Order_Confirmation_Renderer' ) && WCCTY_Order_Confirmation_Renderer::has_rendered_order() ) {
			return true;
		}

		if ( ! function_exists( 'has_block' ) ) {
			return false;
		}

		$page_id = $this->get_page_id();

		global $post;

		$post_to_check = $post;

		if ( ! ( $post_to_check instanceof WP_Post ) || (int) $post_to_check->ID !== $page_id ) {
			$post_to_check = get_post( $page_id );
		}

		if ( $post_to_check instanceof WP_Post && has_block( 'wccty/block-wc-custom-thank-you', $post_to_check ) ) {
			return true;
		}

		// Block themes: the block may live in the site template / template parts
		// rather than the page content. Such a block can render *after* the_content,
		// so checking the page alone would miss it and we'd duplicate the output.
		return $this->current_template_has_order_confirmation_block();
	}

	/**
	 * Whether the current block-theme template (or a template part it references)
	 * contains the order confirmation block.
	 *
	 * @return bool
	 */
	private function current_template_has_order_confirmation_block() {
		if ( empty( $GLOBALS['_wp_current_template_content'] ) || ! is_string( $GLOBALS['_wp_current_template_content'] ) ) {
			return false;
		}

		return $this->content_has_order_confirmation_block( $GLOBALS['_wp_current_template_content'] );
	}

	/**
	 * Recursively check block markup for the block, following template parts and synced patterns.
	 *
	 * @param string   $content Block markup to inspect.
	 * @param string[] $visited Template parts and patterns already checked, so loops end.
	 * @return bool
	 */
	private function content_has_order_confirmation_block( $content, &$visited = array() ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return false;
		}

		if ( has_block( 'wccty/block-wc-custom-thank-you', $content ) ) {
			return true;
		}

		// Only parse the blocks when there is something to follow.
		if ( false === strpos( $content, 'wp:template-part' ) && false === strpos( $content, 'wp:block' ) ) {
			return false;
		}

		foreach ( parse_blocks( $content ) as $block ) {
			if ( $this->block_tree_references_order_confirmation_block( $block, $visited ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Walk a parsed block tree, checking the template parts and synced patterns it refers to.
	 *
	 * @param array    $block   Parsed block.
	 * @param string[] $visited Template parts and patterns already checked.
	 * @return bool
	 */
	private function block_tree_references_order_confirmation_block( $block, &$visited ) {
		$name      = isset( $block['blockName'] ) ? $block['blockName'] : '';
		$reference = '';

		if ( 'core/template-part' === $name && ! empty( $block['attrs']['slug'] ) ) {
			$theme     = ! empty( $block['attrs']['theme'] ) ? $block['attrs']['theme'] : get_stylesheet();
			$reference = $theme . '//' . $block['attrs']['slug'];
		} elseif ( 'core/block' === $name && ! empty( $block['attrs']['ref'] ) ) {
			$reference = 'wp_block//' . absint( $block['attrs']['ref'] );
		}

		if ( '' !== $reference && ! in_array( $reference, $visited, true ) ) {
			$visited[] = $reference;
			$content   = '';

			if ( 'core/template-part' === $name ) {
				$content = $this->get_displayed_template_part_content( $theme, $block['attrs']['slug'] );
			} else {
				$pattern = get_post( absint( $block['attrs']['ref'] ) );

				// The same conditions under which WordPress displays the pattern.
				if ( $pattern instanceof WP_Post && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && '' === $pattern->post_password ) {
					$content = $pattern->post_content;
				}
			}

			if ( $this->content_has_order_confirmation_block( $content, $visited ) ) {
				return true;
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $inner_block ) {
				if ( $this->block_tree_references_order_confirmation_block( $inner_block, $visited ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Content WordPress displays for a template part.
	 *
	 * The same lookup as the template part block: a published customization, or else the
	 * theme's file. get_block_template() is not used because it can return a draft.
	 *
	 * @param string $theme Theme the template part belongs to.
	 * @param string $slug  Template part slug.
	 * @return string
	 */
	private function get_displayed_template_part_content( $theme, $slug ) {
		// WordPress displays nothing for a part that belongs to another theme.
		if ( get_stylesheet() !== $theme ) {
			return '';
		}

		$query = new WP_Query(
			array(
				'post_type'              => 'wp_template_part',
				'post_status'            => 'publish',
				'post_name__in'          => array( $slug ),
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The query WordPress itself runs for the block.
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => $theme,
					),
				),
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		if ( $query->posts ) {
			// Adds the blocks that themes and plugins insert through Block Hooks.
			$part = _build_block_template_result_from_post( $query->posts[0] );

			if ( $part instanceof WP_Block_Template ) {
				return (string) $part->content;
			}
		}

		$file = get_block_file_template( $theme . '//' . $slug, 'wp_template_part' );

		return $file instanceof WP_Block_Template ? (string) $file->content : '';
	}

	/**
	 * Run core "thankyou" side-effects and actions without rendering the legacy template markup.
	 *
	 * When the order confirmation block is used, we don't want to duplicate the order overview
	 * from `checkout/thankyou.php`, but we still need to:
	 * - Clear the cart + awaiting payment session when they belong to this order
	 * - Fire the generic `woocommerce_thankyou` hook so extensions still work
	 *
	 * The gateway-specific hook is fired by the shared renderer instead, so payment
	 * instructions land inside the confirmation layout rather than after the page content.
	 *
	 * Any output produced by hooked callbacks will be appended to the page content.
	 *
	 * @param WC_Order $order Order instance.
	 * @return string
	 */
	private function maybe_run_thankyou_actions_without_template( $order ) {
		static $ran = false;

		if ( $ran ) {
			return '';
		}

		$ran = true;

		$this->clear_cart_for_order( $order );

		ob_start();

		$order_id = $order->get_id();

		/*
		 * The gateway-specific hook (`woocommerce_thankyou_{gateway}` — BACS instructions,
		 * PromptPay's QR, …) is deliberately NOT fired here. The order confirmation block and
		 * the Elementor widget fire it through the shared renderer and place its output inside
		 * the confirmation layout, where the customer actually looks — not appended after the
		 * page content. Firing it here as well would print the instructions twice.
		 *
		 * The generic `woocommerce_thankyou` hook still runs (minus core's own output
		 * callbacks) so analytics and tracking snippets keep working.
		 */

		// Temporarily remove core output callbacks from the generic thankyou hook.
		$removed_actions = array();
		$core_callbacks  = array(
			'woocommerce_order_details_table',
			'woocommerce_customer_details',
			'woocommerce_order_again_button',
		);

		foreach ( $core_callbacks as $callback ) {
			$priority = has_action( 'woocommerce_thankyou', $callback );

			if ( false !== $priority ) {
				remove_action( 'woocommerce_thankyou', $callback, $priority );
				$removed_actions[ $callback ] = $priority;
			}
		}

		do_action( 'woocommerce_thankyou', $order_id );

		// Restore core callbacks so we don't affect other requests/contexts.
		foreach ( $removed_actions as $callback => $priority ) {
			add_action( 'woocommerce_thankyou', $callback, $priority );
		}

		$output = (string) ob_get_clean();

		/*
		 * Returned without kses, deliberately (only shortcode syntax is neutralized). This is the same hook output WooCommerce core prints
		 * unescaped on both of its own thank-you surfaces (checkout/thankyou.php and the Order
		 * Confirmation block's AdditionalInformation): trusted markup from server-side callbacks
		 * that plugins registered, not user input. Running it through wp_kses_post() broke
		 * legitimate gateways — kses strips the `data:` protocol, which turns an inline
		 * `data:image/*` QR code (offline gateways such as Thai QR PromptPay render one) into a
		 * broken image, and it would equally strip the <script> or <form> tags other gateways
		 * and analytics plugins add to the thank-you hooks.
		 */
		return WCCTY_Shortcode_Guard::neutralize( $output );
	}

	/**
	 * Empty the cart and checkout session, but only if they belong to the order being shown.
	 *
	 * Customers can reopen the confirmation of an earlier order while shopping again. This is
	 * the same comparison WooCommerce makes in wc_clear_cart_after_payment().
	 *
	 * @param WC_Order $order Order being shown.
	 * @return void
	 */
	private function clear_cart_for_order( $order ) {
		$session = WC()->session;
		$cart    = WC()->cart;

		if ( $session && (int) $session->get( 'order_awaiting_payment' ) === $order->get_id() ) {
			$session->set( 'order_awaiting_payment', false );
		}

		if ( $cart && ! $cart->is_empty() && $order->has_cart_hash( $cart->get_cart_hash() ) ) {
			wc_empty_cart();
		}
	}

	/**
	 * Shortcode handler: [wc_custom_thankyou]
	 *
	 * @return string
	 */
	public function shortcode_thankyou() {
		if ( WCCTY_Order_Confirmation_Renderer::is_background_render() ) {
			return '';
		}

		// If the page already contains the order confirmation block, do not output the legacy template.
		if ( $this->is_custom_thankyou_page() && $this->request_uses_order_confirmation_block() ) {
			$order = WCCTY_Order_Resolver::get_order_from_request();

			if ( $order ) {
				return $this->run_or_defer_thankyou_actions( $order );
			}

			return '';
		}

		$markup = $this->get_thankyou_markup();

		if ( '' !== $markup ) {
			WCCTY_Order_Confirmation_Renderer::mark_shortcode_rendered();
		}

		return $markup;
	}

	/**
	 * WooCommerce's confirmation, generated once so that its hooks run once.
	 *
	 * Returned every time it is asked for. Another plugin may have rendered the content
	 * earlier and discarded it, so an earlier request does not mean the customer sees it.
	 *
	 * @return string
	 */
	private function get_thankyou_markup() {
		if ( null === $this->thankyou_markup ) {
			$markup                = $this->generate_thankyou_markup();
			$this->thankyou_markup = '' === $markup ? '' : self::MARKUP_START . $markup . self::MARKUP_END;
		}

		return $this->thankyou_markup;
	}

	/**
	 * Keep only the first confirmation when the finished page content has several.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function remove_repeated_thankyou_markup( $content ) {
		$first = strpos( $content, self::MARKUP_START );

		if ( false === $first ) {
			return $content;
		}

		$offset = $first + strlen( self::MARKUP_START );

		while ( true ) {
			$start = strpos( $content, self::MARKUP_START, $offset );
			$end   = false === $start ? false : strpos( $content, self::MARKUP_END, $start );

			if ( false === $end ) {
				return $content;
			}

			$content = substr_replace( $content, '', $start, $end + strlen( self::MARKUP_END ) - $start );
			$offset  = $start;
		}
	}

	/**
	 * Generate the WooCommerce thank you content for the current request.
	 *
	 * @return string
	 */
	private function generate_thankyou_markup() {
		// Stay silent unless the request is about an order.
		if ( ! WCCTY_Order_Resolver::request_has_order() ) {
			return '';
		}

		// Returned rather than printed: notices repeat visitor input, such as coupon codes, and
		// page builders capture printed output and run shortcodes in it.
		$notices = WCCTY_Shortcode_Guard::neutralize( (string) wc_print_notices( true ) );

		$order = WCCTY_Order_Resolver::get_order_from_request();

		if ( ! $order ) {
			$verification = WCCTY_Order_Resolver::get_verification_markup();

			if ( '' !== $verification ) {
				return $notices . $verification;
			}

			$wccty_order_received_text = apply_filters(
				'woocommerce_thankyou_order_received_text',
				__( 'Thank you. Your order has been received.', 'wc-custom-thank-you' ),
				null
			);

			return $notices . '<p class="woocommerce-notice woocommerce-notice--success woocommerce-thankyou-order-received">' .
				wp_kses_post( $wccty_order_received_text ) .
				'</p>';
		}

		$this->clear_cart_for_order( $order );

		ob_start();

		wc_get_template(
			'checkout/thankyou.php',
			array(
				'order' => $order,
			)
		);

		// Page builders can run this output through do_shortcode() again.
		return $notices . WCCTY_Shortcode_Guard::neutralize( (string) ob_get_clean() );
	}
}