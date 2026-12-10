<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action('manage_woocommerce_page_wc-orders_custom_column', 'skroutz_smart_cart_list_column_buttons', 99, 2);
add_action('manage_shop_order_posts_custom_column', 'skroutz_smart_cart_list_column_buttons', 99, 2);

function skroutz_smart_cart_list_column_buttons( $column, $order_id ) {
	global $post, $woocommerce;
	$the_order = ( $order_id instanceof \WP_Post ) ? wc_get_order( $order_id->id ) : $order_id;
	if ( ! is_object( $the_order ) && is_numeric( $the_order ) ) {
		$the_order = wc_get_order( absint( $the_order ) );
	}
	$order_id = $the_order->get_id();
	$skroutz_order = $the_order->get_meta('oe_skroutz_smart_cart_order', true);

	switch ($column) {
		case 'skroutz_smart_cart':
		case 'oe_skroutz_smart_cart':
			if ($skroutz_order) {
				skroutz_smart_cart_shoporder($order_id);
			}
			break;
	}
}

add_action('init', 'skroutz_smart_cart_header_check_for_skroutz_webhook');
function skroutz_smart_cart_header_check_for_skroutz_webhook() {
	$security = get_option('oe_skroutz_smart_cart_security', false );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$incoming_token = null;
	if ( isset( $_GET['oe_skroutz_smart_cart'] ) ) {
		$incoming_token = sanitize_text_field( wp_unslash( $_GET['oe_skroutz_smart_cart'] ) );
	} elseif ( isset( $_GET['wpslash_skroutz_smart_cart'] ) ) {
		$incoming_token = sanitize_text_field( wp_unslash( $_GET['wpslash_skroutz_smart_cart'] ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( null !== $incoming_token && ( $incoming_token == $security ) ) {
		// Read the raw webhook stream
		$raw_posted_data = file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$data = json_decode($raw_posted_data, true);

		if ( is_array( $data ) && isset( $data['event_type'] ) ) {
			if ('new_order' == $data['event_type']) {
				$order_data  = skroutz_smart_cart_order_process_order($data);
				skroutz_smart_cart_create_order($order_data);
			}

			if ('order_updated' == $data['event_type']) {
				$order_data  = skroutz_smart_cart_order_process_order($data);
				skroutz_smart_cart_update_order($order_data);
			}
		}

		die();
	}
}

add_filter('manage_woocommerce_page_wc-orders_columns', 'skroutz_smart_cart_shop_order_column', 12);
add_filter('manage_edit-shop_order_columns', 'skroutz_smart_cart_shop_order_column', 12);

function skroutz_smart_cart_shop_order_column( $columns ) {
	$columns['skroutz_smart_cart'] = esc_html__('Skroutz', 'skroutz-marketplace-xml-for-woocommerce');
	return $columns;
}

function skroutz_smart_cart_handle_courier_query_var( $query, $query_vars ) {
	if ( ! empty( $query_vars['oe_skroutz_smart_cart_order_code'] ) ) {
		$query['meta_query'][] = array(
			'key'   => 'oe_skroutz_smart_cart_order_code',
			'value' => esc_attr( $query_vars['oe_skroutz_smart_cart_order_code'] ),
		);
	}

	if ( ! empty( $query_vars['oe_skroutz_smart_cart_order_courier_tracking_codes'] ) ) {
		$query['meta_query'][] = array(
			'key'   => 'oe_skroutz_smart_cart_order_courier_tracking_codes',
			'value' => esc_attr( $query_vars['oe_skroutz_smart_cart_order_courier_tracking_codes'] ),
		);
	}
	if ( ! empty( $query_vars['oe_skroutz_smart_cart_order_courier_tracking_codes_imploded'] ) ) {
		$query['meta_query'][] = array(
			'key'   => 'oe_skroutz_smart_cart_order_courier_tracking_codes_imploded',
			'value' => esc_attr( $query_vars['oe_skroutz_smart_cart_order_courier_tracking_codes_imploded'] ),
		);
	}

	if ( ! empty( $query_vars['oe_skroutz_smart_cart_order_courier'] ) ) {
		$query['meta_query'][] = array(
			'key'   => 'oe_skroutz_smart_cart_order_courier',
			'value' => esc_attr( $query_vars['oe_skroutz_smart_cart_order_courier'] ),
		);
	}

	return $query;
}
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'skroutz_smart_cart_handle_courier_query_var', 10, 2 );

function skroutz_smart_cart_additional_search_fields( $search_fields ) {
	$search_fields[] = 'oe_skroutz_smart_cart_order_courier';
	$search_fields[] = 'oe_skroutz_smart_cart_order_courier_tracking_codes_imploded';
	$search_fields[] = 'oe_skroutz_smart_cart_order_code';

	return $search_fields;
}
add_filter( 'woocommerce_shop_order_search_fields', 'skroutz_smart_cart_additional_search_fields' );

/**
 * Filter WooCommerce Order Attribution origin label for Skroutz orders.
 *
 * @param string $label            The label format (e.g. "Source: %s").
 * @param string $source_type      The source type.
 * @param string $source           The raw source.
 * @param string $formatted_source The formatted source.
 * @return string
 */
function skroutz_order_attribution_origin_label( $label, $source_type, $source, $formatted_source ) {
	if ( 0 === strcasecmp( (string) $source, 'skroutz' ) || 0 === strcasecmp( (string) $formatted_source, 'skroutz' ) || 0 === strcasecmp( (string) $source_type, 'skroutz' ) ) {
		return '%s';
	}
	return $label;
}
add_filter( 'wc_order_attribution_origin_label', 'skroutz_order_attribution_origin_label', 10, 4 );

/**
 * Filter WooCommerce Order Attribution formatted source for Skroutz orders.
 *
 * @param string $formatted_source The formatted source.
 * @param string $raw_source       The raw source.
 * @return string
 */
function skroutz_order_attribution_formatted_source( $formatted_source, $raw_source ) {
	if ( 0 === strcasecmp( (string) $raw_source, 'skroutz' ) ) {
		return 'Skroutz';
	}
	return $formatted_source;
}
add_filter( 'wc_order_attribution_origin_formatted_source', 'skroutz_order_attribution_formatted_source', 10, 2 );

/**
 * Buffer admin orders table filters to inject "Skroutz" into #filter-by-created-via.
 *
 * @param string $order_type The order type.
 * @param string $which      The table nav position ('top' or 'bottom').
 */
function skroutz_start_created_via_buffer( $order_type = '', $which = '' ) {
	ob_start();
}
add_action( 'woocommerce_order_list_table_restrict_manage_orders', 'skroutz_start_created_via_buffer', 5, 2 );
add_action( 'restrict_manage_posts', 'skroutz_start_created_via_buffer', 5, 2 );

/**
 * Inject "Skroutz" option into #filter-by-created-via dropdown in order list table.
 *
 * @param string $order_type The order type.
 * @param string $which      The table nav position ('top' or 'bottom').
 */
function skroutz_end_created_via_buffer( $order_type = '', $which = '' ) {
	$html = ob_get_clean();
	if ( false === $html || '' === $html ) {
		return;
	}

	if ( false !== strpos( $html, 'filter-by-created-via' ) && false === strpos( $html, 'value="Skroutz"' ) ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$current_created_via = isset( $_GET['_created_via'] ) ? sanitize_text_field( wp_unslash( $_GET['_created_via'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$selected = selected( 'Skroutz', $current_created_via, false );
		$option   = "\n\t\t\t<option value=\"Skroutz\"" . $selected . '>' . esc_html__( 'Skroutz', 'skroutz-marketplace-xml-for-woocommerce' ) . '</option>';

		$html = preg_replace(
			'/(<select[^>]*id=[\x27"]filter-by-created-via[\x27"][^>]*>.*?)(\s*<\/select>)/s',
			'$1' . $option . '$2',
			$html
		);
	}

	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
add_action( 'woocommerce_order_list_table_restrict_manage_orders', 'skroutz_end_created_via_buffer', 25, 2 );
add_action( 'restrict_manage_posts', 'skroutz_end_created_via_buffer', 25, 2 );

/**
 * Display Skroutz commission, extra fees, and payout status in the admin order totals table.
 *
 * @param int $order_id The order ID.
 */
function skroutz_smart_cart_display_commission_in_order_totals( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	$currency      = $order->get_currency();
	$commission    = $order->get_meta( 'oe_skroutz_smart_cart_order_commission', true );
	$paid          = $order->get_meta( 'oe_skroutz_smart_cart_order_paid', true );
	$extra_fees    = $order->get_meta( 'oe_skroutz_smart_cart_order_extra_fees', true );
	$total_fees    = $order->get_meta( 'oe_skroutz_smart_cart_order_total_fees', true );
	$payout_amount = $order->get_meta( 'oe_skroutz_smart_cart_order_payout_amount', true );

	$has_commission = ( '' !== $commission && null !== $commission && is_numeric( $commission ) );
	$is_paid        = ( 'yes' === $paid );

	if ( ! $has_commission && ! $is_paid && empty( $extra_fees ) ) {
		return;
	}

	if ( $has_commission || $is_paid ) :
		?>
		<tr>
			<td class="label"><?php esc_html_e( 'Skroutz Commission:', 'skroutz-marketplace-xml-for-woocommerce' ); ?></td>
			<td width="1%"></td>
			<td class="total">
				<?php echo wp_kses_post( wc_price( $has_commission ? (float) $commission : 0.0, array( 'currency' => $currency ) ) ); ?>
			</td>
		</tr>
		<?php
	endif;

	if ( is_array( $extra_fees ) && ! empty( $extra_fees ) ) :
		$fee_labels = function_exists( 'skroutz_smart_cart_get_payout_fee_labels' ) ? skroutz_smart_cart_get_payout_fee_labels() : array();
		foreach ( $extra_fees as $fee_key => $fee_amount ) :
			if ( ! is_numeric( $fee_amount ) || abs( (float) $fee_amount ) <= 0.00001 ) {
				continue;
			}
			$label = isset( $fee_labels[ $fee_key ] ) ? $fee_labels[ $fee_key ] : $fee_key;
			?>
			<tr>
				<td class="label"><?php echo esc_html( $label . ':' ); ?></td>
				<td width="1%"></td>
				<td class="total">
					<?php echo wp_kses_post( wc_price( (float) $fee_amount, array( 'currency' => $currency ) ) ); ?>
				</td>
			</tr>
			<?php
		endforeach;
	endif;

	if ( $is_paid ) :
		if ( '' !== $total_fees && null !== $total_fees && is_numeric( $total_fees ) ) :
			?>
			<tr>
				<td class="label"><?php esc_html_e( 'Σύνολο χρεώσεων Skroutz:', 'skroutz-marketplace-xml-for-woocommerce' ); ?></td>
				<td width="1%"></td>
				<td class="total">
					<?php echo wp_kses_post( wc_price( (float) $total_fees, array( 'currency' => $currency ) ) ); ?>
				</td>
			</tr>
			<?php
		endif;
		if ( '' !== $payout_amount && null !== $payout_amount && is_numeric( $payout_amount ) ) :
			?>
			<tr>
				<td class="label">
					<?php esc_html_e( 'Ποσό Πληρωμής Skroutz:', 'skroutz-marketplace-xml-for-woocommerce' ); ?>
					<span class="skroutz-paid-badge"><?php esc_html_e( '✓ Πληρώθηκε', 'skroutz-marketplace-xml-for-woocommerce' ); ?></span>
				</td>
				<td width="1%"></td>
				<td class="total">
					<?php echo wp_kses_post( wc_price( (float) $payout_amount, array( 'currency' => $currency ) ) ); ?>
				</td>
			</tr>
			<?php
		endif;
	endif;
}
add_action( 'woocommerce_admin_order_totals_after_total', 'skroutz_smart_cart_display_commission_in_order_totals', 10, 1 );

