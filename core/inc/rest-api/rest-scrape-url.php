<?php
/**
 * REST API endpoint: Scrape URL for bookmarklet / "Save from web" flow.
 *
 * Fetches a remote webpage and extracts images + metadata so the user
 * can pick an image to create a Pin from an external URL.
 *
 * @package Pingrid_Core
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', 'pinpress_register_scrape_url_endpoint' );

/**
 * Register the scrape-url REST route.
 */
function pinpress_register_scrape_url_endpoint(): void {
	register_rest_route( 'pinpress/v1', '/scrape-url', array(
		'methods'             => 'POST',
		'callback'            => 'pinpress_rest_scrape_url',
		'permission_callback' => function () {
			return is_user_logged_in()
				&& function_exists( 'pinpress_user_can_create_pin' )
				&& pinpress_user_can_create_pin();
		},
		'args' => array(
			'url' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'esc_url_raw',
			),
		),
	) );
}

/**
 * Handle the scrape-url request.
 *
 * @param WP_REST_Request $request The incoming request.
 * @return WP_REST_Response|WP_Error
 */
function pinpress_rest_scrape_url( WP_REST_Request $request ) {
	$url = $request->get_param( 'url' );

	// 1. Validate URL.
	if ( ! $url || ! wp_http_validate_url( $url ) ) {
		return new WP_Error(
			'invalid_url',
			__( 'Please enter a valid URL.', 'pingrid-connect' ),
			array( 'status' => 400 )
		);
	}

	// Block non-http(s) schemes.
	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error(
			'invalid_scheme',
			__( 'Only HTTP and HTTPS URLs are supported.', 'pingrid-connect' ),
			array( 'status' => 400 )
		);
	}

	// SSRF protection: block private IPs.
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( pinpress_is_private_host( $host ) ) {
		return new WP_Error(
			'blocked_host',
			__( 'This URL cannot be accessed.', 'pingrid-connect' ),
			array( 'status' => 403 )
		);
	}

	// Block scraping own site.
	if ( strpos( $url, home_url() ) === 0 ) {
		return new WP_Error(
			'self_url',
			__( 'You cannot scrape your own site.', 'pingrid-connect' ),
			array( 'status' => 400 )
		);
	}

	// 2. Rate limiting (10 per minute per user).
	$user_id    = get_current_user_id();
	$rate_key   = 'pinpress_scrape_' . $user_id;
	$rate_count = (int) get_transient( $rate_key );

	if ( $rate_count >= 10 ) {
		return new WP_Error(
			'rate_limited',
			__( 'Too many requests. Please wait a moment.', 'pingrid-connect' ),
			array( 'status' => 429 )
		);
	}

	set_transient( $rate_key, $rate_count + 1, MINUTE_IN_SECONDS );

	// 3. Check cache.
	$cache_key = 'pinpress_scrape_' . md5( $url );
	$cached    = get_transient( $cache_key );

	if ( false !== $cached ) {
		return new WP_REST_Response( $cached, 200 );
	}

	/*
	 * 4. The service first, when this site is licensed for it.
	 *
	 * It can reach pages this host cannot, and its parser is corrected
	 * centrally when a large site changes its markup, rather than waiting
	 * for everyone to press update. Only URLs come back; the image itself is
	 * still downloaded by this site, so nothing is proxied.
	 *
	 * Any failure falls through to the local path, which still works.
	 */
	if ( class_exists( 'Pinpress_Cloud' ) ) {
		$remote = Pinpress_Cloud::fetch_page( $url );

		if ( is_array( $remote ) && ! empty( $remote['images'] ) ) {
			set_transient( $cache_key, $remote, HOUR_IN_SECONDS );

			return new WP_REST_Response( $remote, 200 );
		}
	}

	/*
	 * Read the page from this server. There is no daily cap: abuse is bounded
	 * by the per-minute, per-member limit above.
	 *
	 * Follow the redirect chain ourselves, validating every hop, because
	 * WordPress does not re-check redirect targets. Then fetch the final,
	 * validated URL with redirects disabled so the parsed body it reflects
	 * back can never come from an internal address.
	 */
	$safe_url = pinpress_resolve_safe_url( $url, 3 );
	if ( is_wp_error( $safe_url ) ) {
		return new WP_Error(
			'fetch_blocked',
			__( 'This URL cannot be accessed.', 'pingrid-connect' ),
			array( 'status' => 422 )
		);
	}
	$url = $safe_url;

	$response = wp_safe_remote_get( $url, array(
		'timeout'              => 10,
		'redirection'          => 0,
		'reject_unsafe_urls'   => true,
		'user-agent'           => 'Mozilla/5.0 (compatible; Pingrid/1.0)',
		'headers'              => array( 'Accept' => 'text/html' ),
		'limit_response_size'  => 2 * 1024 * 1024, // 2 MB max.
	) );

	if ( is_wp_error( $response ) ) {
		return new WP_Error(
			'fetch_failed',
			__( 'Could not fetch the URL. Please check it and try again.', 'pingrid-connect' ),
			array( 'status' => 422 )
		);
	}

	$status_code = wp_remote_retrieve_response_code( $response );

	if ( $status_code < 200 || $status_code >= 400 ) {
		return new WP_Error(
			'fetch_error',
			/* translators: %d: HTTP status code */
			sprintf( __( 'The URL returned an error (HTTP %d).', 'pingrid-connect' ), $status_code ),
			array( 'status' => 422 )
		);
	}

	$html = wp_remote_retrieve_body( $response );

	if ( empty( $html ) ) {
		return new WP_Error(
			'empty_response',
			__( 'The URL returned an empty page.', 'pingrid-connect' ),
			array( 'status' => 422 )
		);
	}

	// 5. Parse HTML.
	$result = pinpress_parse_page_html( $html, $url );

	// 6. Cache for 1 hour.
	set_transient( $cache_key, $result, HOUR_IN_SECONDS );

	return new WP_REST_Response( $result, 200 );
}

