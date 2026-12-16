<?php
/**
 * A search index for pins, because WordPress search cannot find them.
 *
 * Worth being specific about what was wrong, because it is not obvious and
 * it quietly wasted everything the labelling does.
 *
 * WordPress search is a LIKE across post_title, post_excerpt and
 * post_content. A pin has a title and almost never any content, so there was
 * effectively one field to search. Worse, the s parameter has never looked
 * at taxonomy terms, which means the topics a member chose and the topics
 * the tagger wrote were both invisible to the search box on the same site
 * that paid to produce them. Somebody could label four thousand pins
 * "kitchen" and searching for kitchen would find none of them.
 *
 * So: one row per pin holding everything worth matching on, with a FULLTEXT
 * index over it. The title goes in twice, which is the only weighting a
 * single column allows, and is enough to keep a pin called "Sofa" above one
 * that merely mentions sofas in passing.
 *
 * Deliberately local. It is an index over the site's own content, and there
 * is no version of it a server elsewhere could do better, so putting it
 * elsewhere would buy nothing and cost an outage.
 *
 * @package Pingrid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Full text search over pins.
 */
final class Pinpress_Search_Index {

	/**
	 * Bumped when the table shape changes.
	 */
	private const SCHEMA_VERSION = 1;

	/**
	 * Where the installed version is remembered.
	 */
	private const SCHEMA_KEY = 'pinpress_search_index_schema';

	/**
	 * Shortest word MySQL will index by default.
	 *
	 * Anything shorter is dropped rather than sent, because a two letter
	 * token in boolean mode matches nothing and drags the whole expression
	 * down with it.
	 */
	private const MIN_TOKEN = 3;

	/**
	 * How many IDs one search returns.
	 *
	 * The results are handed to WP_Query as post__in, so this is the depth a
	 * visitor can page through. Nobody reaches page twenty five of a search.
	 */
	private const MAX_RESULTS = 500;

