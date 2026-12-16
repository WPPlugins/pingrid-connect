<?php
/**
 * Pingrid Widgets.
 *
 * @package Pingrid_Core
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Related Pins Widget.
 */
class Pinpress_Related_Pins_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'pinpress_related_pins',
			__( 'Related Pins', 'pingrid-connect' ),
			['description' => __( 'Displays pins related to the current pin.', 'pingrid-connect' )]
		);
	}

	public function widget( $args, $instance ): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		$title = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Related Pins', 'pingrid-connect' );
		$count = ! empty( $instance['count'] ) ? absint( $instance['count'] ) : 6;

		$pin_id = get_the_ID();
		$related_ids = function_exists( 'pinpress_get_related_pins' )
			? pinpress_get_related_pins( $pin_id, $count )
			: [];

		if ( empty( $related_ids ) ) {
			return;
		}

		echo wp_kses_post( $args['before_widget'] );

		if ( $title ) {
			echo wp_kses_post( $args['before_title'] )
				. esc_html( apply_filters( 'widget_title', $title ) )
				. wp_kses_post( $args['after_title'] );
		}
		?>
		<div class="pinpress-related-pins-widget grid grid-cols-2 gap-2">
			<?php foreach ( $related_ids as $related_id ) :
				$thumb = get_the_post_thumbnail_url( $related_id, 'thumbnail' );
				if ( ! $thumb ) continue;
				?>
				<a href="<?php echo esc_url( get_permalink( $related_id ) ); ?>" class="block rounded-lg overflow-hidden hover:opacity-90 transition-opacity">
					<img src="<?php echo esc_url( $thumb ); ?>"
						 alt="<?php echo esc_attr( get_the_title( $related_id ) ); ?>"
						 class="w-full h-24 object-cover">
				</a>
			<?php endforeach; ?>
		</div>
		<?php
		echo wp_kses_post( $args['after_widget'] );
	}

	public function form( $instance ): void {
		$title = $instance['title'] ?? __( 'Related Pins', 'pingrid-connect' );
		$count = $instance['count'] ?? 6;
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'pingrid-connect' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text"
				   value="<?php echo esc_attr( $title ); ?>">
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"><?php esc_html_e( 'Number of pins:', 'pingrid-connect' ); ?></label>
			<input class="tiny-text" id="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'count' ) ); ?>" type="number"
				   min="2" max="12" value="<?php echo esc_attr( $count ); ?>">
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ): array {
		return [
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
			'count' => absint( $new_instance['count'] ?? 6 ),
		];
	}
}

/**
 * Popular Boards Widget.
 */
