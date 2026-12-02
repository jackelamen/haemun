<?php
/**
 * Haemun inquiry form: email + saved copy.
 *
 * Paste this block at the end of your theme's functions.php (checkout.haemun.com).
 *
 * The coming-soon page posts to /wp-json/haemun/v1/inquiry (Vercel forwards
 * /wp-json/* to this site). Each inquiry is saved under "Inquiries" in the
 * WordPress admin AND emailed to info@haemun.com, so nothing is lost even if
 * email delivery is delayed.
 */

add_action( 'init', function () {
	register_post_type( 'haemun_inquiry', [
		'labels'       => [ 'name' => 'Inquiries', 'singular_name' => 'Inquiry' ],
		'public'       => false,
		'show_ui'      => true,
		'show_in_menu' => true,
		'menu_icon'    => 'dashicons-email',
		'supports'     => [ 'title', 'editor' ],
		'map_meta_cap' => true,
		'capabilities' => [ 'create_posts' => 'do_not_allow' ],
	] );
} );

add_action( 'rest_api_init', function () {
	register_rest_route( 'haemun/v1', '/inquiry', [
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => 'haemun_handle_inquiry',
	] );
} );

function haemun_handle_inquiry( WP_REST_Request $req ) {
	$d = $req->get_json_params();
	if ( ! is_array( $d ) ) {
		$d = $req->get_params();
	}

	// Bots fill the hidden field; pretend it worked.
	if ( ! empty( $d['_honey'] ) ) {
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	$name  = str_replace( [ '<', '>', '"' ], '', mb_substr( sanitize_text_field( $d['name'] ?? '' ), 0, 120 ) );
	$email = sanitize_email( $d['email'] ?? '' );
	if ( '' === $name || ! is_email( $email ) ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid' ], 400 );
	}

	// Soft limit: 5 inquiries per hour per visitor.
	$fwd = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? trim( explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] )[0] ) : '';
	$ip  = $fwd ? $fwd : ( $_SERVER['REMOTE_ADDR'] ?? '' );
	$key = 'hm_inq_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= 5 ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'rate' ], 429 );
	}
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );

	$types   = [ 'Shopper (early access)', 'Korean brand', 'Retailer or clinic', 'Press', 'Other' ];
	$type    = sanitize_text_field( $d['inquiry_type'] ?? '' );
	$type    = in_array( $type, $types, true ) ? $type : 'Other';
	$company = mb_substr( sanitize_text_field( $d['company'] ?? '' ), 0, 160 );
	$lang    = sanitize_text_field( $d['language'] ?? '' );
	$message = mb_substr( sanitize_textarea_field( $d['message'] ?? '' ), 0, 4000 );

	$subject = 'Haemun inquiry: ' . $type . ' from ' . $name;
	$body    = "Name: $name\nEmail: $email\nI am: $type\nCompany: " . ( $company ?: '-' ) . "\nLanguage: " . ( $lang ?: '-' ) . "\n\n" . ( $message && '-' !== $message ? $message : '(no message)' );

	// Saved copy first, so the inquiry survives any email trouble.
	$saved = wp_insert_post( [
		'post_type'    => 'haemun_inquiry',
		'post_status'  => 'private',
		'post_title'   => $subject,
		'post_content' => $body,
	] );

	$mailed = wp_mail( 'info@haemun.com', $subject, $body, [ 'Reply-To: ' . $name . ' <' . $email . '>' ] );

	if ( $mailed || ( $saved && ! is_wp_error( $saved ) ) ) {
		return new WP_REST_Response( [ 'ok' => true, 'mailed' => (bool) $mailed ], 200 );
	}
	return new WP_REST_Response( [ 'ok' => false, 'error' => 'server' ], 500 );
}
