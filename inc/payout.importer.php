<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Check whether weekly Skroutz payout CSV sync is enabled.
 *
 * @return bool
 */
function skroutz_smart_cart_is_payout_sync_enabled() {
	return 'yes' === get_option( 'wc_settings_tab_wpslash_smart_cart_payout_sync_enabled', 'no' );
}

/**
 * Get (or generate and persist) the secret key for the payout CSV webhook.
 *
 * @return string
 */
function skroutz_smart_cart_get_payout_webhook_secret() {
	$secret = get_option( 'wpslash_skroutz_smart_cart_payout_secret', '' );
	if ( empty( $secret ) ) {
		$secret = wp_generate_password( 32, false, false );
		update_option( 'wpslash_skroutz_smart_cart_payout_secret', $secret );
	}
	return $secret;
}

/**
 * Get the REST API webhook URL for Skroutz payout CSV sync.
 *
 * @return string
 */
function skroutz_smart_cart_get_payout_webhook_url() {
	return rest_url( 'skroutz-smart-cart/v1/payout-webhook' );
}

/**
 * Map extra fee keys to human-readable Greek labels.
 *
 * @return array<string, string>
 */
function skroutz_smart_cart_get_payout_fee_labels() {
	return array(
		'ad_commission'           => __( 'Προμήθεια διαφήμισης', 'skroutz-marketplace-xml-for-woocommerce' ),
		'fbs_commission'          => __( 'Προμήθεια FBS', 'skroutz-marketplace-xml-for-woocommerce' ),
		'shipping_cost'           => __( 'Κόστος μεταφορικών', 'skroutz-marketplace-xml-for-woocommerce' ),
		'installments_commission' => __( 'Προμήθεια δόσεων', 'skroutz-marketplace-xml-for-woocommerce' ),
		'coins_commission'        => __( 'Προμήθεια Skroutz coins', 'skroutz-marketplace-xml-for-woocommerce' ),
		'coupon_cost'             => __( 'Κόστος κουπονιού', 'skroutz-marketplace-xml-for-woocommerce' ),
		'management_cost'         => __( 'Κόστος διαχείρισης', 'skroutz-marketplace-xml-for-woocommerce' ),
		'rejection_cost'          => __( 'Κόστος απόρριψης παραγγελίας', 'skroutz-marketplace-xml-for-woocommerce' ),
		'return_charge'           => __( 'Χρέωση επιστροφής παραγγελίας', 'skroutz-marketplace-xml-for-woocommerce' ),
		'wrong_product_charge'    => __( 'Χρέωση λάθους προϊόντος', 'skroutz-marketplace-xml-for-woocommerce' ),
		'extra_shipping_charge'   => __( 'Χρέωση πρόσθετης αποστολής', 'skroutz-marketplace-xml-for-woocommerce' ),
	);
}

/**
 * Register REST API route for Skroutz weekly payout CSV webhook.
 */
function skroutz_smart_cart_register_payout_routes() {
	register_rest_route(
		'skroutz-smart-cart/v1',
		'/payout-webhook',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'skroutz_smart_cart_handle_payout_webhook',
			'permission_callback' => 'skroutz_smart_cart_payout_webhook_permissions',
		)
	);
}
add_action( 'rest_api_init', 'skroutz_smart_cart_register_payout_routes' );

/**
 * Verify enabled setting and secret token for incoming payout webhook requests.
 *
 * @param WP_REST_Request $request The incoming REST request.
 * @return bool|WP_Error
 */