class Pinpress_Popular_Boards_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'pinpress_popular_boards',
			__( 'Popular Boards', 'pingrid-connect' ),
			['description' => __( 'Displays the most popular boards.', 'pingrid-connect' )]
		);
	}

	public function widget( $args, $instance ): void {
		$title = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Popular Boards', 'pingrid-connect' );
		$count = ! empty( $instance['count'] ) ? absint( $instance['count'] ) : 5;

		$boards = get_terms([
			'taxonomy'   => 'pinpress_board',
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => $count * 2, // Fetch extra to account for filtering
			'hide_empty' => true,
			'meta_query' => [
				'relation' => 'OR',
				[
					'key'     => '_pinpress_privacy',
					'value'   => 'private',
					'compare' => '!=',
				],
				[
					'key'     => '_pinpress_privacy',
					'compare' => 'NOT EXISTS',
				],
			],
		]);

		if ( empty( $boards ) || is_wp_error( $boards ) ) {
			return;
		}

		echo wp_kses_post( $args['before_widget'] );

		if ( $title ) {
			echo wp_kses_post( $args['before_title'] )
				. esc_html( apply_filters( 'widget_title', $title ) )
				. wp_kses_post( $args['after_title'] );
		}
		?>
		<?php
		// Batch fetch one pin per board for thumbnails to avoid N+1 queries.
		$board_ids = wp_list_pluck( $boards, 'term_id' );
		$thumb_pins = get_posts([
			'post_type'        => 'post',
			'posts_per_page'   => count( $board_ids ),
			'tax_query'        => [[
				'taxonomy' => 'pinpress_board',
				'field'    => 'term_id',
				'terms'    => $board_ids,
			]],
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		]);
		// Build board_id → thumbnail_url map.
		$board_thumbs = [];
		if ( ! empty( $thumb_pins ) ) {
			update_meta_cache( 'post', $thumb_pins );
			foreach ( $thumb_pins as $pin_id ) {
				$pin_boards = wp_get_post_terms( $pin_id, 'pinpress_board', [ 'fields' => 'ids' ] );
				if ( ! is_wp_error( $pin_boards ) ) {
					foreach ( $pin_boards as $bid ) {
						if ( in_array( $bid, $board_ids, true ) && ! isset( $board_thumbs[ $bid ] ) ) {
							$url = get_the_post_thumbnail_url( $pin_id, 'thumbnail' );
							if ( $url ) {
								$board_thumbs[ $bid ] = $url;
							}
						}
					}
				}
			}
		}
		?>
		<ul class="pinpress-popular-boards-widget space-y-3">
			<?php foreach ( $boards as $board ) :
				$thumb = $board_thumbs[ $board->term_id ] ?? '';
				?>
				<li>
					<a href="<?php echo esc_url( get_term_link( $board ) ); ?>" class="flex items-center gap-3 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-lg p-2 -m-2 transition-colors">
						<?php if ( $thumb ) : ?>
							<img src="<?php echo esc_url( $thumb ); ?>" alt="" class="w-10 h-10 rounded-lg object-cover flex-shrink-0">
						<?php else : ?>
							<div class="w-10 h-10 rounded-lg bg-gray-200 dark:bg-gray-600 flex-shrink-0"></div>
						<?php endif; ?>
						<div class="flex-1 min-w-0">
							<div class="font-medium text-gray-900 dark:text-white truncate"><?php echo esc_html( $board->name ); ?></div>
							<div class="text-sm text-gray-500 dark:text-gray-400"><?php echo esc_html( $board->count ); ?> <?php esc_html_e( 'pins', 'pingrid-connect' ); ?></div>
						</div>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		echo wp_kses_post( $args['after_widget'] );
	}

	public function form( $instance ): void {
		$title = $instance['title'] ?? __( 'Popular Boards', 'pingrid-connect' );
		$count = $instance['count'] ?? 5;
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'pingrid-connect' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text"
				   value="<?php echo esc_attr( $title ); ?>">
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"><?php esc_html_e( 'Number of boards:', 'pingrid-connect' ); ?></label>
			<input class="tiny-text" id="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'count' ) ); ?>" type="number"
				   min="1" max="10" value="<?php echo esc_attr( $count ); ?>">
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ): array {
		return [
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
			'count' => absint( $new_instance['count'] ?? 5 ),
		];
	}
}

/**
 * Pin Statistics Widget.
 */
class Pinpress_Pin_Stats_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'pinpress_pin_stats',
			__( 'Pin Statistics', 'pingrid-connect' ),
			['description' => __( 'Displays statistics for the current pin.', 'pingrid-connect' )]
		);
	}

	public function widget( $args, $instance ): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		$pin_id = get_the_ID();
		$title = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Pin Statistics', 'pingrid-connect' );

		$likes = (int) get_post_meta( $pin_id, '_pinpress_likes', true );
		$saves = (int) get_post_meta( $pin_id, '_pinpress_saves', true );
		$views = (int) get_post_meta( $pin_id, '_pinpress_views', true );
		$comments = get_comments_number( $pin_id );

		echo wp_kses_post( $args['before_widget'] );

		if ( $title ) {
			echo wp_kses_post( $args['before_title'] )
				. esc_html( apply_filters( 'widget_title', $title ) )
				. wp_kses_post( $args['after_title'] );
		}
		?>
		<div class="pinpress-pin-stats-widget grid grid-cols-2 gap-4">
			<div class="text-center p-3 bg-gray-100 dark:bg-gray-700 rounded-lg">
				<div class="text-2xl font-bold text-pinterest-red"><?php echo esc_html( number_format_i18n( $likes ) ); ?></div>
				<div class="text-xs text-gray-500 dark:text-gray-400"><?php esc_html_e( 'Likes', 'pingrid-connect' ); ?></div>
			</div>
			<div class="text-center p-3 bg-gray-100 dark:bg-gray-700 rounded-lg">
				<div class="text-2xl font-bold text-pinterest-red"><?php echo esc_html( number_format_i18n( $saves ) ); ?></div>
				<div class="text-xs text-gray-500 dark:text-gray-400"><?php esc_html_e( 'Saves', 'pingrid-connect' ); ?></div>
			</div>
			<div class="text-center p-3 bg-gray-100 dark:bg-gray-700 rounded-lg">
				<div class="text-2xl font-bold text-gray-900 dark:text-white"><?php echo esc_html( number_format_i18n( $views ) ); ?></div>
				<div class="text-xs text-gray-500 dark:text-gray-400"><?php esc_html_e( 'Views', 'pingrid-connect' ); ?></div>
			</div>
			<div class="text-center p-3 bg-gray-100 dark:bg-gray-700 rounded-lg">
				<div class="text-2xl font-bold text-gray-900 dark:text-white"><?php echo esc_html( number_format_i18n( $comments ) ); ?></div>
				<div class="text-xs text-gray-500 dark:text-gray-400"><?php esc_html_e( 'Comments', 'pingrid-connect' ); ?></div>
			</div>
		</div>
		<?php
		echo wp_kses_post( $args['after_widget'] );
	}

	public function form( $instance ): void {
		$title = $instance['title'] ?? __( 'Pin Statistics', 'pingrid-connect' );
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'pingrid-connect' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text"
				   value="<?php echo esc_attr( $title ); ?>">
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ): array {
		return [
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
		];
	}
}

