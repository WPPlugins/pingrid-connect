<?php
/**
 * AJAX Submission Functionality.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle Create Pin AJAX request.
 */
function pinpress_core_ajax_create_pin() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	pinpress_require_pin_creation_rights();

	$title            = isset( $_POST['pin_title'] ) ? sanitize_text_field( wp_unslash( $_POST['pin_title'] ) ) : '';
	$description      = isset( $_POST['pin_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pin_description'] ) ) : '';
	$board_id         = isset( $_POST['pin_board'] ) ? absint( $_POST['pin_board'] ) : 0;
	$source_url       = isset( $_POST['pin_source_url'] ) ? esc_url_raw( wp_unslash( $_POST['pin_source_url'] ) ) : '';
	$new_board        = isset( $_POST['new_board_name'] ) ? sanitize_text_field( wp_unslash( $_POST['new_board_name'] ) ) : '';
	$topics_json      = isset( $_POST['pin_topics'] ) ? wp_unslash( $_POST['pin_topics'] ) : '';
	$fetched_media_url = isset( $_POST['fetched_media_url'] ) ? esc_url_raw( wp_unslash( $_POST['fetched_media_url'] ) ) : '';
	$generated_id      = isset( $_POST['pin_generated_id'] ) ? absint( $_POST['pin_generated_id'] ) : 0;

	// A generated image is an attachment the member just made: it must be theirs and an image.
	if ( $generated_id ) {
		$gen_post = get_post( $generated_id );
		if ( ! $gen_post || 'attachment' !== $gen_post->post_type || (int) $gen_post->post_author !== get_current_user_id() || ! wp_attachment_is_image( $generated_id ) ) {
			$generated_id = 0;
		}
	}

	// Accept image_url from "Save from web" / bookmarklet flow as alternative to fetched_media_url.
	if ( empty( $fetched_media_url ) && ! empty( $_POST['image_url'] ) ) {
		$image_url_raw = esc_url_raw( wp_unslash( $_POST['image_url'] ) );
		if ( $image_url_raw && wp_http_validate_url( $image_url_raw ) ) {
			// SSRF protection.
			$image_host = wp_parse_url( $image_url_raw, PHP_URL_HOST );
			if ( function_exists( 'pinpress_is_private_host' ) && pinpress_is_private_host( $image_host ) ) {
				wp_send_json_error( array( 'message' => __( 'This image URL cannot be accessed.', 'pingrid-connect' ) ) );
			}
			$fetched_media_url = $image_url_raw;
		} else {
			wp_send_json_error( array( 'message' => __( 'Invalid image URL.', 'pingrid-connect' ) ) );
		}
	}

	/*
	 * Any fetched URL - from the standard "fetch from URL" field or the
	 * bookmarklet - is fetched server side, so it must clear the same SSRF
	 * checks as the bookmarklet path. Applied once here so no route can slip
	 * an internal address (metadata endpoints, private ranges) past it.
	 */
	if ( ! empty( $fetched_media_url ) ) {
		if ( ! wp_http_validate_url( $fetched_media_url ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid media URL.', 'pingrid-connect' ) ) );
		}
		$fetched_host = wp_parse_url( $fetched_media_url, PHP_URL_HOST );
		if ( function_exists( 'pinpress_is_private_host' ) && pinpress_is_private_host( (string) $fetched_host ) ) {
			wp_send_json_error( array( 'message' => __( 'This media URL cannot be accessed.', 'pingrid-connect' ) ) );
		}
	}

	// Validation
	if ( empty( $title ) ) {
		wp_send_json_error( array( 'message' => __( 'Title is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $title ) > 100 ) {
		wp_send_json_error( array( 'message' => __( 'Title must be less than 100 characters.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $description ) > 500 ) {
		wp_send_json_error( array( 'message' => __( 'Description must be less than 500 characters.', 'pingrid-connect' ) ) );
	}

	/*
	 * Destinations that unrelated sites have already removed as spam. The
	 * check is a lookup in a locally cached list, so it costs nothing and
	 * still works while the service is unreachable.
	 *
	 * Absent entirely from the free build, which is why the class is asked
	 * for rather than assumed: a submission form must still accept a pin on
	 * a site that has no network to ask.
	 */
	if ( '' !== $source_url && class_exists( 'Pinpress_Cloud' ) && Pinpress_Cloud::is_known_spam( $source_url ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'That destination link has been reported as spam by other sites and cannot be used.', 'pingrid-connect' ),
			)
		);
	}

	// Duplicate pin detection - prevent same user from creating pins with identical titles within 5 minutes.
	$existing = get_posts( array(
		'post_type'        => 'post',
		'post_status'      => 'any',
		'author'           => get_current_user_id(),
		'title'            => $title,
		'date_query'       => array(
			array( 'after' => '5 minutes ago' ),
		),
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'suppress_filters' => false,
	) );

	if ( ! empty( $existing ) ) {
		wp_send_json_error( array( 'message' => __( 'A pin with this title was recently created. Please wait before creating another.', 'pingrid-connect' ) ) );
	}

	// Check for media - either file upload OR fetched URL
	$has_file_upload = ! empty( $_FILES['pin_image'] ) && ! empty( $_FILES['pin_image']['name'] );
	$has_fetched_url = ! empty( $fetched_media_url );

	if ( ! $has_file_upload && ! $has_fetched_url && ! $generated_id ) {
		wp_send_json_error( array( 'message' => __( 'Image or video is required.', 'pingrid-connect' ) ) );
	}

	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$attachment_id = 0;
	$video_id      = 0;
	$media_type    = '';

	// A generated image is already in the library; use it directly.
	if ( $generated_id ) {
		$attachment_id = $generated_id;
		$media_type    = 'image';
	} elseif ( $has_fetched_url ) {
		/*
		 * Same budget as the URL probe: this path also goes out to the network
		 * (a redirect walk, then the download), so it cannot be left unmetered.
		 */
		if ( ! function_exists( 'pinpress_within_rate_limit' ) || ! pinpress_within_rate_limit( 'fetch_media', 30 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please wait a moment.', 'pingrid-connect' ) ), 429 );
		}

		$result = pinpress_download_media_from_url( $fetched_media_url );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$attachment_id = $result['attachment_id'];
		$media_type    = $result['media_type'];

		// For videos from URL, we need a thumbnail
		if ( 'video' === $media_type ) {
			$video_id = $attachment_id;

			// Check for thumbnail upload
			if ( empty( $_FILES['pin_thumbnail'] ) || empty( $_FILES['pin_thumbnail']['name'] ) ) {
				// Cleanup downloaded video
				wp_delete_attachment( $video_id, true );
				wp_send_json_error( array( 'message' => __( 'Thumbnail image is required for videos.', 'pingrid-connect' ) ) );
			}

			// Validate thumbnail
			$thumbnail_type      = $_FILES['pin_thumbnail']['type'];
			$allowed_thumb_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
			if ( ! in_array( $thumbnail_type, $allowed_thumb_types, true ) ) {
				wp_delete_attachment( $video_id, true );
				wp_send_json_error( array( 'message' => __( 'Invalid thumbnail type. Allowed: JPG, PNG, GIF, WebP.', 'pingrid-connect' ) ) );
			}

			$thumbnail_id = media_handle_upload( 'pin_thumbnail', 0 );

			if ( is_wp_error( $thumbnail_id ) ) {
				wp_delete_attachment( $video_id, true );
				wp_send_json_error( array( 'message' => $thumbnail_id->get_error_message() ) );
			}

			// For videos, featured image is the thumbnail
			$attachment_id = $thumbnail_id;
		}
	} else {
		// Handle file upload
		$max_file_mb = function_exists( 'pinpress_get_setting' ) ? absint( pinpress_get_setting( 'max_file_size', 5 ) ) : 5;
		$max_size    = $max_file_mb * 1024 * 1024;
		$file_type   = $_FILES['pin_image']['type'];

		// Check file size
		if ( $_FILES['pin_image']['size'] > $max_size ) {
			/* translators: %d: maximum file size in megabytes */
			wp_send_json_error( array( 'message' => sprintf( __( 'File must be less than %dMB.', 'pingrid-connect' ), $max_file_mb ) ) );
		}

		// Validate video
		if ( Pinpress_Video::is_known_video( $file_type ) ) {
			if ( ! Pinpress_Video::is_allowed( $file_type ) ) {
				wp_send_json_error(
					array(
						'message' => sprintf(
							/* translators: %s: comma separated list of formats, e.g. "MP4, WEBM". */
							__( 'That video format is not supported. This site accepts: %s.', 'pingrid-connect' ),
							Pinpress_Video::format_list()
						),
					),
					403
				);
			}

			$media_type = 'video';

			$has_thumbnail = ! empty( $_FILES['pin_thumbnail'] ) && ! empty( $_FILES['pin_thumbnail']['name'] );

			// A poster is only required when the server cannot extract one.
			if ( ! $has_thumbnail && ! Pinpress_Video::can_extract_poster() ) {
				wp_send_json_error( array( 'message' => __( 'Thumbnail image is required for videos.', 'pingrid-connect' ) ) );
			}

			if ( $has_thumbnail ) {
				$thumbnail_type      = $_FILES['pin_thumbnail']['type'];
				$allowed_thumb_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

				if ( ! in_array( $thumbnail_type, $allowed_thumb_types, true ) ) {
					wp_send_json_error( array( 'message' => __( 'Invalid thumbnail type. Allowed: JPG, PNG, GIF, WebP.', 'pingrid-connect' ) ) );
				}

				if ( $_FILES['pin_thumbnail']['size'] > $max_size ) {
					/* translators: %d: maximum file size in megabytes */
					wp_send_json_error( array( 'message' => sprintf( __( 'Thumbnail must be less than %dMB.', 'pingrid-connect' ), $max_file_mb ) ) );
				}
			}
		} elseif ( in_array( $file_type, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			$media_type = 'image';

			// Check image dimensions.
			$max_w = function_exists( 'pinpress_get_setting' ) ? absint( pinpress_get_setting( 'max_image_width', 4096 ) ) : 4096;
			$max_h = function_exists( 'pinpress_get_setting' ) ? absint( pinpress_get_setting( 'max_image_height', 4096 ) ) : 4096;
			$img_size = getimagesize( $_FILES['pin_image']['tmp_name'] );
			if ( $img_size ) {
				if ( $img_size[0] > $max_w || $img_size[1] > $max_h ) {
					/* translators: 1: max width, 2: max height */
					wp_send_json_error( array( 'message' => sprintf( __( 'Image dimensions exceed the maximum of %1$d×%2$dpx.', 'pingrid-connect' ), $max_w, $max_h ) ) );
				}
			}
		} else {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: comma separated list of video formats. */
						__( 'Invalid file type. Allowed: JPG, PNG, GIF, WebP, %s.', 'pingrid-connect' ),
						Pinpress_Video::format_list()
					),
				)
			);
		}

		$attachment_id = media_handle_upload( 'pin_image', 0 );

		if ( is_wp_error( $attachment_id ) ) {
			wp_send_json_error( array( 'message' => $attachment_id->get_error_message() ) );
		}

		// Videos need a poster: use the uploaded one, else extract a frame.
		if ( 'video' === $media_type ) {
			$video_id = $attachment_id;

			if ( ! empty( $_FILES['pin_thumbnail'] ) && ! empty( $_FILES['pin_thumbnail']['name'] ) ) {
				$thumbnail_id = media_handle_upload( 'pin_thumbnail', 0 );
			} else {
				$thumbnail_id = Pinpress_Video::generate_poster( $video_id );
			}

			if ( is_wp_error( $thumbnail_id ) ) {
				wp_delete_attachment( $video_id, true );
				wp_send_json_error( array( 'message' => $thumbnail_id->get_error_message() ) );
			}

			// For videos, the featured image is the poster.
			$attachment_id = $thumbnail_id;
		}
	}

	// Create new board if specified
	if ( ! empty( $new_board ) && empty( $board_id ) ) {
		$new_term = wp_insert_term( $new_board, 'pinpress_board', array(
			'description' => '',
		) );

		if ( ! is_wp_error( $new_term ) ) {
			$board_id = $new_term['term_id'];
			// Set board owner
			update_term_meta( $board_id, '_pinpress_owner_id', get_current_user_id() );
			$inline_privacy = pinpress_get_setting( 'default_board_privacy', 'public' );
			if ( 'private' === $inline_privacy && ! pinpress_get_setting( 'allow_private_boards', true ) ) {
				$inline_privacy = 'public';
			}
			update_term_meta( $board_id, '_pinpress_privacy', $inline_privacy );
		}
	}

	// Board permission check - ensure user can add pins to this board.
	if ( $board_id ) {
		$board = get_term( $board_id, 'pinpress_board' );
		if ( ! $board || is_wp_error( $board ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid board.', 'pingrid-connect' ) ) );
		}
		$board_owner  = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		$current_user = get_current_user_id();
		if ( $board_owner !== $current_user && ! current_user_can( 'manage_options' ) ) {
			// Check if user is a collaborator.
			$is_collaborator = false;
			if ( class_exists( 'Pinpress_Collaborators_Adapter' ) ) {
				$is_collaborator = Pinpress_Collaborators_Adapter::is_collaborator( $board_id, $current_user );
			}
			if ( ! $is_collaborator ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to add pins to this board.', 'pingrid-connect' ) ), 403 );
			}
		}
	}

	// Create Post
	$post_status = pinpress_get_setting( 'moderate_new_pins', false ) ? 'pending' : 'publish';

	$post_data = array(
		'post_title'   => $title,
		'post_content' => $description,
		'post_status'  => $post_status,
		'post_type'    => 'post',
		'post_author'  => get_current_user_id(),
	);

	$post_id = wp_insert_post( $post_data );

	if ( is_wp_error( $post_id ) ) {
		// Clean up uploaded image
		wp_delete_attachment( $attachment_id, true );
		wp_send_json_error( array( 'message' => $post_id->get_error_message() ) );
	}

	// Set Featured Image
	set_post_thumbnail( $post_id, $attachment_id );

	/*
	 * The picture, not just the link. A spammer changes the destination in
	 * seconds and re-uses the image for months, so the image is the durable
	 * half of the signal. A match holds the pin for a moderator rather than
	 * refusing it, because a stock photograph can honestly appear twice.
	 */
	if ( class_exists( 'Pinpress_Cloud' ) ) {
		Pinpress_Cloud::hold_known_spam_image( $post_id );
	}

	// Set Board
	if ( $board_id ) {
		$board_result = wp_set_object_terms( $post_id, array( $board_id ), 'pinpress_board' );
		if ( is_wp_error( $board_result ) ) {
			wp_delete_post( $post_id, true );
			wp_send_json_error( array( 'message' => __( 'Failed to assign board.', 'pingrid-connect' ) ) );
		}
	}

	// Process and set Topics
	if ( ! empty( $topics_json ) ) {
		$topics_data = json_decode( $topics_json, true );

		if ( is_array( $topics_data ) && ! empty( $topics_data ) ) {
			$topic_ids = array();

			foreach ( $topics_data as $topic ) {
				$topic_name = isset( $topic['name'] ) ? sanitize_text_field( $topic['name'] ) : '';
				$topic_id   = isset( $topic['id'] ) ? intval( $topic['id'] ) : 0;
				$is_new     = isset( $topic['isNew'] ) && $topic['isNew'];

				if ( empty( $topic_name ) ) {
					continue;
				}

				if ( $is_new || ! $topic_id ) {
					// Create new topic
					$existing = term_exists( $topic_name, 'pinpress_topic' );

					if ( $existing ) {
						// Topic already exists, use existing ID
						$topic_ids[] = is_array( $existing ) ? intval( $existing['term_id'] ) : intval( $existing );
					} else {
						// Create new topic
						$new_term = wp_insert_term( $topic_name, 'pinpress_topic' );

						if ( ! is_wp_error( $new_term ) ) {
							$topic_ids[] = intval( $new_term['term_id'] );
						}
					}
				} else {
					// Use existing topic ID
					$topic_ids[] = $topic_id;
				}
			}

			// Set topics on the post
			if ( ! empty( $topic_ids ) ) {
				$topic_result = wp_set_object_terms( $post_id, $topic_ids, 'pinpress_topic' );
				if ( is_wp_error( $topic_result ) ) {
					wp_delete_post( $post_id, true );
					wp_send_json_error( array( 'message' => __( 'Failed to assign topics.', 'pingrid-connect' ) ) );
				}
			}
		}
	}

	// Set source URL meta
	if ( ! empty( $source_url ) ) {
		update_post_meta( $post_id, '_pinpress_source_url', $source_url );
	}

	// Initialize stats
	update_post_meta( $post_id, '_pinpress_views', 0 );
	update_post_meta( $post_id, '_pinpress_likes', 0 );
	update_post_meta( $post_id, '_pinpress_saves', 0 );

	// Store media type
	update_post_meta( $post_id, '_pinpress_media_type', $media_type );

	// Store video ID if video pin
	if ( 'video' === $media_type && $video_id ) {
		update_post_meta( $post_id, '_pinpress_video_id', $video_id );
	}

	/*
	 * Carousel: extra image slides for a multi-image pin. The featured image
	 * stays slide one (the cover); additional images arrive as pin_carousel[].
	 * Only image pins can be carousels, and a bad slide is skipped rather than
	 * failing the whole pin.
	 */
	if ( 'image' === $media_type && ! empty( $_FILES['pin_carousel'] ) && isset( $_FILES['pin_carousel']['name'] ) && is_array( $_FILES['pin_carousel']['name'] ) ) {
		$slide_ids   = array( (int) $attachment_id );
		$allowed_ct  = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
		$max_file_mb = function_exists( 'pinpress_get_setting' ) ? absint( pinpress_get_setting( 'max_file_size', 5 ) ) : 5;
		$slide_max   = $max_file_mb * 1024 * 1024;
		$max_slides  = (int) apply_filters( 'pinpress_carousel_max_slides', 10 );
		$slide_count = count( $_FILES['pin_carousel']['name'] );

		for ( $i = 0; $i < $slide_count && count( $slide_ids ) < $max_slides; $i++ ) {
			if ( empty( $_FILES['pin_carousel']['name'][ $i ] ) || ! empty( $_FILES['pin_carousel']['error'][ $i ] ) ) {
				continue;
			}
			if ( ! in_array( $_FILES['pin_carousel']['type'][ $i ], $allowed_ct, true ) ) {
				continue;
			}
			if ( (int) $_FILES['pin_carousel']['size'][ $i ] > $slide_max ) {
				continue;
			}

			// media_handle_upload needs a single-file $_FILES entry.
			$_FILES['pinpress_carousel_slide'] = array(
				'name'     => $_FILES['pin_carousel']['name'][ $i ],
				'type'     => $_FILES['pin_carousel']['type'][ $i ],
				'tmp_name' => $_FILES['pin_carousel']['tmp_name'][ $i ],
				'error'    => $_FILES['pin_carousel']['error'][ $i ],
				'size'     => $_FILES['pin_carousel']['size'][ $i ],
			);

			$slide_id = media_handle_upload( 'pinpress_carousel_slide', $post_id );
			if ( ! is_wp_error( $slide_id ) ) {
				$slide_ids[] = (int) $slide_id;
			}
		}
		unset( $_FILES['pinpress_carousel_slide'] );

		if ( count( $slide_ids ) >= 2 ) {
			update_post_meta( $post_id, '_pinpress_carousel_images', implode( ',', $slide_ids ) );
		}
	}

	$response = array(
		'pin_id' => $post_id,
	);

	if ( 'pending' === $post_status ) {
		$response['message']  = __( 'Pin submitted! It is awaiting review before it becomes visible.', 'pingrid-connect' );
		$response['pending']  = true;
	} else {
		$response['message']      = __( 'Pin created successfully!', 'pingrid-connect' );
		$response['redirect_url'] = get_permalink( $post_id );
	}

	wp_send_json_success( $response );
}
add_action( 'wp_ajax_pinpress_create_pin', 'pinpress_core_ajax_create_pin' );

/**
 * Generate a pin image from a text prompt (AI, on the site's own key).
 *
 * Returns an attachment the member owns; the create form then submits its id
 * as pin_generated_id and it becomes the pin's image.
 */
function pinpress_core_ajax_generate_image() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	pinpress_require_pin_creation_rights();

	if ( ! class_exists( 'Pinpress_AI' ) ) {
		wp_send_json_error( array( 'message' => __( 'AI is not available on this site.', 'pingrid-connect' ) ) );
	}

	$prompt = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';
	$prompt = trim( $prompt );
	if ( '' === $prompt ) {
		wp_send_json_error( array( 'message' => __( 'Type a prompt to generate an image.', 'pingrid-connect' ) ) );
	}
	if ( strlen( $prompt ) > 1000 ) {
		$prompt = substr( $prompt, 0, 1000 );
	}

	$result = Pinpress_AI::generate_image( $prompt );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$title         = sanitize_text_field( wp_trim_words( $prompt, 8, '' ) );
	$attachment_id = 0;

	if ( ! empty( $result['b64'] ) ) {
		$bytes = base64_decode( $result['b64'], true );
		if ( false === $bytes ) {
			wp_send_json_error( array( 'message' => __( 'The generated image could not be read.', 'pingrid-connect' ) ) );
		}
		$filename = 'ai-pin-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 6, false ) . '.png';
		$upload   = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			wp_send_json_error( array( 'message' => $upload['error'] ) );
		}
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $title,
				'post_status'    => 'inherit',
			),
			$upload['file']
		);
		if ( ! is_wp_error( $attachment_id ) && $attachment_id ) {
			wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
		}
	} elseif ( ! empty( $result['url'] ) ) {
		$attachment_id = media_sideload_image( $result['url'], 0, $title, 'id' );
	}

	if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
		wp_send_json_error( array( 'message' => __( 'Could not save the generated image.', 'pingrid-connect' ) ) );
	}

	wp_send_json_success(
		array(
			'attachment_id' => (int) $attachment_id,
			'url'           => wp_get_attachment_url( (int) $attachment_id ),
		)
	);
}
add_action( 'wp_ajax_pinpress_generate_image', 'pinpress_core_ajax_generate_image' );