/**
 * Parse page HTML and extract images + metadata.
 *
 * @param string $html     Raw HTML content.
 * @param string $base_url The URL the HTML was fetched from.
 * @return array {
 *     @type string $title       Page title.
 *     @type string $description Page description.
 *     @type array  $images      Array of image objects with url, width, height.
 *     @type string $favicon     Favicon URL.
 *     @type string $site_name   Site name from OG tags.
 * }
 */
function pinpress_parse_page_html( string $html, string $base_url ): array {
	$result = array(
		'title'       => '',
		'description' => '',
		'images'      => array(),
		'favicon'     => '',
		'site_name'   => '',
	);

	// Suppress DOMDocument warnings for malformed HTML.
	libxml_use_internal_errors( true );

	$doc = new DOMDocument();
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

	libxml_clear_errors();

	// Title.
	$title_nodes = $doc->getElementsByTagName( 'title' );
	if ( $title_nodes->length > 0 ) {
		$result['title'] = trim( $title_nodes->item( 0 )->textContent );
	}

	// Meta tags.
	$metas     = $doc->getElementsByTagName( 'meta' );
	$og_images = array();

	foreach ( $metas as $meta ) {
		$name     = strtolower( $meta->getAttribute( 'name' ) );
		$property = strtolower( $meta->getAttribute( 'property' ) );
		$content  = $meta->getAttribute( 'content' );

		if ( ! $content ) {
			continue;
		}

		// Standard meta description.
		if ( 'description' === $name && ! $result['description'] ) {
			$result['description'] = trim( $content );
		}

		// Open Graph.
		if ( 'og:title' === $property && ! $result['title'] ) {
			$result['title'] = trim( $content );
		}
		if ( 'og:description' === $property && ! $result['description'] ) {
			$result['description'] = trim( $content );
		}
		if ( 'og:image' === $property ) {
			$og_images[] = pinpress_resolve_url( $content, $base_url );
		}
		if ( 'og:site_name' === $property ) {
			$result['site_name'] = trim( $content );
		}

		// Twitter card.
		if ( 'twitter:image' === $name ) {
			$og_images[] = pinpress_resolve_url( $content, $base_url );
		}
	}

	// Favicon.
	$links = $doc->getElementsByTagName( 'link' );
	foreach ( $links as $link ) {
		$rel = strtolower( $link->getAttribute( 'rel' ) );
		if ( in_array( $rel, array( 'icon', 'shortcut icon', 'apple-touch-icon' ), true ) ) {
			$result['favicon'] = pinpress_resolve_url( $link->getAttribute( 'href' ), $base_url );
			break;
		}
	}

	// All <img> tags.
	$page_images = array();
	$imgs        = $doc->getElementsByTagName( 'img' );

	foreach ( $imgs as $img ) {
		$src = $img->getAttribute( 'src' );

		if ( ! $src ) {
			// Try lazy-loading attributes.
			$src = $img->getAttribute( 'data-src' )
				?: $img->getAttribute( 'data-lazy-src' )
				?: '';
		}

		if ( ! $src ) {
			continue;
		}

		$resolved = pinpress_resolve_url( $src, $base_url );
		if ( $resolved ) {
			$page_images[] = $resolved;
		}
	}

	// Combine: OG images first, then page images. Deduplicate.
	$all_images = array_unique( array_merge( $og_images, $page_images ) );

	// Filter out junk (icons, tracking pixels, sprites, etc.).
	$skip_patterns = array(
		'/icon', '/logo', '/sprite', '/pixel', '/1x1',
		'/spacer', '/blank', '/tracking', '.gif', 'data:', 'svg+xml',
	);

	$filtered = array();
	foreach ( $all_images as $img_url ) {
		$lower = strtolower( $img_url );
		$skip  = false;

		foreach ( $skip_patterns as $pattern ) {
			if ( strpos( $lower, $pattern ) !== false ) {
				$skip = true;
				break;
			}
		}

		// Skip data: URIs.
		if ( strpos( $img_url, 'data:' ) === 0 ) {
			$skip = true;
		}

		if ( ! $skip ) {
			$filtered[] = $img_url;
		}
	}

	// Cap at 30 candidates.
	$filtered = array_slice( $filtered, 0, 30 );

	/*
	 * Build the image list from the page markup alone. We deliberately do not
	 * fetch each candidate to measure it: that would mean this server opening a
	 * request to every image host the page references, which is exactly the
	 * out-of-band fetching we must not do. The browser sizes the image the
	 * member actually picks.
	 */
	$images = array();
	foreach ( $filtered as $img_url ) {
		$images[] = array(
			'url'    => esc_url( $img_url ),
			'width'  => 0,
			'height' => 0,
		);
	}

	// Mark OG images for sorting priority.
	foreach ( $images as &$img ) {
		$img['is_og'] = in_array( $img['url'], $og_images, true );
	}
	unset( $img );

	// Sort: OG first, then by area (larger first).
	usort( $images, function ( $a, $b ) {
		if ( $a['is_og'] !== $b['is_og'] ) {
			return $a['is_og'] ? -1 : 1;
		}
		return ( $b['width'] * $b['height'] ) - ( $a['width'] * $a['height'] );
	} );

	// Remove internal is_og flag from output.
	$images = array_map( function ( $img ) {
		unset( $img['is_og'] );
		return $img;
	}, $images );

	$result['images']      = $images;
	$result['title']       = sanitize_text_field( $result['title'] );
	$result['description'] = sanitize_text_field( $result['description'] );
	$result['site_name']   = sanitize_text_field( $result['site_name'] );

	return $result;
}