function skroutz_smart_cart_payout_webhook_permissions( WP_REST_Request $request ) {
	if ( ! skroutz_smart_cart_is_payout_sync_enabled() ) {
		return new WP_Error(
			'skroutz_payout_disabled',
			__( 'Η ενημέρωση πληρωμών & προμηθειών Skroutz είναι απενεργοποιημένη στις ρυθμίσεις.', 'skroutz-marketplace-xml-for-woocommerce' ),
			array( 'status' => 403 )
		);
	}

	$secret_expected = skroutz_smart_cart_get_payout_webhook_secret();
	$secret_provided = $request->get_header( 'x-skroutz-secret' );

	if ( empty( $secret_provided ) ) {
		$secret_provided = $request->get_param( 'secret' );
	}

	if ( empty( $secret_provided ) ) {
		$auth = $request->get_header( 'authorization' );
		if ( $auth && 0 === stripos( $auth, 'Bearer ' ) ) {
			$secret_provided = trim( substr( $auth, 7 ) );
		}
	}

	if ( ! empty( $secret_provided ) && hash_equals( $secret_expected, (string) $secret_provided ) ) {
		return true;
	}

	return new WP_Error(
		'skroutz_unauthorized',
		__( 'Μη εξουσιοδοτημένη πρόσβαση: Μη έγκυρο secret key.', 'skroutz-marketplace-xml-for-woocommerce' ),
		array( 'status' => 401 )
	);
}

/**
 * Handle incoming Skroutz payout CSV payload from Google Apps Script / webhook.
 *
 * @param WP_REST_Request $request The incoming REST request.
 * @return WP_REST_Response|WP_Error
 */
function skroutz_smart_cart_handle_payout_webhook( WP_REST_Request $request ) {
	$raw_content = '';
	$filename    = 'skroutz_payout.csv';
	$meta        = array();

	$json = $request->get_json_params();
	if ( is_array( $json ) && ! empty( $json['content'] ) ) {
		if ( ! empty( $json['encoding'] ) && 'base64' === strtolower( (string) $json['encoding'] ) ) {
			$decoded     = base64_decode( (string) $json['content'], true );
			$raw_content = ( false !== $decoded ) ? $decoded : (string) base64_decode( (string) $json['content'] );
		} else {
			$raw_content = (string) $json['content'];
		}
		if ( ! empty( $json['filename'] ) ) {
			$filename = sanitize_file_name( $json['filename'] );
		}
		if ( ! empty( $json['email_subject'] ) ) {
			$meta['email_subject'] = sanitize_text_field( $json['email_subject'] );
		}
		if ( ! empty( $json['email_date'] ) ) {
			$meta['email_date'] = sanitize_text_field( $json['email_date'] );
		}
		if ( ! empty( $json['sender'] ) ) {
			$meta['sender'] = sanitize_text_field( $json['sender'] );
		}
	} elseif ( ! empty( $request->get_file_params() ) ) {
		$files = $request->get_file_params();
		foreach ( array( 'payout_file', 'file' ) as $field_key ) {
			if ( ! empty( $files[ $field_key ]['tmp_name'] ) && is_uploaded_file( $files[ $field_key ]['tmp_name'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$raw_content = file_get_contents( $files[ $field_key ]['tmp_name'] );
				$filename    = ! empty( $files[ $field_key ]['name'] ) ? sanitize_file_name( $files[ $field_key ]['name'] ) : $filename;
				break;
			}
		}
	} elseif ( ! empty( $request->get_body() ) ) {
		$raw_content = $request->get_body();
		$filename    = $request->get_param( 'filename' ) ? sanitize_file_name( $request->get_param( 'filename' ) ) : 'raw_payout.csv';
	}

	if ( empty( $raw_content ) ) {
		return new WP_Error(
			'skroutz_empty_payload',
			__( 'Δεν στάλθηκαν δεδομένα αρχείου CSV (κενό payload).', 'skroutz-marketplace-xml-for-woocommerce' ),
			array( 'status' => 400 )
		);
	}

	$result = skroutz_smart_cart_process_payout_csv( $raw_content, $filename, $meta );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response(
		array(
			'success'        => true,
			/* translators: %d: count of updated orders */
			'message'        => sprintf( __( 'Ενημερώθηκαν επιτυχώς %d παραγγελίες από το αρχείο πληρωμών Skroutz.', 'skroutz-marketplace-xml-for-woocommerce' ), $result['updated_orders'] ),
			'filename'       => $result['filename'],
			'total_rows'     => $result['total_rows'],
			'updated_orders' => $result['updated_orders'],
			'not_found'      => $result['not_found'],
			'total_payout'   => $result['total_payout'],
			'total_fees'     => $result['total_fees'],
			'timestamp'      => $result['timestamp'],
		)
	);
}

/**
 * Normalize a CSV header label for resilient column matching.
 *
 * @param string $header Raw header cell text.
 * @return string
 */
function skroutz_smart_cart_normalize_csv_header( $header ) {
	$header = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header );
	$header = trim( $header );
	$header = mb_strtolower( $header, 'UTF-8' );

	$replacements = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ϊ' => 'ι',
		'ΐ' => 'ι',
		'ï' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ϋ' => 'υ',
		'ΰ' => 'υ',
		'ώ' => 'ω',
	);

	$header = strtr( $header, $replacements );
	$header = preg_replace( '/\s+/', ' ', $header );
	return trim( (string) $header );
}

