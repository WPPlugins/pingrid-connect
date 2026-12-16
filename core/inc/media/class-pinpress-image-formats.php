<?php
/**
 * Image sizes and output format for pins.
 *
 * Registers the responsive width ladder used by the masonry grid and asks
 * WordPress to emit modern formats for generated sub-sizes. The uploaded
 * original is never rewritten, so nothing is lost and the change can be
 * undone by regenerating thumbnails.
 *
 * @package Pingrid_Core
 * @since   2.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Responsive sizes and format negotiation.
 */
final class Pinpress_Image_Formats {

	/**
	 * Width ladder available on every install.
	 *
	 * Name maps to [ width, max height ]. Heights are generous caps rather
	 * than crops: pins keep their aspect ratio, which is what stops the grid
	 * from shifting as images load.
	 *
	 * @var array<string, array{0:int,1:int}>
	 */
	private const SIZES_FREE = array(
		'pin-small'  => array( 400, 800 ),
		'pin-medium' => array( 800, 1600 ),
		'pin-large'  => array( 1600, 3200 ),
	);

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'after_setup_theme', array( __CLASS__, 'register_sizes' ), 20 );
		add_filter( 'image_editor_output_format', array( __CLASS__, 'output_format' ) );
		add_filter( 'wp_calculate_image_sizes', array( __CLASS__, 'grid_sizes_attribute' ), 10, 5 );
	}

	/**
	 * Register the pin width ladder.
	 *
	 * Runs late on after_setup_theme so a theme that declares the same names
	 * has already had its say and ours becomes the canonical definition.
	 *
	 * @return void
	 */
	public static function register_sizes(): void {
		foreach ( self::SIZES_FREE as $name => $dimensions ) {
			add_image_size( $name, $dimensions[0], $dimensions[1], false );
		}
	}

	/**
	 * All pin size names currently registered.
	 *
	 * @return string[]
	 */
	public static function size_names(): array {
		/**
		 * Filter the list of registered pin image-size names.
		 *
		 * The paid build adds a denser width ladder through this filter.
		 *
		 * @since 2.0.0
		 *
		 * @param string[] $names Registered pin size names.
		 */
		return (array) apply_filters( 'pinpress_pin_size_names', array_keys( self::SIZES_FREE ) );
	}

	/**
	 * Choose the output format for generated sub-sizes.
	 *
	 * Only sub-sizes are affected. The uploaded file keeps its original
	 * format and bytes.
	 *
	 * @param array<string, string> $formats Map of source mime to output mime.
	 * @return array<string, string>
	 */
	public static function output_format( $formats ) {
		if ( ! is_array( $formats ) ) {
			$formats = array();
		}

		$target = self::preferred_format();

		if ( '' === $target ) {
			return $formats;
		}

		$formats['image/jpeg'] = $target;
		$formats['image/png']  = $target;

		return $formats;
	}

	/**
	 * The best format this build writes for generated sub-sizes.
	 *
	 * WebP where the imaging library supports it, otherwise no conversion.
	 * The paid build upgrades this to AVIF through the image_editor_output_format
	 * filter, so nothing here needs to know AVIF exists.
	 *
	 * @return string Mime type, or an empty string to leave images untouched.
	 */
	public static function preferred_format(): string {
		$settings = get_option( 'pinpress_settings', array() );
		$mode     = is_array( $settings ) && isset( $settings['image_format'] )
			? (string) $settings['image_format']
			: 'auto';

		if ( 'original' === $mode ) {
			return '';
		}

		if ( self::supports( 'image/webp' ) ) {
			return 'image/webp';
		}

		return '';
	}

	/**
	 * Whether the active image editor can write a mime type.
	 *
	 * @param string $mime Mime type to test.
	 * @return bool
	 */
	public static function supports( string $mime ): bool {
		static $cache = array();

		if ( isset( $cache[ $mime ] ) ) {
			return $cache[ $mime ];
		}

		$cache[ $mime ] = (bool) wp_image_editor_supports(
			array( 'mime_type' => $mime )
		);

		return $cache[ $mime ];
	}

	/**
	 * Give pins inside the masonry grid a truthful sizes attribute.
	 *
	 * The grid lays out fixed-width columns, so the browser should be told
	 * the column width rather than the default "100vw", which makes it pick
	 * an image several times larger than it will paint.
	 *
	 * @param string       $sizes         Generated sizes attribute.
	 * @param array|string $size          Requested size.
	 * @param string|null  $image_src     Image source URL.
	 * @param array|null   $image_meta    Attachment metadata.
	 * @param int          $attachment_id Attachment ID.
	 * @return string
	 */
	public static function grid_sizes_attribute( $sizes, $size, $image_src = null, $image_meta = null, $attachment_id = 0 ) {
		$name = is_string( $size ) ? $size : '';

		if ( ! in_array( $name, self::size_names(), true ) ) {
			return $sizes;
		}

		$column = (int) pinpress_get_setting( 'grid_column_width', 236 );
		$column = max( 150, min( 500, $column ) );

		/*
		 * Below the column width plus a gutter the grid collapses to a single
		 * column, so the image really does span the viewport there.
		 */
		return sprintf(
			'(max-width: %1$dpx) 100vw, %2$dpx',
			$column * 2,
			$column
		);
	}
}