/**
 * Trending Pins Widget.
 */
class Pinpress_Trending_Pins_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'pinpress_trending_pins',
			__( 'Trending Pins', 'pingrid-connect' ),
			['description' => __( 'Displays trending pins based on recent engagement.', 'pingrid-connect' )]
		);
	}

	public function widget( $args, $instance ): void {
		$title = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Trending Pins', 'pingrid-connect' );
		$count = ! empty( $instance['count'] ) ? absint( $instance['count'] ) : 6;

		// Get pins with most likes/saves in the last 7 days
		$trending_pins = get_posts([
			'post_type'      => 'post',
			'posts_per_page' => $count,
			'meta_key'       => '_pinpress_likes',
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
			'date_query'     => [
				['after' => '1 week ago'],
			],
		]);

		if ( empty( $trending_pins ) ) {
			// Fallback to most liked overall
			$trending_pins = get_posts([
				'post_type'      => 'post',
				'posts_per_page' => $count,
				'meta_key'       => '_pinpress_likes',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
			]);
		}

		if ( empty( $trending_pins ) ) {
			return;
		}

		echo wp_kses_post( $args['before_widget'] );

		if ( $title ) {
			echo wp_kses_post( $args['before_title'] )
				. esc_html( apply_filters( 'widget_title', $title ) )
				. wp_kses_post( $args['after_title'] );
		}
		?>
		<div class="pinpress-trending-pins-widget grid grid-cols-2 gap-2">
			<?php
			// Prime meta cache for all trending pins to avoid N+1 queries.
			$pin_ids = wp_list_pluck( $trending_pins, 'ID' );
			update_meta_cache( 'post', $pin_ids );
			?>
			<?php foreach ( $trending_pins as $pin ) :
				$thumb = get_the_post_thumbnail_url( $pin->ID, 'thumbnail' );
				if ( ! $thumb ) continue;
				$likes = (int) get_post_meta( $pin->ID, '_pinpress_likes', true );
				?>
				<a href="<?php echo esc_url( get_permalink( $pin->ID ) ); ?>" class="block rounded-lg overflow-hidden hover:opacity-90 transition-opacity relative group">
					<img src="<?php echo esc_url( $thumb ); ?>"
						 alt="<?php echo esc_attr( $pin->post_title ); ?>"
						 class="w-full h-24 object-cover">
					<div class="absolute bottom-0 left-0 right-0 bg-gradient-to-t from-black/60 to-transparent p-2 opacity-0 group-hover:opacity-100 transition-opacity">
						<span class="text-white text-xs flex items-center gap-1">
							<svg class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
							<?php echo esc_html( $likes ); ?>
						</span>
					</div>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
		echo wp_kses_post( $args['after_widget'] );
	}

	public function form( $instance ): void {
		$title = $instance['title'] ?? __( 'Trending Pins', 'pingrid-connect' );
		$count = $instance['count'] ?? 6;
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'pingrid-connect' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text"
				   value="<?php echo esc_attr( $title ); ?>">
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"><?php esc_html_e( 'Number of pins:', 'pingrid-connect' ); ?></label>
			<input class="tiny-text" id="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"
				   name="<?php echo esc_attr( $this->get_field_name( 'count' ) ); ?>" type="number"
				   min="2" max="12" value="<?php echo esc_attr( $count ); ?>">
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ): array {
		return [
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
			'count' => absint( $new_instance['count'] ?? 6 ),
		];
	}
}

/**
 * Register all widgets.
 */
function pinpress_register_widgets(): void {
	register_widget( 'Pinpress_Related_Pins_Widget' );
	register_widget( 'Pinpress_Popular_Boards_Widget' );
	register_widget( 'Pinpress_Pin_Stats_Widget' );
	register_widget( 'Pinpress_Trending_Pins_Widget' );
}
add_action( 'widgets_init', 'pinpress_register_widgets' );