/**
 * Parse a decimal number in either dot or European comma notation.
 *
 * @param mixed $value Raw numeric string.
 * @return float
 */
function skroutz_smart_cart_parse_decimal( $value ) {
	$raw = trim( (string) $value );
	if ( '' === $raw ) {
		return 0.0;
	}

	$raw = str_replace( array( '€', "\xC2\xA0", ' ' ), '', $raw );

	$has_comma = false !== strpos( $raw, ',' );
	$has_dot   = false !== strpos( $raw, '.' );

	if ( $has_comma && $has_dot ) {
		if ( strrpos( $raw, ',' ) > strrpos( $raw, '.' ) ) {
			// Format like 1.234,56
			$raw = str_replace( '.', '', $raw );
			$raw = str_replace( ',', '.', $raw );
		} else {
			// Format like 1,234.56
			$raw = str_replace( ',', '', $raw );
		}
	} elseif ( $has_comma ) {
		$raw = str_replace( ',', '.', $raw );
	}

	if ( ! is_numeric( $raw ) ) {
		return 0.0;
	}

	return round( (float) $raw, 2 );
}

/**
 * Parse a Skroutz weekly payout CSV into structured per-order rows.
 *
 * @param string $raw_content Raw CSV content.
 * @return array<int, array<string, mixed>>
 */