/**
 * Handle Create Board AJAX request.
 */
function pinpress_core_ajax_create_board() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to create boards.', 'pingrid-connect' ) ) );
	}

	$name        = isset( $_POST['board_name'] ) ? sanitize_text_field( wp_unslash( $_POST['board_name'] ) ) : '';
	$description = isset( $_POST['board_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['board_description'] ) ) : '';

	// Support both board_privacy (legacy) and board_private (new) parameters
	$default_privacy = pinpress_get_setting( 'default_board_privacy', 'public' );
	$privacy = $default_privacy;
	if ( isset( $_POST['board_privacy'] ) && 'private' === $_POST['board_privacy'] ) {
		$privacy = 'private';
	} elseif ( isset( $_POST['board_private'] ) && '1' === $_POST['board_private'] ) {
		$privacy = 'private';
	} elseif ( isset( $_POST['board_privacy'] ) && 'public' === $_POST['board_privacy'] ) {
		$privacy = 'public';
	}

	if ( 'private' === $privacy && ! pinpress_get_setting( 'allow_private_boards', true ) ) {
		$privacy = 'public';
	}

	if ( empty( $name ) ) {
		wp_send_json_error( array( 'message' => __( 'Board name is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $name ) > 50 ) {
		wp_send_json_error( array( 'message' => __( 'Board name must be less than 50 characters.', 'pingrid-connect' ) ) );
	}

	// Check if board already exists for this user
	$existing = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'name'       => $name,
		'hide_empty' => false,
		'meta_query' => array(
			array(
				'key'   => '_pinpress_owner_id',
				'value' => get_current_user_id(),
			),
		),
	) );

	if ( ! empty( $existing ) ) {
		wp_send_json_error( array( 'message' => __( 'You already have a board with this name.', 'pingrid-connect' ) ) );
	}

	$term = wp_insert_term( $name, 'pinpress_board', array(
		'description' => $description,
	) );

	if ( is_wp_error( $term ) ) {
		wp_send_json_error( array( 'message' => $term->get_error_message() ) );
	}

	// Set board meta - use both key names for compatibility
	$user_id = get_current_user_id();
	update_term_meta( $term['term_id'], '_pinpress_owner_id', $user_id );
	update_term_meta( $term['term_id'], '_pinpress_board_owner', $user_id );
	update_term_meta( $term['term_id'], '_pinpress_privacy', $privacy );
	if ( 'private' === $privacy ) {
		update_term_meta( $term['term_id'], '_pinpress_board_private', '1' );
	}

	// Get the board URL
	$board_term = get_term( $term['term_id'], 'pinpress_board' );
	$board_url  = get_term_link( $board_term );

	wp_send_json_success( array(
		'message'   => __( 'Board created successfully!', 'pingrid-connect' ),
		'board_id'  => $term['term_id'],
		'name'      => $name,
		'board_url' => is_wp_error( $board_url ) ? '' : $board_url,
	) );
}
add_action( 'wp_ajax_pinpress_create_board', 'pinpress_core_ajax_create_board' );

/**
 * Get current user's boards for selection.
 */
function pinpress_core_ajax_get_user_boards() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$user_id = get_current_user_id();

	// Get boards owned by the current user
	$boards = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'hide_empty' => false,
		'number'     => 100,
		'meta_query' => array(
			array(
				'key'   => '_pinpress_owner_id',
				'value' => $user_id,
			),
		),
	) );

	if ( is_wp_error( $boards ) ) {
		wp_send_json_error( array( 'message' => __( 'Failed to load boards.', 'pingrid-connect' ) ) );
	}

	$board_data = array();
	foreach ( $boards as $board ) {
		// Get board thumbnail
		$thumbnail_id = get_term_meta( $board->term_id, '_pinpress_thumbnail_id', true );
		$thumbnail    = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'thumbnail' ) : '';

		// If no custom thumbnail, get the first pin's image
		if ( ! $thumbnail ) {
			$first_pin = get_posts( array(
				'post_type'      => 'post',
				'posts_per_page' => 1,
				'tax_query'      => array(
					array(
						'taxonomy' => 'pinpress_board',
						'field'    => 'term_id',
						'terms'    => $board->term_id,
					),
				),
			) );
			if ( ! empty( $first_pin ) && has_post_thumbnail( $first_pin[0]->ID ) ) {
				$thumbnail = get_the_post_thumbnail_url( $first_pin[0]->ID, 'thumbnail' );
			}
		}

		$board_data[] = array(
			'term_id'   => $board->term_id,
			'name'      => $board->name,
			'count'     => $board->count,
			'thumbnail' => $thumbnail ?: '',
		);
	}

	wp_send_json_success( array( 'boards' => $board_data ) );
}
add_action( 'wp_ajax_pinpress_get_user_boards', 'pinpress_core_ajax_get_user_boards' );