/**
 * Resolve a possibly-relative URL against a base URL.
 *
 * @param string $relative The URL to resolve (may be relative).
 * @param string $base     The base URL for resolution.
 * @return string Absolute URL, or empty string on failure.
 */
function pinpress_resolve_url( string $relative, string $base ): string {
	if ( ! $relative ) {
		return '';
	}

	// Already absolute.
	if ( preg_match( '#^https?://#i', $relative ) ) {
		return $relative;
	}

	// Protocol-relative.
	if ( strpos( $relative, '//' ) === 0 ) {
		return 'https:' . $relative;
	}

	// Build base root from the provided base URL.
	$parts     = wp_parse_url( $base );
	$base_root = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );

	// Relative to root.
	if ( strpos( $relative, '/' ) === 0 ) {
		return $base_root . $relative;
	}

	// Relative to current path.
	$base_path = isset( $parts['path'] ) ? dirname( $parts['path'] ) : '';
	return $base_root . $base_path . '/' . $relative;
}

/**
 * Check if a hostname resolves to a private/reserved IP address (SSRF protection).
 *
 * @param string $host The hostname to check.
 * @return bool True if the host is private/reserved and should be blocked.
 */
function pinpress_is_private_host( string $host ): bool {
	/*
	 * Normalise before any comparison. A trailing dot ("127.0.0.1.") and IPv6
	 * brackets ("[::1]") both slip past the literal list below AND past
	 * FILTER_VALIDATE_IP, so without this they read as ordinary public names.
	 */
	$host = strtolower( rtrim( trim( $host, '[]' ), '.' ) );

	if ( ! $host ) {
		return true;
	}

	// Block obvious localhost/loopback hostnames.
	$blocked = array( 'localhost', '127.0.0.1', '::1', '0.0.0.0', '0:0:0:0:0:0:0:1' );
	if ( in_array( $host, $blocked, true ) ) {
		return true;
	}

	// If the host is already an IP address, check it directly.
	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return pinpress_is_private_ip( $host );
	}

	// For hostnames: only block if the host looks like an internal name
	// (no dots = likely internal hostname like "db" or "redis").
	if ( strpos( $host, '.' ) === false ) {
		return true;
	}

	/*
	 * DNS resolution can return misleading results in containerised dev
	 * environments (Docker, Studio, LocalWP). A developer who genuinely needs
	 * to fetch from such a host can opt out with PINPRESS_ALLOW_LOCAL_FETCH.
	 * The general WP_DEBUG flag must never disable an SSRF control: countless
	 * production sites leave it on, and doing so opened the guard to any
	 * attacker-controlled DNS name resolving to an internal address.
	 */
	if ( defined( 'PINPRESS_ALLOW_LOCAL_FETCH' ) && PINPRESS_ALLOW_LOCAL_FETCH ) {
		return false;
	}

	// Production: resolve EVERY A and AAAA record and block if any is private.
	// gethostbyname() returns IPv4 only, so an internal host with just an AAAA
	// record would otherwise be treated as public.
	$ips = pinpress_resolve_host_ips( $host );
	if ( empty( $ips ) ) {
		/*
		 * Fail CLOSED: refuse what we cannot prove is public. A host that does
		 * not resolve could not have been fetched anyway, so this costs no real
		 * functionality, and it removes the hole where a disabled or failing
		 * resolver silently turned every name into "public".
		 */
		return true;
	}

	foreach ( $ips as $resolved_ip ) {
		if ( pinpress_is_private_ip( $resolved_ip ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Resolve a hostname to every IPv4 (A) and IPv6 (AAAA) address it points at.
 *
 * @param string $host Hostname.
 * @return string[] Unique IP strings (may be empty if it does not resolve).
 */
function pinpress_resolve_host_ips( string $host ): array {
	$ips = array();

	if ( function_exists( 'dns_get_record' ) ) {
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- lookup failure is handled by the empty check below.
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( ! empty( $record['ip'] ) ) {
					$ips[] = $record['ip'];
				}
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}
	}

	if ( empty( $ips ) ) {
		$v4 = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is handled by the caller; the warning would corrupt JSON responses.
		if ( is_array( $v4 ) ) {
			$ips = $v4;
		}
	}

	return array_values( array_unique( array_filter( $ips ) ) );
}

/**
 * Resolve a URL's redirect chain safely, validating the host of EVERY hop.
 *
 * WordPress DOES re-validate redirect targets - but only for wp_safe_remote_*,
 * which register WP_Http::validate_redirects on requests.before_redirect. The
 * plain wp_remote_* helpers never register it, and wp_http_validate_url() does
 * not block 169.254/16 or 100.64/10 either way. So we follow the chain
 * ourselves with redirection disabled and refuse any hop whose host resolves
 * private, using our own stricter classifier.
 *
 * @param string $url           Starting URL.
 * @param int    $max_redirects Maximum hops to follow.
 * @return string|WP_Error The final, safe URL, or WP_Error if any hop is unsafe.
 */
function pinpress_resolve_safe_url( string $url, int $max_redirects = 3 ) {
	for ( $hop = 0; $hop <= $max_redirects; $hop++ ) {
		$host = (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' );
		if ( ! wp_http_validate_url( $url ) || pinpress_is_private_host( $host ) ) {
			return new WP_Error( 'pinpress_blocked_host', __( 'This URL cannot be accessed.', 'pingrid-connect' ) );
		}

		$response = wp_remote_head( $url, array(
			'timeout'            => 8,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'user-agent'         => 'Mozilla/5.0 (compatible; Pingrid/1.0)',
		) );

		// A server that refuses HEAD is not redirecting; the host is validated,
		// so this URL is the safe endpoint for the caller's own request.
		if ( is_wp_error( $response ) ) {
			return $url;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 300 || $code >= 400 ) {
			return $url;
		}

		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( '' === $location ) {
			return $url;
		}

		$url = class_exists( 'WP_Http' ) ? WP_Http::make_absolute_url( $location, $url ) : $location;
	}

	return new WP_Error( 'pinpress_too_many_redirects', __( 'Too many redirects.', 'pingrid-connect' ) );
}

/**
 * Force redirects off for a single controlled request (SSRF hardening).
 *
 * @param array $args HTTP request args.
 * @return array
 */
function pinpress_within_rate_limit( string $bucket, int $limit ): bool {
	$key = 'pinpress_rl_' . $bucket . '_' . get_current_user_id();

	/*
	 * Prefer the object cache's atomic increment. The read-then-write transient
	 * pattern lets N concurrent requests all read the same value and all write
	 * value+1, so the real ceiling becomes limit + concurrency rather than limit.
	 */
	if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
		wp_cache_add( $key, 0, 'pinpress', MINUTE_IN_SECONDS );
		$count = wp_cache_incr( $key, 1, 'pinpress' );

		if ( false !== $count ) {
			return $count <= $limit;
		}
	}

	$count = (int) get_transient( $key );

	if ( $count >= $limit ) {
		return false;
	}

	set_transient( $key, $count + 1, MINUTE_IN_SECONDS );

	return true;
}

/**
 * Force redirects off for a single controlled request (SSRF hardening).
 *
 * @param array $args HTTP request args.
 * @return array
 */
function pinpress_force_no_redirect( $args ) {
	$args['redirection'] = 0;

	/*
	 * download_url() streams the whole body to disk and only then does anyone
	 * check its size, so a validated public host serving an endless stream
	 * would fill the temp directory at line rate. Cap it in the same window we
	 * already control.
	 */
	$args['limit_response_size'] = 20 * 1024 * 1024;

	return $args;
}

/**
 * Check if an IP address is private or reserved.
 *
 * @param string $ip IP address.
 * @return bool True if private/reserved.
 */
function pinpress_is_private_ip( string $ip ): bool {
	// Loopback.
	if ( strpos( $ip, '127.' ) === 0 || $ip === '::1' ) {
		return true;
	}

	/*
	 * Ranges PHP's filter flags do NOT cover but which reach infrastructure.
	 * 100.64/10 is carrier-grade NAT: Alibaba Cloud's metadata service lives at
	 * 100.100.100.200 and managed-Kubernetes pod networks sit in there too, so
	 * without this a plain request reaches cloud credentials with no redirect
	 * involved. 192.0.0/24 and 198.18/15 are IETF special-use, 224/4 is
	 * multicast, and NAT64 / 6to4 wrap an IPv4 address inside an IPv6 one.
	 */
	$extra_ranges = array(
		'100.64.0.0/10',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'64:ff9b::/96',
		'2002::/16',
		'2001:db8::/32',
		'100::/64',
	);

	foreach ( $extra_ranges as $cidr ) {
		if ( pinpress_ip_in_cidr( $ip, $cidr ) ) {
			return true;
		}
	}

	$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
	if ( defined( 'FILTER_FLAG_NO_LOOPBACK' ) ) {
		$flags |= FILTER_FLAG_NO_LOOPBACK;
	}

	return ! filter_var( $ip, FILTER_VALIDATE_IP, $flags );
}

/**
 * Whether an IP address falls inside a CIDR block (IPv4 or IPv6).
 *
 * @param string $ip   IP address.
 * @param string $cidr CIDR block, e.g. 100.64.0.0/10.
 * @return bool
 */
function pinpress_ip_in_cidr( string $ip, string $cidr ): bool {
	if ( false === strpos( $cidr, '/' ) ) {
		return $ip === $cidr;
	}

	list( $subnet, $bits ) = explode( '/', $cidr, 2 );
	$bits = (int) $bits;

	$ip_bin     = @inet_pton( $ip );     // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is handled below.
	$subnet_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is handled below.

	// Different families (v4 vs v6) can never match.
	if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
		return false;
	}

	$whole_bytes = intdiv( $bits, 8 );
	$rest_bits   = $bits % 8;

	if ( $whole_bytes > 0 && 0 !== substr_compare( $ip_bin, substr( $subnet_bin, 0, $whole_bytes ), 0, $whole_bytes ) ) {
		return false;
	}

	if ( $rest_bits > 0 && isset( $ip_bin[ $whole_bytes ], $subnet_bin[ $whole_bytes ] ) ) {
		$mask = chr( ( 0xFF << ( 8 - $rest_bits ) ) & 0xFF );
		if ( ( $ip_bin[ $whole_bytes ] & $mask ) !== ( $subnet_bin[ $whole_bytes ] & $mask ) ) {
			return false;
		}
	}

	return true;
}