function skroutz_smart_cart_parse_payout_csv( $raw_content ) {
	$content = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $raw_content );
	if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $content, 'UTF-8' ) ) {
		$content = mb_convert_encoding( $content, 'UTF-8', 'Windows-1253' );
	}

	$content = str_replace( array( "\r\n", "\r" ), "\n", $content );
	$lines   = explode( "\n", $content );

	$first_line = '';
	foreach ( $lines as $line ) {
		if ( '' !== trim( $line ) ) {
			$first_line = $line;
			break;
		}
	}

	if ( '' === $first_line ) {
		return array();
	}

	// Detect delimiter on the first non-empty line.
	$delimiter  = ',';
	$best_count = 0;
	foreach ( array( ';', ',', "\t" ) as $candidate ) {
		$count = substr_count( $first_line, $candidate );
		if ( $count > $best_count ) {
			$best_count = $count;
			$delimiter  = $candidate;
		}
	}

	// Parse with fgetcsv on a memory stream so quoted multi-line cells work cleanly.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$stream = fopen( 'php://temp', 'r+' );
	if ( false === $stream ) {
		return array();
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	fwrite( $stream, $content );
	rewind( $stream );

	$csv_rows = array();
	while ( false !== ( $cols = fgetcsv( $stream, 0, $delimiter ) ) ) {
		if ( null === $cols || ( 1 === count( $cols ) && '' === trim( (string) $cols[0] ) ) ) {
			continue;
		}
		$csv_rows[] = $cols;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $stream );

	if ( empty( $csv_rows ) ) {
		return array();
	}

	// Default positional mapping matching Skroutz payout CSV (columns A..S / 0..18).
	$col_map = array(
		'order_code'              => 0,
		'products_cost'           => 5,
		'service_commission'      => 6,
		'ad_commission'           => 7,
		'fbs_commission'          => 8,
		'shipping_cost'           => 9,
		'installments_commission' => 10,
		'coins_commission'        => 11,
		'coupon_cost'             => 12,
		'management_cost'         => 13,
		'rejection_cost'          => 14,
		'return_charge'           => 15,
		'wrong_product_charge'    => 16,
		'extra_shipping_charge'   => 17,
		'payout_amount'           => 18,
	);

	$header_aliases = array(
		'order_code'              => array( 'κωδικος παραγγελιας', 'order code' ),
		'products_cost'           => array( 'κοστος προιοντων' ),
		'service_commission'      => array( 'προμηθεια υπηρεσιας' ),
		'ad_commission'           => array( 'προμηθεια διαφημισης' ),
		'fbs_commission'          => array( 'προμηθεια fbs' ),
		'shipping_cost'           => array( 'κοστος μεταφορικων παραδοθεντων παραγγελιων', 'κοστος μεταφορικων' ),
		'installments_commission' => array( 'προμηθεια δοσεων' ),
		'coins_commission'        => array( 'προμηθεια skroutz coins' ),
		'coupon_cost'             => array( 'κοστος κουπονιου' ),
		'management_cost'         => array( 'κοστος διαχειρισης' ),
		'rejection_cost'          => array( 'κοστος απορριψης παραγγελιας' ),
		'return_charge'           => array( 'χρεωση επιστροφης παραγγελιας' ),
		'wrong_product_charge'    => array( 'χρεωση λαθους προιοντος' ),
		'extra_shipping_charge'   => array( 'χρεωση προσθετης αποστολης' ),
		'payout_amount'           => array( 'ποσο πληρωμης' ),
	);

	$header_row_index = null;
	foreach ( $csv_rows as $idx => $cols ) {
		$first_norm = isset( $cols[0] ) ? skroutz_smart_cart_normalize_csv_header( $cols[0] ) : '';
		if ( in_array( $first_norm, $header_aliases['order_code'], true ) ) {
			$header_row_index = $idx;
			foreach ( $cols as $col_idx => $col_name ) {
				$norm = skroutz_smart_cart_normalize_csv_header( $col_name );
				foreach ( $header_aliases as $field_key => $aliases ) {
					if ( in_array( $norm, $aliases, true ) ) {
						$col_map[ $field_key ] = (int) $col_idx;
						break;
					}
				}
			}
			break;
		}
	}

	$extra_fee_keys = array_keys( skroutz_smart_cart_get_payout_fee_labels() );
	$parsed_rows    = array();

	foreach ( $csv_rows as $idx => $cols ) {
		if ( null !== $header_row_index && $idx <= $header_row_index ) {
			continue;
		}

		$order_code = isset( $cols[ $col_map['order_code'] ] ) ? trim( (string) $cols[ $col_map['order_code'] ] ) : '';
		if ( '' === $order_code ) {
			continue;
		}

		// Keep only valid Skroutz order codes (skip Σύνολο and footer note rows).
		if ( ! preg_match( '/^[A-Za-z0-9-]+$/', $order_code ) || ! preg_match( '/\d/', $order_code ) ) {
			continue;
		}

		$products_cost      = isset( $cols[ $col_map['products_cost'] ] ) ? skroutz_smart_cart_parse_decimal( $cols[ $col_map['products_cost'] ] ) : 0.0;
		$service_commission = isset( $cols[ $col_map['service_commission'] ] ) ? skroutz_smart_cart_parse_decimal( $cols[ $col_map['service_commission'] ] ) : 0.0;
		$payout_amount      = isset( $cols[ $col_map['payout_amount'] ] ) ? skroutz_smart_cart_parse_decimal( $cols[ $col_map['payout_amount'] ] ) : 0.0;

		$extra_fees       = array();
		$extra_fees_total = 0.0;
		foreach ( $extra_fee_keys as $fee_key ) {
			$col_idx = $col_map[ $fee_key ];
			$amount  = isset( $cols[ $col_idx ] ) ? skroutz_smart_cart_parse_decimal( $cols[ $col_idx ] ) : 0.0;
			if ( abs( $amount ) > 0.00001 ) {
				$extra_fees[ $fee_key ] = $amount;
				$extra_fees_total      += $amount;
			}
		}

		$extra_fees_total = round( $extra_fees_total, 2 );
		$total_fees       = round( $service_commission + $extra_fees_total, 2 );

		$parsed_rows[] = array(
			'order_code'         => $order_code,
			'products_cost'      => $products_cost,
			'service_commission' => $service_commission,
			'extra_fees'         => $extra_fees,
			'extra_fees_total'   => $extra_fees_total,
			'total_fees'         => $total_fees,
			'payout_amount'      => $payout_amount,
		);
	}

	return $parsed_rows;
}