	/**
	 * The cron hook that fills the index for pins that predate it.
	 */
	private const BACKFILL_EVENT = 'pinpress_search_backfill';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'after_switch_theme', array( __CLASS__, 'install' ) );

		/*
		 * Existing pins have to get in somehow, and asking the owner to press
		 * a button they will never find is not a plan. This fills the index
		 * in the background and then takes itself off the schedule, so the
		 * cost is paid once and never again.
		 */
		add_action( self::BACKFILL_EVENT, array( __CLASS__, 'work' ) );

		if ( ! wp_next_scheduled( self::BACKFILL_EVENT ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::BACKFILL_EVENT );
		}

		/*
		 * After the tagger at 30 and the product matcher at 40, so a pin is
		 * indexed with the labels just written for it rather than a moment
		 * before they arrive.
		 */
		add_action( 'save_post_post', array( __CLASS__, 'on_save' ), 50, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'remove' ) );

		// Terms change without the post being saved often enough to matter.
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms' ), 10, 4 );
	}

	/**
	 * The table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'pinpress_search_index';
	}

	/**
	 * Create the table.
	 *
	 * Deliberately not dbDelta. dbDelta does not understand FULLTEXT KEY and
	 * will try to add it again on every run, which on a large table is a
	 * long lock for no reason at all.
	 *
	 * @return void
	 */
	public static function install(): void {
		if ( (int) get_option( self::SCHEMA_KEY, 0 ) === self::SCHEMA_VERSION ) {
			return;
		}

		global $wpdb;

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$table} (
				pin_id BIGINT UNSIGNED NOT NULL,
				content MEDIUMTEXT NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (pin_id),
				FULLTEXT KEY content (content)
			) ENGINE=InnoDB {$collate}"
		);

		update_option( self::SCHEMA_KEY, self::SCHEMA_VERSION, false );
	}

	/**
	 * Whether searching through the index is possible right now.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		static $available = false;

		/*
		 * Only a yes is remembered. A no has to be asked again, because the
		 * backfill worker creates the table mid-request and would otherwise
		 * spend the rest of that request believing its own earlier answer.
		 */
		if ( $available ) {
			return true;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$available = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) );

		return $available;
	}

	/**
	 * Index one pin.
	 *
	 * @param int     $pin_id Pin ID.
	 * @param WP_Post $post   Post object.
	 * @return void
	 */
	public static function on_save( $pin_id, $post = null ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			self::remove( (int) $pin_id );

			return;
		}

		self::index( (int) $pin_id );
	}

	/**
	 * Reindex when a pin's terms change on their own.
	 *
	 * @param int    $object_id Object the terms were set on.
	 * @param array  $terms     Terms.
	 * @param array  $tt_ids    Term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function on_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '' ): void {
		unset( $terms, $tt_ids );

		if ( ! in_array( $taxonomy, array( 'pinpress_topic', 'pinpress_board' ), true ) ) {
			return;
		}

		if ( 'post' !== get_post_type( (int) $object_id ) ) {
			return;
		}

		self::index( (int) $object_id );
	}

	/**
	 * Write a pin's row.
	 *
	 * @param int $pin_id Pin ID.
	 * @return bool Whether anything was written.
	 */
	public static function index( int $pin_id ): bool {
		if ( $pin_id < 1 || ! self::is_available() ) {
			return false;
		}

		$content = self::content_for( $pin_id );

		if ( '' === $content ) {
			self::remove( $pin_id );

			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (pin_id, content, updated_at)
					VALUES (%d, %s, %s)
					ON DUPLICATE KEY UPDATE content = VALUES(content), updated_at = VALUES(updated_at)',
				self::table(),
				$pin_id,
				$content,
				current_time( 'mysql', true )
			)
		);

		return true;
	}

	/**
	 * Drop a pin's row.
	 *
	 * @param int $pin_id Pin ID.
	 * @return void
	 */
	public static function remove( $pin_id ): void {
		if ( ! self::is_available() ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), array( 'pin_id' => (int) $pin_id ), array( '%d' ) );
	}

	/**
	 * Everything about a pin that is worth matching on.
	 *
	 * @param int $pin_id Pin ID.
	 * @return string
	 */
	public static function content_for( int $pin_id ): string {
		$post = get_post( $pin_id );

		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type ) {
			return '';
		}

		$title = (string) $post->post_title;

		/*
		 * The title twice. A single column cannot carry per-field weights,
		 * and repetition is the accepted way to say that a word in the title
		 * counts for more than the same word buried in a description.
		 */
		$parts = array( $title, $title, (string) $post->post_content );

		foreach ( array( 'pinpress_topic', 'pinpress_board' ) as $taxonomy ) {
			$terms = get_the_terms( $pin_id, $taxonomy );

			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$parts[] = (string) $term->name;
				}
			}
		}

		// The alt text, which describes what is actually in the image.
		$thumb = (int) get_post_thumbnail_id( $pin_id );

		if ( $thumb > 0 ) {
			$parts[] = (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true );
		}

		$content = wp_strip_all_tags( implode( ' ', array_filter( $parts ) ) );

		// Long descriptions add noise and cost more to index than they return.
		return trim( mb_substr( $content, 0, 8000 ) );
	}

	/**
	 * Ordered pin IDs matching a query.
	 *
	 * @param string $query Raw search text from a visitor.
	 * @param int    $limit How many at most.
	 * @return array<int, int> Empty when there is nothing to search for.
	 */
	public static function search( string $query, int $limit = 0 ): array {
		if ( ! self::is_available() ) {
			return array();
		}

		$expression = self::expression( $query );

		if ( '' === $expression ) {
			return array();
		}

		global $wpdb;

		$limit = $limit > 0 ? min( $limit, self::MAX_RESULTS ) : self::MAX_RESULTS;

		/*
		 * The same expression twice: once to filter and once to score. MySQL
		 * recognises the repeat and evaluates it once.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT pin_id FROM %i
					WHERE MATCH(content) AGAINST (%s IN BOOLEAN MODE)
					ORDER BY MATCH(content) AGAINST (%s IN BOOLEAN MODE) DESC
					LIMIT %d',
				self::table(),
				$expression,
				$expression,
				$limit
			)
		);

		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Turn what a visitor typed into a boolean-mode expression.
	 *
	 * Boolean mode rather than natural language, for two reasons. It allows
	 * a trailing wildcard, so "sofa" finds "sofas" without a stemmer. And it
	 * lets synonyms be added as alternatives, which is what makes "couch"
	 * find a pin nobody ever tagged with that word.
	 *
	 * Every operator a visitor might type is stripped first. A search box is
	 * not a query language, and a stray minus sign silently excluding half
	 * the library is the kind of bug nobody ever reports.
	 *
	 * @param string $query Raw text.
	 * @return string
	 */
	public static function expression( string $query ): string {
		$query = str_replace( array( '+', '-', '>', '<', '(', ')', '~', '*', '"', '@' ), ' ', $query );

		$words = preg_split( '/[^\p{L}\p{N}_]+/u', mb_strtolower( trim( $query ) ) );

		if ( ! is_array( $words ) ) {
			return '';
		}

		$synonyms = self::synonyms();
		$tokens   = array();

		foreach ( $words as $word ) {
			if ( mb_strlen( $word ) < self::MIN_TOKEN ) {
				continue;
			}

			$tokens[ $word . '*' ] = true;

			// "couch" also looks for "sofa", when the vocabulary says so.
			if ( isset( $synonyms[ $word ] ) && $synonyms[ $word ] !== $word ) {
				foreach ( (array) preg_split( '/\s+/', $synonyms[ $word ] ) as $part ) {
					if ( mb_strlen( (string) $part ) >= self::MIN_TOKEN ) {
						$tokens[ $part . '*' ] = true;
					}
				}
			}
		}

		// Twenty words is already an essay, and each one costs an index scan.
		return implode( ' ', array_slice( array_keys( $tokens ), 0, 20 ) );
	}

	/**
	 * The synonym map, when this site has one.
	 *
	 * Read from the grant the cloud client has already cached, so a search
	 * never waits on the network. Sites without a plan simply search without
	 * synonyms, which is exactly what they do today.
	 *
	 * @return array<string, string>
	 */
	private static function synonyms(): array {
		if ( ! class_exists( 'Pinpress_Cloud' ) ) {
			return array();
		}

		$grant = Pinpress_Cloud::ai_grant();
		$vocab = is_array( $grant['vocabulary'] ?? null ) ? $grant['vocabulary'] : array();
		$map   = is_array( $vocab['synonyms'] ?? null ) ? $vocab['synonyms'] : array();

		$out = array();

		foreach ( $map as $alternative => $canonical ) {
			$out[ mb_strtolower( (string) $alternative ) ] = mb_strtolower( (string) $canonical );
		}

		return $out;
	}

	/**
	 * How many published pins are not in the index.
	 *
	 * @return int
	 */
	public static function missing(): int {
		if ( ! self::is_available() ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i p
					LEFT JOIN %i i ON i.pin_id = p.ID
					WHERE p.post_type = %s AND p.post_status = %s AND i.pin_id IS NULL',
				$wpdb->posts,
				self::table(),
				'post',
				'publish'
			)
		);
	}

	/**
	 * One backfill pass, then stop when there is nothing left.
	 *
	 * The table is created here as well as on theme switch, because a site
	 * that updates rather than switches never fires after_switch_theme and
	 * would otherwise wait forever for a table nobody made.
	 *
	 * @return void
	 */
	public static function work(): void {
		self::install();

		if ( 0 === self::backfill( 200 ) && 0 === self::missing() ) {
			// Done. Nothing to do every hour for the rest of the site's life.
			wp_clear_scheduled_hook( self::BACKFILL_EVENT );
		}
	}

	/**
	 * Index a batch of pins that are not yet in there.
	 *
	 * @param int $limit How many.
	 * @return int How many were written.
	 */
	public static function backfill( int $limit = 200 ): int {
		if ( ! self::is_available() ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT p.ID FROM %i p
					LEFT JOIN %i i ON i.pin_id = p.ID
					WHERE p.post_type = %s AND p.post_status = %s AND i.pin_id IS NULL
					LIMIT %d',
				$wpdb->posts,
				self::table(),
				'post',
				'publish',
				max( 1, $limit )
			)
		);

		$done = 0;

		foreach ( (array) $ids as $id ) {
			if ( self::index( (int) $id ) ) {
				++$done;
			}
		}

		return $done;
	}
}