/**
 * Handle Edit Pin AJAX request.
 */
function pinpress_core_ajax_edit_pin() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to edit pins.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id      = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;
	$title       = isset( $_POST['pin_title'] ) ? sanitize_text_field( wp_unslash( $_POST['pin_title'] ) ) : '';
	$description = isset( $_POST['pin_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pin_description'] ) ) : '';
	$board_id    = isset( $_POST['pin_board'] ) ? absint( $_POST['pin_board'] ) : 0;
	$source_url  = isset( $_POST['pin_source_url'] ) ? esc_url_raw( wp_unslash( $_POST['pin_source_url'] ) ) : '';
	$topics_json = isset( $_POST['pin_topics'] ) ? wp_unslash( $_POST['pin_topics'] ) : '';

	// Validate pin exists
	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type ) {
		wp_send_json_error( array( 'message' => __( 'Pin not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission
	if ( ! pinpress_can_user_edit_pin( get_current_user_id(), $pin_id ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this pin.', 'pingrid-connect' ) ), 403 );
	}

	// Validation
	if ( empty( $title ) ) {
		wp_send_json_error( array( 'message' => __( 'Title is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $title ) > 100 ) {
		wp_send_json_error( array( 'message' => __( 'Title must be less than 100 characters.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $description ) > 500 ) {
		wp_send_json_error( array( 'message' => __( 'Description must be less than 500 characters.', 'pingrid-connect' ) ) );
	}

	/*
	 * Destinations that unrelated sites have already removed as spam. The
	 * check is a lookup in a locally cached list, so it costs nothing and
	 * still works while the service is unreachable.
	 */
	if ( '' !== $source_url && class_exists( 'Pinpress_Cloud' ) && Pinpress_Cloud::is_known_spam( $source_url ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'That destination link has been reported as spam by other sites and cannot be used.', 'pingrid-connect' ),
			)
		);
	}

	// Update post
	$post_data = array(
		'ID'           => $pin_id,
		'post_title'   => $title,
		'post_content' => $description,
	);

	$result = wp_update_post( $post_data, true );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	// Update board
	if ( $board_id ) {
		/*
		 * Same rule as creating a pin: a member may only file it into a board
		 * they own or collaborate on. Without this an owner of any pin could
		 * move it into someone else's (even private) board by id.
		 */
		$board_owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $board_owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			$is_board_collaborator = class_exists( 'Pinpress_Collaborators_Adapter' )
				&& Pinpress_Collaborators_Adapter::is_collaborator( $board_id, get_current_user_id() );
			if ( ! $is_board_collaborator ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to add pins to this board.', 'pingrid-connect' ) ), 403 );
			}
		}

		$board_result = wp_set_object_terms( $pin_id, array( $board_id ), 'pinpress_board' );
		if ( is_wp_error( $board_result ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to assign board.', 'pingrid-connect' ) ) );
		}
	}

	// Process and set Topics
	if ( ! empty( $topics_json ) ) {
		$topics_data = json_decode( $topics_json, true );

		if ( is_array( $topics_data ) ) {
			$topic_ids = array();

			foreach ( $topics_data as $topic ) {
				$topic_name = isset( $topic['name'] ) ? sanitize_text_field( $topic['name'] ) : '';
				$topic_id   = isset( $topic['id'] ) ? intval( $topic['id'] ) : 0;
				$is_new     = isset( $topic['isNew'] ) && $topic['isNew'];

				if ( empty( $topic_name ) ) {
					continue;
				}

				if ( $is_new || ! $topic_id ) {
					$existing = term_exists( $topic_name, 'pinpress_topic' );

					if ( $existing ) {
						$topic_ids[] = is_array( $existing ) ? intval( $existing['term_id'] ) : intval( $existing );
					} else {
						$new_term = wp_insert_term( $topic_name, 'pinpress_topic' );
						if ( ! is_wp_error( $new_term ) ) {
							$topic_ids[] = intval( $new_term['term_id'] );
						}
					}
				} else {
					$topic_ids[] = $topic_id;
				}
			}

			$topic_result = wp_set_object_terms( $pin_id, $topic_ids, 'pinpress_topic' );
			if ( is_wp_error( $topic_result ) ) {
				wp_send_json_error( array( 'message' => __( 'Failed to assign topics.', 'pingrid-connect' ) ) );
			}
		}
	}

	// Update source URL
	if ( ! empty( $source_url ) ) {
		update_post_meta( $pin_id, '_pinpress_source_url', $source_url );
	} else {
		delete_post_meta( $pin_id, '_pinpress_source_url' );
	}

	wp_send_json_success( array(
		'message'      => __( 'Pin updated successfully!', 'pingrid-connect' ),
		'pin_id'       => $pin_id,
		'redirect_url' => get_permalink( $pin_id ),
	) );
}
add_action( 'wp_ajax_pinpress_edit_pin', 'pinpress_core_ajax_edit_pin' );

/**
 * Handle Delete Pin AJAX request (soft delete - moves to trash).
 */
function pinpress_core_ajax_delete_pin() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to delete pins.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;
	$permanent = isset( $_POST['permanent'] ) && 'true' === $_POST['permanent'];

	// Validate pin exists (including trashed pins for permanent delete)
	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type ) {
		wp_send_json_error( array( 'message' => __( 'Pin not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission
	if ( ! pinpress_can_user_delete_pin( get_current_user_id(), $pin_id ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to delete this pin.', 'pingrid-connect' ) ), 403 );
	}

	// Permanent delete (only for admins or pins already in trash)
	if ( $permanent ) {
		if ( ! current_user_can( 'delete_others_posts' ) && 'trash' !== $pin->post_status ) {
			wp_send_json_error( array( 'message' => __( 'Only administrators can permanently delete pins.', 'pingrid-connect' ) ), 403 );
		}

		// Get attachments before permanent deletion
		$thumbnail_id = get_post_thumbnail_id( $pin_id );
		$video_id = get_post_meta( $pin_id, '_pinpress_video_id', true );

		// Permanently delete the pin
		$result = wp_delete_post( $pin_id, true );

		if ( ! $result ) {
			wp_send_json_error( array( 'message' => __( 'Failed to permanently delete pin.', 'pingrid-connect' ) ) );
		}

		// Clean up attachments (only if not used elsewhere)
		if ( $thumbnail_id ) {
			$attachment_used = get_posts( array(
				'post_type'      => 'any',
				'meta_key'       => '_thumbnail_id',
				'meta_value'     => $thumbnail_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			) );
			if ( empty( $attachment_used ) ) {
				wp_delete_attachment( $thumbnail_id, true );
			}
		}

		if ( $video_id ) {
			wp_delete_attachment( $video_id, true );
		}

		// Clean up interactions
		if ( class_exists( 'Pinpress_Interactions_Adapter' ) ) {
			Pinpress_Interactions_Adapter::delete_pin_interactions( $pin_id );
		}

		// Clean up reports
		if ( class_exists( 'Pinpress_Reports_Adapter' ) ) {
			Pinpress_Reports_Adapter::delete_pin_reports( $pin_id );
		}

		wp_send_json_success( array(
			'message'      => __( 'Pin permanently deleted!', 'pingrid-connect' ),
			'redirect_url' => home_url( '/' ),
		) );
	}

	// Soft delete - move to trash
	$result = wp_trash_post( $pin_id );

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to delete pin.', 'pingrid-connect' ) ) );
	}

	/**
	 * Fires after a pin is moved to trash.
	 *
	 * @param int $pin_id The pin ID.
	 */
	do_action( 'pinpress_pin_trashed', $pin_id );

	wp_send_json_success( array(
		'message'      => __( 'Pin moved to trash.', 'pingrid-connect' ),
		'redirect_url' => home_url( '/' ),
		'can_restore'  => true,
	) );
}
add_action( 'wp_ajax_pinpress_delete_pin', 'pinpress_core_ajax_delete_pin' );

/**
 * Handle Restore Pin AJAX request (restore from trash).
 */
function pinpress_core_ajax_restore_pin() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to restore pins.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;

	// Get the trashed pin
	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type ) {
		wp_send_json_error( array( 'message' => __( 'Pin not found.', 'pingrid-connect' ) ), 404 );
	}

	// Only allow restoring trashed pins
	if ( 'trash' !== $pin->post_status ) {
		wp_send_json_error( array( 'message' => __( 'This pin is not in trash.', 'pingrid-connect' ) ), 400 );
	}

	// Check permission (owner or admin)
	$current_user_id = get_current_user_id();
	if ( (int) $pin->post_author !== $current_user_id && ! current_user_can( 'edit_others_posts' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to restore this pin.', 'pingrid-connect' ) ), 403 );
	}

	// Restore the pin
	$result = wp_untrash_post( $pin_id );

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to restore pin.', 'pingrid-connect' ) ) );
	}

	/**
	 * Fires after a pin is restored from trash.
	 *
	 * @param int $pin_id The pin ID.
	 */
	do_action( 'pinpress_pin_restored', $pin_id );

	wp_send_json_success( array(
		'message'  => __( 'Pin restored successfully!', 'pingrid-connect' ),
		'pin_url'  => get_permalink( $pin_id ),
	) );
}
add_action( 'wp_ajax_pinpress_restore_pin', 'pinpress_core_ajax_restore_pin' );

/**
 * Clean up pin data when permanently deleted from trash.
 *
 * @param int $post_id The post ID being deleted.
 */
function pinpress_cleanup_deleted_pin( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		return;
	}

	// Clean up attachments
	$thumbnail_id = get_post_thumbnail_id( $post_id );
	$video_id = get_post_meta( $post_id, '_pinpress_video_id', true );

	if ( $thumbnail_id ) {
		$attachment_used = get_posts( array(
			'post_type'      => 'any',
			'meta_key'       => '_thumbnail_id',
			'meta_value'     => $thumbnail_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'exclude'        => array( $post_id ),
		) );
		if ( empty( $attachment_used ) ) {
			wp_delete_attachment( $thumbnail_id, true );
		}
	}

	if ( $video_id ) {
		wp_delete_attachment( $video_id, true );
	}

	// Clean up interactions
	if ( class_exists( 'Pinpress_Interactions_Adapter' ) ) {
		Pinpress_Interactions_Adapter::delete_pin_interactions( $post_id );
	}

	// Clean up reports
	if ( class_exists( 'Pinpress_Reports_Adapter' ) ) {
		Pinpress_Reports_Adapter::delete_pin_reports( $post_id );
	}
}
add_action( 'before_delete_post', 'pinpress_cleanup_deleted_pin' );

/**
 * Handle Edit Board AJAX request.
 */
function pinpress_core_ajax_edit_board() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to edit boards.', 'pingrid-connect' ) ), 403 );
	}

	$board_id    = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;
	$name        = isset( $_POST['board_name'] ) ? sanitize_text_field( wp_unslash( $_POST['board_name'] ) ) : '';
	$description = isset( $_POST['board_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['board_description'] ) ) : '';
	$privacy     = isset( $_POST['board_privacy'] ) && 'private' === $_POST['board_privacy'] ? 'private' : 'public';

	if ( 'private' === $privacy && ! pinpress_get_setting( 'allow_private_boards', true ) ) {
		$privacy = 'public';
	}

	// Validate board exists
	$board = get_term( $board_id, 'pinpress_board' );
	if ( ! $board || is_wp_error( $board ) ) {
		wp_send_json_error( array( 'message' => __( 'Board not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only owner can edit
	$owner_id = get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( (int) $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this board.', 'pingrid-connect' ) ), 403 );
	}

	// Validation
	if ( empty( $name ) ) {
		wp_send_json_error( array( 'message' => __( 'Board name is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $name ) > 50 ) {
		wp_send_json_error( array( 'message' => __( 'Board name must be less than 50 characters.', 'pingrid-connect' ) ) );
	}

	// Check if name already exists for this user (excluding current board)
	$existing = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'name'       => $name,
		'hide_empty' => false,
		'exclude'    => array( $board_id ),
		'meta_query' => array(
			array(
				'key'   => '_pinpress_owner_id',
				'value' => get_current_user_id(),
			),
		),
	) );

	if ( ! empty( $existing ) ) {
		wp_send_json_error( array( 'message' => __( 'You already have a board with this name.', 'pingrid-connect' ) ) );
	}

	// Update board
	$result = wp_update_term( $board_id, 'pinpress_board', array(
		'name'        => $name,
		'description' => $description,
	) );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	// Update privacy
	$old_privacy = get_term_meta( $board_id, '_pinpress_privacy', true );
	update_term_meta( $board_id, '_pinpress_privacy', $privacy );

	// Invalidate restricted boards cache when privacy changes
	if ( $old_privacy !== $privacy ) {
		pinpress_invalidate_restricted_boards_cache( $board_id );
	}

	wp_send_json_success( array(
		'message'  => __( 'Board updated successfully!', 'pingrid-connect' ),
		'board_id' => $board_id,
		'name'     => $name,
	) );
}
add_action( 'wp_ajax_pinpress_edit_board', 'pinpress_core_ajax_edit_board' );

/**
 * Handle Delete Board AJAX request.
 */
function pinpress_core_ajax_delete_board() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to delete boards.', 'pingrid-connect' ) ), 403 );
	}

	$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;

	// Validate board exists
	$board = get_term( $board_id, 'pinpress_board' );
	if ( ! $board || is_wp_error( $board ) ) {
		wp_send_json_error( array( 'message' => __( 'Board not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only owner can delete
	$owner_id = get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( (int) $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to delete this board.', 'pingrid-connect' ) ), 403 );
	}

	// Delete the board (pins will be unassigned, not deleted)
	$result = wp_delete_term( $board_id, 'pinpress_board' );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to delete board.', 'pingrid-connect' ) ) );
	}

	wp_send_json_success( array(
		'message'      => __( 'Board deleted successfully!', 'pingrid-connect' ),
		'redirect_url' => home_url( '/' ),
	) );
}
add_action( 'wp_ajax_pinpress_delete_board', 'pinpress_core_ajax_delete_board' );

// =========================================================================
// BOARD SECTIONS
// =========================================================================

/**
 * Handle Create Board Section AJAX request.
 *
 * Sections are child terms of a board.
 */
function pinpress_core_ajax_create_section() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to create sections.', 'pingrid-connect' ) ), 403 );
	}

	$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;
	$name     = isset( $_POST['section_name'] ) ? sanitize_text_field( wp_unslash( $_POST['section_name'] ) ) : '';

	// Validate board exists
	$board = get_term( $board_id, 'pinpress_board' );
	if ( ! $board || is_wp_error( $board ) ) {
		wp_send_json_error( array( 'message' => __( 'Board not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only board owner can create sections
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to add sections to this board.', 'pingrid-connect' ) ), 403 );
	}

	// Validate section name
	if ( empty( $name ) ) {
		wp_send_json_error( array( 'message' => __( 'Section name is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $name ) > 50 ) {
		wp_send_json_error( array( 'message' => __( 'Section name must be less than 50 characters.', 'pingrid-connect' ) ) );
	}

	// Check if section with same name already exists in this board
	$existing = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'name'       => $name,
		'parent'     => $board_id,
		'hide_empty' => false,
	) );

	if ( ! empty( $existing ) ) {
		wp_send_json_error( array( 'message' => __( 'A section with this name already exists in this board.', 'pingrid-connect' ) ) );
	}

	// Get current section count for ordering
	$existing_sections = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'parent'     => $board_id,
		'hide_empty' => false,
		'fields'     => 'count',
	) );
	$position = is_numeric( $existing_sections ) ? (int) $existing_sections : 0;

	// Create section as child term
	$result = wp_insert_term( $name, 'pinpress_board', array(
		'parent' => $board_id,
	) );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	$section_id = $result['term_id'];

	// Store section metadata
	update_term_meta( $section_id, '_pinpress_owner_id', get_current_user_id() );
	update_term_meta( $section_id, '_pinpress_is_section', '1' );
	update_term_meta( $section_id, '_pinpress_position', $position );
	update_term_meta( $section_id, '_pinpress_parent_board_id', $board_id );

	/**
	 * Fires after a board section is created.
	 *
	 * @param int $section_id The section ID.
	 * @param int $board_id   The parent board ID.
	 */
	do_action( 'pinpress_section_created', $section_id, $board_id );

	wp_send_json_success( array(
		'message'    => __( 'Section created successfully!', 'pingrid-connect' ),
		'section_id' => $section_id,
		'section'    => array(
			'id'       => $section_id,
			'name'     => $name,
			'position' => $position,
			'count'    => 0,
		),
	) );
}
add_action( 'wp_ajax_pinpress_create_section', 'pinpress_core_ajax_create_section' );

/**
 * Handle Edit Board Section AJAX request.
 */
function pinpress_core_ajax_edit_section() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to edit sections.', 'pingrid-connect' ) ), 403 );
	}

	$section_id = isset( $_POST['section_id'] ) ? absint( $_POST['section_id'] ) : 0;
	$name       = isset( $_POST['section_name'] ) ? sanitize_text_field( wp_unslash( $_POST['section_name'] ) ) : '';

	// Validate section exists
	$section = get_term( $section_id, 'pinpress_board' );
	if ( ! $section || is_wp_error( $section ) || 0 === $section->parent ) {
		wp_send_json_error( array( 'message' => __( 'Section not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only board owner can edit sections
	$board_id = $section->parent;
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this section.', 'pingrid-connect' ) ), 403 );
	}

	// Validate section name
	if ( empty( $name ) ) {
		wp_send_json_error( array( 'message' => __( 'Section name is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $name ) > 50 ) {
		wp_send_json_error( array( 'message' => __( 'Section name must be less than 50 characters.', 'pingrid-connect' ) ) );
	}

	// Check for duplicate name (excluding current section)
	$existing = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'name'       => $name,
		'parent'     => $board_id,
		'hide_empty' => false,
		'exclude'    => array( $section_id ),
	) );

	if ( ! empty( $existing ) ) {
		wp_send_json_error( array( 'message' => __( 'A section with this name already exists in this board.', 'pingrid-connect' ) ) );
	}

	// Update section
	$result = wp_update_term( $section_id, 'pinpress_board', array(
		'name' => $name,
	) );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	wp_send_json_success( array(
		'message' => __( 'Section updated successfully!', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_edit_section', 'pinpress_core_ajax_edit_section' );

/**
 * Handle Delete Board Section AJAX request.
 */
function pinpress_core_ajax_delete_section() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to delete sections.', 'pingrid-connect' ) ), 403 );
	}

	$section_id  = isset( $_POST['section_id'] ) ? absint( $_POST['section_id'] ) : 0;
	$move_to     = isset( $_POST['move_pins_to'] ) ? absint( $_POST['move_pins_to'] ) : 0; // 0 = move to parent board

	// Validate section exists
	$section = get_term( $section_id, 'pinpress_board' );
	if ( ! $section || is_wp_error( $section ) || 0 === $section->parent ) {
		wp_send_json_error( array( 'message' => __( 'Section not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission
	$board_id = $section->parent;
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to delete this section.', 'pingrid-connect' ) ), 403 );
	}

	// Move all pins from this section in batches of 100.
	$target = $move_to ? $move_to : $board_id;
	do {
		$pins_in_section = get_posts( array(
			'post_type'      => 'post',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'tax_query'      => array(
				array(
					'taxonomy' => 'pinpress_board',
					'field'    => 'term_id',
					'terms'    => $section_id,
				),
			),
		) );

		foreach ( $pins_in_section as $pin_id ) {
			wp_remove_object_terms( $pin_id, $section_id, 'pinpress_board' );
			wp_add_object_terms( $pin_id, $target, 'pinpress_board' );
		}
	} while ( ! empty( $pins_in_section ) );

	// Delete the section
	$result = wp_delete_term( $section_id, 'pinpress_board' );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	/**
	 * Fires after a board section is deleted.
	 *
	 * @param int $section_id The section ID.
	 * @param int $board_id   The parent board ID.
	 */
	do_action( 'pinpress_section_deleted', $section_id, $board_id );

	wp_send_json_success( array(
		'message'     => __( 'Section deleted successfully!', 'pingrid-connect' ),
		'pins_moved'  => count( $pins_in_section ),
	) );
}
add_action( 'wp_ajax_pinpress_delete_section', 'pinpress_core_ajax_delete_section' );

/**
 * Handle Move Pin to Section AJAX request.
 */
function pinpress_core_ajax_move_pin_to_section() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id     = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;
	$section_id = isset( $_POST['section_id'] ) ? absint( $_POST['section_id'] ) : 0;

	// Validate pin
	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type ) {
		wp_send_json_error( array( 'message' => __( 'Pin not found.', 'pingrid-connect' ) ), 404 );
	}

	// Validate section (or board if section_id is a board)
	$target = get_term( $section_id, 'pinpress_board' );
	if ( ! $target || is_wp_error( $target ) ) {
		wp_send_json_error( array( 'message' => __( 'Target section/board not found.', 'pingrid-connect' ) ), 404 );
	}

	// Determine the main board
	$board_id = $target->parent ? $target->parent : $section_id;

	// Check permission - only board owner can move pins
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id !== get_current_user_id() && (int) $pin->post_author !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to move this pin.', 'pingrid-connect' ) ), 403 );
	}

	// Get current board terms for this pin
	$current_boards = wp_get_object_terms( $pin_id, 'pinpress_board', array( 'fields' => 'ids' ) );

	// Remove from sections of the same board, keep other boards
	$sections_to_remove = array();
	foreach ( $current_boards as $term_id ) {
		$term = get_term( $term_id, 'pinpress_board' );
		if ( $term && ( $term->parent === $board_id || $term_id === $board_id ) ) {
			$sections_to_remove[] = $term_id;
		}
	}

	if ( ! empty( $sections_to_remove ) ) {
		wp_remove_object_terms( $pin_id, $sections_to_remove, 'pinpress_board' );
	}

	// Add to new section/board
	wp_add_object_terms( $pin_id, $section_id, 'pinpress_board' );

	wp_send_json_success( array(
		'message' => __( 'Pin moved successfully!', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_move_pin_to_section', 'pinpress_core_ajax_move_pin_to_section' );

/**
 * Handle Reorder Sections AJAX request.
 */
function pinpress_core_ajax_reorder_sections() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;
	$order    = isset( $_POST['order'] ) ? array_map( 'absint', (array) $_POST['order'] ) : array();

	// Validate board
	$board = get_term( $board_id, 'pinpress_board' );
	if ( ! $board || is_wp_error( $board ) ) {
		wp_send_json_error( array( 'message' => __( 'Board not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to reorder sections.', 'pingrid-connect' ) ), 403 );
	}

	// Update positions
	foreach ( $order as $position => $section_id ) {
		$section = get_term( $section_id, 'pinpress_board' );
		if ( $section && $section->parent === $board_id ) {
			update_term_meta( $section_id, '_pinpress_position', $position );
		}
	}

	wp_send_json_success( array(
		'message' => __( 'Section order updated!', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_reorder_sections', 'pinpress_core_ajax_reorder_sections' );

/**
 * Get sections for a board.
 *
 * @param int $board_id The board ID.
 * @return array Array of section terms.
 */
function pinpress_get_board_sections( $board_id ) {
	$sections = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'parent'     => $board_id,
		'hide_empty' => false,
		'orderby'    => 'meta_value_num',
		'meta_key'   => 'position',
		'order'      => 'ASC',
	) );

	if ( is_wp_error( $sections ) ) {
		return array();
	}

	return $sections;
}

/**
 * Check if a term is a section (child of a board).
 *
 * @param int $term_id The term ID.
 * @return bool True if section.
 */
function pinpress_is_section( $term_id ) {
	$term = get_term( $term_id, 'pinpress_board' );
	return $term && ! is_wp_error( $term ) && $term->parent > 0;
}

/**
 * Get the parent board of a section.
 *
 * @param int $section_id The section ID.
 * @return int|false The parent board ID or false.
 */
function pinpress_get_section_board( $section_id ) {
	$section = get_term( $section_id, 'pinpress_board' );
	if ( $section && ! is_wp_error( $section ) && $section->parent > 0 ) {
		return $section->parent;
	}
	return false;
}

// =========================================================================
// FETCH MEDIA FROM URL
// =========================================================================

/**
 * Handle Fetch Media URL AJAX request.
 *
 * Validates a remote URL and returns media type information.
 */
function pinpress_core_ajax_fetch_media_url() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';

	if ( empty( $url ) ) {
		wp_send_json_error( array( 'message' => __( 'URL is required.', 'pingrid-connect' ) ) );
	}

	// Validate URL format
	if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid URL format.', 'pingrid-connect' ) ) );
	}

	// Only allow http/https
	$parsed = wp_parse_url( $url );
	if ( ! isset( $parsed['scheme'] ) || ! in_array( $parsed['scheme'], array( 'http', 'https' ), true ) ) {
		wp_send_json_error( array( 'message' => __( 'Only HTTP and HTTPS URLs are allowed.', 'pingrid-connect' ) ) );
	}

	/*
	 * SSRF: this endpoint echoes the upstream status and content type back to
	 * the caller, so an unguarded request would be an internal-network probe.
	 * Refuse private/internal hosts before any request leaves the server.
	 */
	if ( ! wp_http_validate_url( $url )
		|| ( function_exists( 'pinpress_is_private_host' ) && pinpress_is_private_host( (string) ( $parsed['host'] ?? '' ) ) )
	) {
		wp_send_json_error( array( 'message' => __( 'This URL cannot be accessed.', 'pingrid-connect' ) ) );
	}

	/*
	 * Rate limit: because this returns the upstream status and content type, an
	 * unbounded caller could use it as a blind internal port/host scanner. Cap
	 * it per member per minute.
	 */
	if ( ! function_exists( 'pinpress_within_rate_limit' ) || ! pinpress_within_rate_limit( 'fetch_media', 30 ) ) {
		wp_send_json_error( array( 'message' => __( 'Too many requests. Please wait a moment.', 'pingrid-connect' ) ), 429 );
	}

	/*
	 * Follow the redirect chain ourselves, validating every hop. WordPress only
	 * re-validates redirects for wp_safe_remote_*, and its own check does not
	 * cover every internal range. If the helper is missing, refuse - degrading
	 * to an unprotected fetch is the one outcome this must never have.
	 */
	if ( ! function_exists( 'pinpress_resolve_safe_url' ) ) {
		wp_send_json_error( array( 'message' => __( 'This URL cannot be accessed.', 'pingrid-connect' ) ) );
	}

	$safe_url = pinpress_resolve_safe_url( $url, 3 );
	if ( is_wp_error( $safe_url ) ) {
		wp_send_json_error( array( 'message' => __( 'This URL cannot be accessed.', 'pingrid-connect' ) ) );
	}
	$url = $safe_url;

	// Fetch headers to determine content type.
	$response = wp_remote_head( $url, array(
		'timeout'            => 10,
		'redirection'        => 0,
		'reject_unsafe_urls' => true,
		'user-agent'         => 'Mozilla/5.0 (compatible; Pingrid/1.0)',
	) );

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => __( 'Could not fetch URL. Please check the URL is accessible.', 'pingrid-connect' ) ) );
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	if ( $status_code !== 200 ) {
		/* translators: %d: HTTP status code returned by the remote server. */
		wp_send_json_error( array( 'message' => sprintf( __( 'URL returned error status: %d', 'pingrid-connect' ), $status_code ) ) );
	}

	$content_type = wp_remote_retrieve_header( $response, 'content-type' );
	$content_type = strtolower( $content_type );

	// Determine media type from content-type header
	$media_type = '';
	$allowed_image_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/jpg' );
	$allowed_video_types = Pinpress_Video::allowed_mimes();

	foreach ( $allowed_image_types as $type ) {
		if ( strpos( $content_type, $type ) !== false ) {
			$media_type = 'image';
			break;
		}
	}

	if ( empty( $media_type ) ) {
		foreach ( $allowed_video_types as $type ) {
			if ( strpos( $content_type, $type ) !== false ) {
				$media_type = 'video';
				break;
			}
		}
	}

	// If content-type doesn't help, check file extension
	if ( empty( $media_type ) ) {
		$path = isset( $parsed['path'] ) ? $parsed['path'] : '';
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
			$media_type = 'image';
		} elseif ( in_array( $ext, array( 'mp4', 'webm' ), true ) ) {
			$media_type = 'video';
		}
	}

	if ( empty( $media_type ) ) {
		wp_send_json_error( array( 'message' => __( 'URL does not point to a valid image or video.', 'pingrid-connect' ) ) );
	}

	// Check content length if available
	$content_length = wp_remote_retrieve_header( $response, 'content-length' );
	if ( $content_length && intval( $content_length ) > 20 * 1024 * 1024 ) {
		wp_send_json_error( array( 'message' => __( 'File is too large. Maximum size is 20MB.', 'pingrid-connect' ) ) );
	}

	wp_send_json_success( array(
		'url'        => $url,
		'media_type' => $media_type,
		/* translators: %s: detected media type, image or video. */
		'message'    => sprintf( __( 'Valid %s URL detected.', 'pingrid-connect' ), $media_type ),
	) );
}
add_action( 'wp_ajax_pinpress_fetch_media_url', 'pinpress_core_ajax_fetch_media_url' );

/**
 * Download media from a remote URL and create a WordPress attachment.
 *
 * @param string $url The remote URL to download.
 * @return array|WP_Error Array with 'attachment_id' and 'media_type' on success, WP_Error on failure.
 */
function pinpress_download_media_from_url( $url ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	// Validate URL
	if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
		return new WP_Error( 'invalid_url', __( 'Invalid URL format.', 'pingrid-connect' ) );
	}

	/*
	 * SSRF: refuse private/internal hosts, then resolve the redirect chain
	 * ourselves (WordPress does not re-validate redirect targets) and download
	 * the final URL with redirects disabled, so download_url() cannot be walked
	 * to an internal address.
	 */
	$download_host = (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' );
	if ( ! wp_http_validate_url( $url )
		|| ( function_exists( 'pinpress_is_private_host' ) && pinpress_is_private_host( $download_host ) )
	) {
		return new WP_Error( 'blocked_url', __( 'This URL cannot be accessed.', 'pingrid-connect' ) );
	}

	if ( ! function_exists( 'pinpress_resolve_safe_url' ) ) {
		return new WP_Error( 'blocked_url', __( 'This URL cannot be accessed.', 'pingrid-connect' ) );
	}

	$safe_url = pinpress_resolve_safe_url( $url, 3 );
	if ( is_wp_error( $safe_url ) ) {
		return $safe_url;
	}
	$url = $safe_url;

	// Download the file to a temporary location, refusing any further redirect.
	if ( function_exists( 'pinpress_force_no_redirect' ) ) {
		add_filter( 'http_request_args', 'pinpress_force_no_redirect', 99 );
	}
	$temp_file = download_url( $url, 30 );
	if ( function_exists( 'pinpress_force_no_redirect' ) ) {
		remove_filter( 'http_request_args', 'pinpress_force_no_redirect', 99 );
	}

	if ( is_wp_error( $temp_file ) ) {
		return new WP_Error( 'download_failed', __( 'Failed to download media from URL.', 'pingrid-connect' ) );
	}

	// Check file size
	$file_size = filesize( $temp_file );
	if ( $file_size > 20 * 1024 * 1024 ) {
		wp_delete_file( $temp_file );
		return new WP_Error( 'file_too_large', __( 'File is too large. Maximum size is 20MB.', 'pingrid-connect' ) );
	}

	// Get file info
	$file_info = wp_check_filetype( basename( wp_parse_url( $url, PHP_URL_PATH ) ) );

	// If no extension from URL, try to detect from content
	if ( empty( $file_info['type'] ) ) {
		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		$mime  = finfo_file( $finfo, $temp_file );
		finfo_close( $finfo );

		$mime_to_ext = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);

		$mime_to_ext = array_merge( $mime_to_ext, Pinpress_Video::mime_extension_map() );


		if ( isset( $mime_to_ext[ $mime ] ) ) {
			$file_info = array(
				'ext'  => $mime_to_ext[ $mime ],
				'type' => $mime,
			);
		}
	}

	// Validate mime type
	$allowed_types = array_merge(
		array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
		Pinpress_Video::allowed_mimes()
	);

	if ( empty( $file_info['type'] ) || ! in_array( $file_info['type'], $allowed_types, true ) ) {
		wp_delete_file( $temp_file );

		return new WP_Error(
			'invalid_type',
			sprintf(
				/* translators: %s: comma separated list of video formats. */
				__( 'Invalid file type. Allowed: JPG, PNG, GIF, WebP, %s.', 'pingrid-connect' ),
				Pinpress_Video::format_list()
			)
		);
	}

	// Determine media type
	$media_type = strpos( $file_info['type'], 'video/' ) !== false ? 'video' : 'image';

	// Generate filename
	$filename = 'pin-' . time() . '-' . wp_generate_password( 6, false ) . '.' . $file_info['ext'];

	// Prepare file array for sideloading
	$file_array = array(
		'name'     => $filename,
		'tmp_name' => $temp_file,
		'type'     => $file_info['type'],
		'size'     => $file_size,
	);

	// Sideload the file into the media library
	$attachment_id = media_handle_sideload( $file_array, 0 );

	if ( is_wp_error( $attachment_id ) ) {
		wp_delete_file( $temp_file );
		return new WP_Error( 'sideload_failed', $attachment_id->get_error_message() );
	}

	return array(
		'attachment_id' => $attachment_id,
		'media_type'    => $media_type,
	);
}