/**
 * Find a WooCommerce order ID by Skroutz order code (HPOS + CPT compatible).
 *
 * @param string $skroutz_code The Skroutz order code.
 * @return int Order ID, or 0 if not found.
 */
function skroutz_smart_cart_find_order_id_by_code( $skroutz_code ) {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$orders = wc_get_orders(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => array(
					array(
						'key'   => 'wpslash_skroutz_smart_cart_order_code',
						'value' => $skroutz_code,
					),
				),
				'limit'      => 1,
				'return'     => 'ids',
			)
		);
	} else {
		$orders = wc_get_orders(
			array(
				'wpslash_skroutz_smart_cart_order_code' => $skroutz_code,
				'limit'                                 => 1,
				'return'                                => 'ids',
			)
		);
	}

	return ! empty( $orders ) ? absint( $orders[0] ) : 0;
}

/**
 * Process a Skroutz payout CSV and update matching WooCommerce orders.
 *
 * @param string               $raw_content Raw CSV bytes.
 * @param string               $filename    Original CSV filename.
 * @param array<string, mixed> $meta        Optional email metadata.
 * @return array<string, mixed>|WP_Error
 */
function skroutz_smart_cart_process_payout_csv( $raw_content, $filename = 'skroutz_payout.csv', $meta = array() ) {
	$rows = skroutz_smart_cart_parse_payout_csv( $raw_content );
	if ( empty( $rows ) ) {
		return new WP_Error(
			'skroutz_empty_csv',
			__( 'Δεν βρέθηκαν έγκυρες γραμμές παραγγελιών στο αρχείο CSV.', 'skroutz-marketplace-xml-for-woocommerce' ),
			array( 'status' => 400 )
		);
	}

	$filename_clean = $filename ? sanitize_file_name( $filename ) : 'skroutz_payout.csv';
	$paid_at        = ! empty( $meta['email_date'] ) ? sanitize_text_field( (string) $meta['email_date'] ) : current_time( 'mysql' );
	$fee_labels     = skroutz_smart_cart_get_payout_fee_labels();

	$updated_orders = 0;
	$not_found      = 0;
	$total_payout   = 0.0;
	$total_fees     = 0.0;

	foreach ( $rows as $row ) {
		$total_payout += $row['payout_amount'];
		$total_fees   += $row['total_fees'];

		$order_id = skroutz_smart_cart_find_order_id_by_code( $row['order_code'] );
		if ( ! $order_id ) {
			++$not_found;
			continue;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			++$not_found;
			continue;
		}

		$previous_filename = (string) $order->get_meta( 'wpslash_skroutz_smart_cart_order_payout_filename', true );

		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_paid', 'yes' );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_paid_at', $paid_at );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_payout_amount', $row['payout_amount'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_payout_products_cost', $row['products_cost'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_commission', $row['service_commission'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_extra_fees', $row['extra_fees'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_extra_fees_total', $row['extra_fees_total'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_total_fees', $row['total_fees'] );
		$order->update_meta_data( 'wpslash_skroutz_smart_cart_order_payout_filename', $filename_clean );

		if ( $previous_filename !== $filename_clean ) {
			$note_parts = array(
				sprintf(
					/* translators: 1: Skroutz order code, 2: CSV filename */
					__( 'Ενημέρωση πληρωμής Skroutz (%1$s - %2$s)', 'skroutz-marketplace-xml-for-woocommerce' ),
					$row['order_code'],
					$filename_clean
				),
				sprintf(
					/* translators: %s: service commission amount */
					__( 'Προμήθεια υπηρεσίας: %s €', 'skroutz-marketplace-xml-for-woocommerce' ),
					number_format( $row['service_commission'], 2, '.', '' )
				),
			);

			foreach ( $row['extra_fees'] as $fee_key => $fee_amount ) {
				$label        = isset( $fee_labels[ $fee_key ] ) ? $fee_labels[ $fee_key ] : $fee_key;
				$note_parts[] = sprintf( '%s: %s €', $label, number_format( $fee_amount, 2, '.', '' ) );
			}

			$note_parts[] = sprintf(
				/* translators: %s: net payout amount */
				__( 'Ποσό πληρωμής: %s €', 'skroutz-marketplace-xml-for-woocommerce' ),
				number_format( $row['payout_amount'], 2, '.', '' )
			);

			$order->add_order_note( implode( ' | ', $note_parts ) );
		}

		$order->save();
		++$updated_orders;
	}

	$summary = array(
		'filename'       => $filename_clean,
		'total_rows'     => count( $rows ),
		'updated_orders' => $updated_orders,
		'not_found'      => $not_found,
		'total_payout'   => round( $total_payout, 2 ),
		'total_fees'     => round( $total_fees, 2 ),
		'timestamp'      => current_time( 'mysql' ),
	);

	update_option( 'wpslash_skroutz_smart_cart_payout_last_log', $summary );

	return $summary;
}

