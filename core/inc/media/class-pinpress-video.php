<?php
/**
 * Video pin support.
 *
 * Centralises which video formats a site accepts and how a poster frame is
 * obtained. Every common web video container is accepted, and a poster frame
 * is extracted automatically when the server has ffmpeg available.
 *
 * @package Pingrid_Core
 * @since   2.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Video format rules and poster extraction.
 */
final class Pinpress_Video {

	/**
	 * Accepted video containers, mime type to extension.
	 *
	 * The upload and sideload handlers process video generically, so every
	 * common container is accepted; the list exists only to keep uploads to
	 * real video types.
	 *
	 * @var array<string, string>
	 */
	private const FORMATS = array(
		'video/mp4'       => 'mp4',
		'video/webm'      => 'webm',
		'video/quicktime' => 'mov',
		'video/x-m4v'     => 'm4v',
		'video/ogg'       => 'ogv',
	);

	/**
	 * Seconds into the clip to grab the poster from.
	 *
	 * The first frame is very often black or a fade-in, which makes a useless
	 * thumbnail in a grid.
	 *
	 * @var string
	 */
	private const POSTER_TIMESTAMP = '00:00:01';

	/**
	 * Accepted video mime types for this site.
	 *
	 * @return string[]
	 */
	public static function allowed_mimes(): array {
		/**
		 * Filter the video mime types a site accepts.
		 *
		 * @since 2.0.0
		 *
		 * @param string[] $mimes Accepted mime types.
		 */
		return apply_filters( 'pinpress_allowed_video_mimes', array_keys( self::FORMATS ) );
	}

	/**
	 * Accepted video file extensions for this site.
	 *
	 * @return string[]
	 */
	public static function allowed_extensions(): array {
		/**
		 * Filter the video file extensions a site accepts.
		 *
		 * @since 2.0.0
		 *
		 * @param string[] $extensions Accepted file extensions.
		 */
		return apply_filters( 'pinpress_allowed_video_extensions', array_values( self::FORMATS ) );
	}

	/**
	 * Accepted video formats as a mime type to extension map.
	 *
	 * @return array<string, string>
	 */
	public static function mime_extension_map(): array {
		/**
		 * Filter the accepted video mime-to-extension map.
		 *
		 * @since 2.0.0
		 *
		 * @param array<string,string> $map Mime type to extension.
		 */
		return apply_filters( 'pinpress_video_mime_extension_map', self::FORMATS );
	}

	/**
	 * Whether a mime type is an accepted video format here.
	 *
	 * @param string $mime Mime type to test.
	 * @return bool
	 */
	public static function is_allowed( string $mime ): bool {
		return in_array( $mime, self::allowed_mimes(), true );
	}

	/**
	 * Whether a mime type is a video format Pingrid accepts here.
	 *
	 * @param string $mime Mime type to test.
	 * @return bool
	 */
	public static function is_known_video( string $mime ): bool {
		$map = self::mime_extension_map();
		return isset( $map[ $mime ] );
	}

	/**
	 * Human-readable list of accepted formats, for error messages.
	 *
	 * @return string
	 */
	public static function format_list(): string {
		return strtoupper( implode( ', ', self::allowed_extensions() ) );
	}

	/**
	 * Whether this site can extract a poster frame by itself.
	 *
	 * @return bool
	 */
	public static function can_extract_poster(): bool {
		if ( ! (bool) pinpress_get_setting( 'video_poster_auto', true ) ) {
			return false;
		}

		return '' !== self::ffmpeg_path();
	}

	/**
	 * Extract a poster frame and add it to the media library.
	 *
	 * @param int $video_id Attachment ID of the uploaded video.
	 * @return int|WP_Error Attachment ID of the poster, or an error.
	 */
	public static function generate_poster( int $video_id ) {
		if ( ! self::can_extract_poster() ) {
			return new WP_Error(
				'pinpress_no_ffmpeg',
				__( 'Automatic poster frames are not available on this server.', 'pingrid-connect' )
			);
		}

		$video_id = (int) $video_id;
		$source   = get_attached_file( $video_id );

		if ( ! $source || ! file_exists( $source ) ) {
			return new WP_Error( 'pinpress_video_missing', __( 'Video file not found.', 'pingrid-connect' ) );
		}

		// Only ever read from inside the uploads directory.
		$uploads = wp_get_upload_dir();
		$basedir = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );

		if ( ! str_starts_with( wp_normalize_path( $source ), $basedir ) ) {
			return new WP_Error(
				'pinpress_video_outside_uploads',
				__( 'Video file is outside the uploads directory.', 'pingrid-connect' )
			);
		}

		$target = wp_tempnam( 'pinpress-poster' ) . '.jpg';

		$command = sprintf(
			'%s -y -ss %s -i %s -frames:v 1 -q:v 3 %s 2>&1',
			escapeshellarg( self::ffmpeg_path() ),
			escapeshellarg( self::POSTER_TIMESTAMP ),
			escapeshellarg( $source ),
			escapeshellarg( $target )
		);

		$output = array();
		$status = 0;

		exec( $command, $output, $status );

		if ( 0 !== $status || ! file_exists( $target ) || filesize( $target ) < 1 ) {
			self::cleanup( $target );

			return new WP_Error(
				'pinpress_poster_failed',
				__( 'Could not read a frame from this video.', 'pingrid-connect' )
			);
		}

		// Loaded here and used immediately: media_handle_sideload lives in these
		// admin includes, which a front-end request has not loaded.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$poster_id = media_handle_sideload(
			array(
				'name'     => 'poster-' . $video_id . '.jpg',
				'tmp_name' => $target,
			),
			0,
			null,
			array( 'post_title' => get_the_title( $video_id ) )
		);

		// media_handle_sideload moves the file, but clean up if it did not.
		self::cleanup( $target );

		if ( is_wp_error( $poster_id ) ) {
			return $poster_id;
		}

		return (int) $poster_id;
	}

	/**
	 * Locate a usable ffmpeg binary.
	 *
	 * Returns an empty string when ffmpeg is missing or the host forbids
	 * process execution, which is the common case on shared hosting.
	 *
	 * @return string Absolute path, or an empty string.
	 */
	public static function ffmpeg_path(): string {
		static $resolved = null;

		if ( null !== $resolved ) {
			return $resolved;
		}

		$resolved = '';

		if ( ! self::can_exec() ) {
			return $resolved;
		}

		$configured = trim( (string) pinpress_get_setting( 'video_ffmpeg_path', '' ) );

		if ( '' !== $configured ) {
			$resolved = is_executable( $configured ) ? $configured : '';
			return $resolved;
		}

		$candidates = array( '/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg' );

		foreach ( $candidates as $candidate ) {
			if ( is_executable( $candidate ) ) {
				$resolved = $candidate;
				return $resolved;
			}
		}

		return $resolved;
	}

	/**
	 * Whether PHP may start external processes.
	 *
	 * @return bool
	 */
	private static function can_exec(): bool {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}

		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		return ! in_array( 'exec', $disabled, true );
	}

	/**
	 * Remove a temporary file if it is still there.
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	private static function cleanup( string $path ): void {
		if ( '' !== $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