/**
 * Generate the ready-to-copy Google Apps Script for syncing Skroutz payout CSV emails.
 *
 * @return string
 */
function skroutz_smart_cart_get_payout_gas_code() {
	$webhook_url = esc_url_raw( skroutz_smart_cart_get_payout_webhook_url() );
	$secret_key  = esc_js( skroutz_smart_cart_get_payout_webhook_secret() );

	return '/**
 * Αυτοματισμός Εκκαθάρισης Πληρωμών & Προμηθειών Skroutz για WooCommerce
 * Αναζητά emails με θέμα:
 * "Πραγματοποιήθηκε πληρωμή για τις ολοκληρωμένες παραγγελίες σας!"
 * και αποστέλλει το συνημμένο CSV στο WooCommerce webhook.
 */

const SKROUTZ_CONFIG = {
  WEBHOOK_URL: "' . $webhook_url . '",
  SECRET_KEY:  "' . $secret_key . '",
  LABEL_NAME:  "Skroutz-Payout-Processed"
};

// Κεντρική συνάρτηση: Βάλτε Time-driven Trigger (π.χ. ανά 1 ώρα ή 1 φορά την ημέρα)
function syncSkroutzPayouts() {
  const searchQuery = \'subject:"Πραγματοποιήθηκε πληρωμή για τις ολοκληρωμένες παραγγελίες σας!" has:attachment -label:\' + SKROUTZ_CONFIG.LABEL_NAME;
  const threads = GmailApp.search(searchQuery, 0, 10);
  if (threads.length === 0) return;

  let label = GmailApp.getUserLabelByName(SKROUTZ_CONFIG.LABEL_NAME);
  if (!label) {
    label = GmailApp.createLabel(SKROUTZ_CONFIG.LABEL_NAME);
  }

  for (let t = 0; t < threads.length; t++) {
    const thread = threads[t];
    const messages = thread.getMessages();
    let threadHandled = false;

    for (let m = 0; m < messages.length; m++) {
      const message = messages[m];
      const attachments = message.getAttachments();

      for (let a = 0; a < attachments.length; a++) {
        const attachment = attachments[a];
        const name = attachment.getName().toLowerCase();

        if (name.endsWith(".csv") || name.endsWith(".txt")) {
          Logger.log("[Skroutz Payout] Αποστολή αρχείου: " + attachment.getName());

          const payload = {
            filename: attachment.getName(),
            sender: message.getFrom(),
            content: Utilities.base64Encode(attachment.getBytes()),
            encoding: "base64",
            email_subject: message.getSubject(),
            email_date: message.getDate().toISOString()
          };

          const options = {
            method: "post",
            contentType: "application/json",
            headers: { "X-Skroutz-Secret": SKROUTZ_CONFIG.SECRET_KEY },
            payload: JSON.stringify(payload),
            muteHttpExceptions: true
          };

          try {
            const response = UrlFetchApp.fetch(SKROUTZ_CONFIG.WEBHOOK_URL, options);
            const code = response.getResponseCode();
            Logger.log("[Skroutz Payout] Απάντηση server (" + code + "): " + response.getContentText());
            if (code >= 200 && code < 300) {
              threadHandled = true;
            }
          } catch (err) {
            Logger.log("[Skroutz Payout] Σφάλμα: " + err.toString());
          }
        }
      }
    }

    if (threadHandled) {
      thread.addLabel(label);
    }
  }
}';
}
