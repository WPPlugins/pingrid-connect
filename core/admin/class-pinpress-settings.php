<?php
/**
 * Pingrid Settings Page.
 *
 * @package Pingrid_Core
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings class for Pingrid.
 */
final class Pinpress_Settings {

	private const OPTION_NAME = 'pinpress_settings';

	private const DEFAULTS = [
		// General
		'pins_per_page'         => 20,
		'enable_comments'       => true,
		'enable_likes'          => true,
		'enable_saves'          => true,
		'enable_follows'        => true,
		'pin_creation_role'     => 'all',
		'require_login_to_view' => false,

		// Upload
		'max_file_size'         => 5,
		'allowed_file_types'    => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
		'max_image_width'       => 4096,
		'max_image_height'      => 4096,
		'generate_thumbnails'   => true,

		// Display
		'grid_column_width'     => 236,
		'grid_gap'              => 16,
		'show_pin_titles'       => false,
		'show_pin_authors'      => true,
		'lazy_load_images'      => true,
		'feed_type'             => 'hybrid',

		// Moderation
		'moderate_new_pins'     => false,
		'report_threshold'      => 5,
		'auto_hide_reported'    => true,
		'notify_admin_reports'  => true,
		'max_pins_per_day'      => 50,

		// Privacy
		'default_board_privacy' => 'public',
		'allow_private_boards'  => true,
		'show_user_stats'       => true,

		// Visual Search
		'enable_visual_search'              => false,
		'visual_search_credentials'         => [],
		'visual_search_max_labels'          => 10,
		'visual_search_min_confidence'      => 70,
		'visual_search_rate_limit'          => 10,

		// Media pipeline
		'image_format'                  => 'auto',
		'video_poster_auto'             => true,
		'video_ffmpeg_path'             => '',

		// Installable app
		'pwa_enabled'                   => false,
		'pwa_push_enabled'              => false,
		'pwa_short_name'                => '',
		'pwa_theme_color'               => '',
		'pwa_icon_id'                   => 0,

		// Affiliate links and click tracking
		'affiliate_enabled'             => false,
		'affiliate_rules'               => '',
		'outbound_dofollow'             => false,

		// Ads (the site owner's own inventory)
		'ads_enabled'                   => false,
		'ads_frequency'                 => 12,
		'ads_hide_for_roles'            => 'administrator,editor',

		// CDN offload (credentials belong to the site owner)
		'cdn_enabled'                   => false,
		'cdn_provider'                  => 's3',
		'cdn_bucket'                    => '',
		'cdn_region'                    => 'us-east-1',
		'cdn_endpoint'                  => '',
		'cdn_prefix'                    => '',
		'cdn_public_url'                => '',
		'cdn_delete_local'              => false,
		'cdn_access_key'                => '',
		'cdn_secret_key'                => '',
		'watermark_enabled'             => false,
		'watermark_logo_id'             => 0,
		'watermark_text'                => '',
		'watermark_position'            => 'bottom-right',
		'watermark_opacity'             => 70,
		'watermark_scale'               => 18,
		'watermark_margin'              => 24,
		'watermark_font_path'           => '',

		// Skin Tone Search
		'enable_skin_tone_search'       => true,

		/*
		 * The licence key. It unlocks nothing on this site, because the
		 * build already decided that. It identifies the site to our service
		 * for the network features and for updates.
		 */
		'licence_key'                   => '',

		/*
		 * AI.
		 *
		 * The key belongs to the site owner and the bill goes to them. We
		 * never proxy inference, never resell tokens and never hold anyone
		 * else's credit. What our service supplies is permission and the
		 * prompt recipes, which is why a key on its own switches nothing on.
		 */
		'ai_provider'                   => 'openai',
		'ai_api_key'                    => '',
		'ai_model_text'                 => 'gpt-4o-mini',
		'ai_model_vision'               => 'gpt-4o-mini',
		'ai_model_embed'                => 'text-embedding-3-small',
		'ai_model_image'                => '',
		'ai_monthly_cap_usd'            => 10,
		'ai_auto_tag'                   => false,
		'ai_auto_tag_apply'             => false,

		// Accent Color (set by setup wizard)
		'accent_color'                  => '#e60023',
	];

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Get the default settings values.
	 *
	 * @return array
	 */
	public static function get_defaults(): array {
		return self::DEFAULTS;
	}

	private function __construct() {
		add_action( 'admin_menu', [$this, 'add_settings_page'] );
		add_action( 'admin_init', [$this, 'register_settings'] );
	}

	public function add_settings_page(): void {
		add_submenu_page(
			'edit.php',
			__( 'Pingrid Settings', 'pingrid-connect' ),
			__( 'Settings', 'pingrid-connect' ),
			'manage_options',
			'pinpress-settings',
			[$this, 'render_settings_page']
		);
	}

	public function register_settings(): void {
		register_setting(
			'pinpress_settings_group',
			self::OPTION_NAME,
			['sanitize_callback' => [$this, 'sanitize_settings']]
		);

		$this->register_general_settings();
		$this->register_upload_settings();
		$this->register_display_settings();
		$this->register_moderation_settings();
		$this->register_privacy_settings();
		$this->register_visual_search_settings();
		$this->register_media_settings();
		$this->register_monetization_settings();
		$this->register_ai_settings();
	}

	/**
	 * AI settings.
	 *
	 * Two things are true at once here and the screen has to say both. The
	 * site owner pays the provider directly with their own key, so nothing
	 * runs on our credit and nobody is reselling tokens. And the features
	 * are licensed, so a key without a plan does nothing at all: the prompt
	 * recipes arrive from the service and there is nothing to send a model
	 * without them.
	 *
	 * @return void
	 */
	private function register_ai_settings(): void {
		add_settings_section(
			'pinpress_ai',
			__( 'AI Settings', 'pingrid-connect' ),
			fn() => $this->render_ai_status(),
			'pinpress-settings-ai'
		);

		/*
		 * Only in the Pro build. A free install has nothing for a key to
		 * reach: no network client, no update checker. A field that quietly
		 * does nothing is worse than no field, because somebody will paste a
		 * key into it and wait.
		 */
		if ( class_exists( 'Pinpress_Features' ) && Pinpress_Features::is_pro() ) {
			$this->add_password_field(
				'licence_key',
				__( 'Licence Key', 'pingrid-connect' ),
				'ai',
				__( 'From your purchase receipt. Everything installed on this site already works without it. The key is what lets the network features run, and what brings you updates.', 'pingrid-connect' )
			);
		}

		$this->add_select_field(
			'ai_provider',
			__( 'Provider', 'pingrid-connect' ),
			'ai',
			array(
				'openai'     => __( 'OpenAI', 'pingrid-connect' ),
				'anthropic'  => __( 'Anthropic', 'pingrid-connect' ),
				'gemini'     => __( 'Google Gemini', 'pingrid-connect' ),
				'openrouter' => __( 'OpenRouter', 'pingrid-connect' ),
			)
		);

		$this->add_password_field(
			'ai_api_key',
			__( 'API Key', 'pingrid-connect' ),
			'ai',
			__( 'Your own key, billed to your own account. Safer still: put it in wp-config.php as PINPRESS_AI_KEY, where it stays out of the database and out of every backup. A constant always wins over this field.', 'pingrid-connect' )
		);

		$this->add_text_field( 'ai_model_text', __( 'Text Model', 'pingrid-connect' ), 'ai', __( 'For example gpt-4o-mini, claude-haiku-4-5, or gemini-2.0-flash.', 'pingrid-connect' ) );
		$this->add_text_field( 'ai_model_image', __( 'Image Model', 'pingrid-connect' ), 'ai', __( 'For AI image generation. For example gpt-image-1 or imagen-3.0-generate-002. Leave blank for the provider default.', 'pingrid-connect' ) );
		$this->add_text_field( 'ai_model_vision', __( 'Vision Model', 'pingrid-connect' ), 'ai', __( 'Used to look at pin images. Must be a model that accepts images.', 'pingrid-connect' ) );
		$this->add_text_field( 'ai_model_embed', __( 'Embedding Model', 'pingrid-connect' ), 'ai', __( 'Used for similarity. Anthropic does not offer embeddings; pick another provider if you want them.', 'pingrid-connect' ) );

		add_settings_field(
			'ai_monthly_cap_usd',
			__( 'Monthly Spend Cap (USD)', 'pingrid-connect' ),
			fn() => $this->render_money_field( 'ai_monthly_cap_usd', __( 'Work stops for the rest of the month once the estimate reaches this. The estimate is ours, from the token counts the provider reports; your invoice is the number that counts.', 'pingrid-connect' ) ),
			'pinpress-settings-ai',
			'pinpress_ai'
		);

		$this->add_checkbox_field( 'ai_auto_tag', __( 'Label New Pins', 'pingrid-connect' ), 'ai', __( 'Look at each published pin and suggest topics from your existing list, plus alt text when the image has none', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'ai_auto_tag_apply', __( 'Apply Labels Automatically', 'pingrid-connect' ), 'ai', __( 'Add the chosen topics to the pin. Leave this off to record the suggestions without changing anything', 'pingrid-connect' ) );
	}

	/**
	 * The section description, which doubles as a status line.
	 *
	 * A settings screen that cannot tell you why nothing is happening is a
	 * support ticket waiting to be written.
	 *
	 * @return void
	 */
	private function render_ai_status(): void {
		echo '<p>' . esc_html__( 'Labelling, alt text and similarity, run on your own provider account. Pingrid never proxies these calls and never charges for tokens.', 'pingrid-connect' ) . '</p>';

		if ( ! class_exists( 'Pinpress_AI' ) ) {
			return;
		}

		$has_key  = '' !== Pinpress_AI::key();
		$licensed = class_exists( 'Pinpress_Features' ) && Pinpress_Features::has( 'cloud_ai' );
		$grant    = class_exists( 'Pinpress_Cloud' ) ? Pinpress_Cloud::ai_grant() : array();
		$spent    = Pinpress_AI::spent_this_month();
		$cap      = Pinpress_AI::cap();

		$rows = array(
			__( 'API key', 'pingrid-connect' )          => $has_key ? __( 'Set', 'pingrid-connect' ) : __( 'Missing', 'pingrid-connect' ),
			__( 'Plan', 'pingrid-connect' )             => $licensed ? __( 'Licensed', 'pingrid-connect' ) : __( 'Not on this plan', 'pingrid-connect' ),
			__( 'Recipes', 'pingrid-connect' )          => array() !== $grant
				/* translators: %d: recipe version number. */
				? sprintf( __( 'Version %d', 'pingrid-connect' ), (int) ( $grant['version'] ?? 0 ) )
				: __( 'Not received', 'pingrid-connect' ),
			__( 'Spent this month', 'pingrid-connect' ) => sprintf( '$%1$s / $%2$s', number_format_i18n( $spent, 2 ), number_format_i18n( $cap, 2 ) ),
		);

		echo '<table class="widefat striped" style="max-width:520px;margin:12px 0;"><tbody>';

		foreach ( $rows as $label => $value ) {
			printf(
				'<tr><td style="width:45%%;"><strong>%1$s</strong></td><td>%2$s</td></tr>',
				esc_html( $label ),
				esc_html( $value )
			);
		}

		echo '</tbody></table>';

		if ( $licensed && $has_key && array() === $grant ) {
			printf(
				'<p class="description">%s</p>',
				esc_html__( 'The prompt recipes have not arrived yet. They are fetched on a schedule and cached; nothing will run until they do.', 'pingrid-connect' )
			);
		}
	}

	/**
	 * A money field. absint would have quietly turned 2.50 into 2.
	 *
	 * @param string $field       Setting key.
	 * @param string $description Help text.
	 * @return void
	 */
	private function render_money_field( string $field, string $description = '' ): void {
		printf(
			'<input type="number" step="0.01" min="0" max="10000" name="%1$s[%2$s]" value="%3$s" class="small-text">',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $field ),
			esc_attr( (string) $this->get( $field, 0 ) )
		);

		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	/**
	 * Media pipeline settings.
	 *
	 * @return void
	 */
	private function register_media_settings(): void {
		add_settings_section(
			'pinpress_media',
			__( 'Media Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Image formats, watermarking and storage offload.', 'pingrid-connect' ) ),
			'pinpress-settings-media'
		);

		$this->add_select_field(
			'image_format',
			__( 'Generated Image Format', 'pingrid-connect' ),
			'media',
			array(
				'auto'     => __( 'Best available (AVIF, then WebP)', 'pingrid-connect' ),
				'webp'     => __( 'WebP', 'pingrid-connect' ),
				'original' => __( 'Keep the original format', 'pingrid-connect' ),
			)
		);

		$this->add_checkbox_field( 'video_poster_auto', __( 'Automatic Video Posters', 'pingrid-connect' ), 'media', __( 'Extract a poster frame with ffmpeg when the server allows it', 'pingrid-connect' ) );
		$this->add_text_field( 'video_ffmpeg_path', __( 'ffmpeg Path', 'pingrid-connect' ), 'media', __( 'Leave empty to detect automatically.', 'pingrid-connect' ) );

		$this->add_checkbox_field( 'watermark_enabled', __( 'Watermark Images', 'pingrid-connect' ), 'media', __( 'Stamp generated sizes. Originals are never changed.', 'pingrid-connect' ) );
		$this->add_number_field( 'watermark_logo_id', __( 'Watermark Logo (attachment ID)', 'pingrid-connect' ), 'media', 0, 999999999, __( 'Leave 0 to use text instead.', 'pingrid-connect' ) );
		$this->add_text_field( 'watermark_text', __( 'Watermark Text', 'pingrid-connect' ), 'media', __( 'Defaults to the site name.', 'pingrid-connect' ) );
		$this->add_select_field(
			'watermark_position',
			__( 'Watermark Position', 'pingrid-connect' ),
			'media',
			array(
				'top-left'      => __( 'Top left', 'pingrid-connect' ),
				'top-center'    => __( 'Top centre', 'pingrid-connect' ),
				'top-right'     => __( 'Top right', 'pingrid-connect' ),
				'middle-left'   => __( 'Middle left', 'pingrid-connect' ),
				'middle-center' => __( 'Middle centre', 'pingrid-connect' ),
				'middle-right'  => __( 'Middle right', 'pingrid-connect' ),
				'bottom-left'   => __( 'Bottom left', 'pingrid-connect' ),
				'bottom-center' => __( 'Bottom centre', 'pingrid-connect' ),
				'bottom-right'  => __( 'Bottom right', 'pingrid-connect' ),
			)
		);
		$this->add_number_field( 'watermark_opacity', __( 'Watermark Opacity (%)', 'pingrid-connect' ), 'media', 1, 100 );
		$this->add_number_field( 'watermark_scale', __( 'Watermark Width (% of image)', 'pingrid-connect' ), 'media', 5, 60 );
		$this->add_number_field( 'watermark_margin', __( 'Watermark Margin (px)', 'pingrid-connect' ), 'media', 0, 200 );

		$this->add_checkbox_field( 'cdn_enabled', __( 'Offload Media', 'pingrid-connect' ), 'media', __( 'Upload generated files to your own object storage', 'pingrid-connect' ) );
		$this->add_select_field(
			'cdn_provider',
			__( 'Storage Provider', 'pingrid-connect' ),
			'media',
			array(
				's3'     => __( 'Amazon S3', 'pingrid-connect' ),
				'spaces' => __( 'DigitalOcean Spaces', 'pingrid-connect' ),
				'r2'     => __( 'Cloudflare R2', 'pingrid-connect' ),
				'bunny'  => __( 'Bunny Storage', 'pingrid-connect' ),
			)
		);
		$this->add_text_field( 'cdn_bucket', __( 'Bucket or Zone', 'pingrid-connect' ), 'media' );
		$this->add_text_field( 'cdn_region', __( 'Region', 'pingrid-connect' ), 'media', __( 'For example eu-central-1.', 'pingrid-connect' ) );
		$this->add_text_field( 'cdn_endpoint', __( 'Custom Endpoint', 'pingrid-connect' ), 'media', __( 'Required for Cloudflare R2. Leave empty to derive it from the bucket and region.', 'pingrid-connect' ) );
		$this->add_text_field( 'cdn_prefix', __( 'Key Prefix', 'pingrid-connect' ), 'media', __( 'Optional folder inside the bucket, so one bucket can serve several sites.', 'pingrid-connect' ) );
		$this->add_text_field( 'cdn_public_url', __( 'Public URL', 'pingrid-connect' ), 'media', __( 'Your CDN domain, if files are not served straight from the bucket.', 'pingrid-connect' ) );
		$this->add_text_field( 'cdn_access_key', __( 'Access Key', 'pingrid-connect' ), 'media', __( 'Better set as PINPRESS_CDN_KEY in wp-config.php, which takes precedence.', 'pingrid-connect' ) );
		$this->add_password_field( 'cdn_secret_key', __( 'Secret Key', 'pingrid-connect' ), 'media', __( 'Better set as PINPRESS_CDN_SECRET in wp-config.php, which takes precedence.', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'cdn_delete_local', __( 'Delete Local Copies', 'pingrid-connect' ), 'media', __( 'Remove generated sizes from this server after upload. The original is always kept.', 'pingrid-connect' ) );
	}

	/**
	 * Affiliate and advertising settings.
	 *
	 * @return void
	 */
	private function register_monetization_settings(): void {
		add_settings_section(
			'pinpress_monetization',
			__( 'Monetization', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Affiliate links and advertising. Both run under your own accounts.', 'pingrid-connect' ) ),
			'pinpress-settings-monetization'
		);

		$this->add_checkbox_field( 'pwa_enabled', __( 'Installable App', 'pingrid-connect' ), 'monetization', __( 'Let visitors install the site to their home screen and keep it usable offline', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'pwa_push_enabled', __( 'Push Notifications', 'pingrid-connect' ), 'monetization', __( 'Let members choose to be notified on their phone. Needs the installable app above, and HTTPS.', 'pingrid-connect' ) );
		$this->add_text_field( 'pwa_short_name', __( 'App Short Name', 'pingrid-connect' ), 'monetization', __( 'Shown under the icon. Defaults to the first twelve characters of the site name.', 'pingrid-connect' ) );
		$this->add_text_field( 'pwa_theme_color', __( 'App Theme Colour', 'pingrid-connect' ), 'monetization', __( 'Hex colour for the browser chrome. Defaults to your accent colour.', 'pingrid-connect' ) );
		$this->add_number_field( 'pwa_icon_id', __( 'App Icon (attachment ID)', 'pingrid-connect' ), 'monetization', 0, 999999999, __( 'Square, at least 512px. Falls back to the site logo.', 'pingrid-connect' ) );

		$this->add_checkbox_field( 'affiliate_enabled', __( 'Track Outbound Clicks', 'pingrid-connect' ), 'monetization', __( 'Route pin destinations through /go/ so clicks can be counted', 'pingrid-connect' ) );
		$this->add_textarea_field(
			'affiliate_rules',
			__( 'Affiliate Parameters', 'pingrid-connect' ),
			'monetization',
			__( 'One host per line, followed by the query string to add. For example: amazon.com tag=yoursite-20', 'pingrid-connect' )
		);
		$this->add_checkbox_field( 'outbound_dofollow', __( 'Do-follow "Visit site" links', 'pingrid-connect' ), 'monetization', __( 'By default outbound pin links are no-follow. Enable to let them pass link equity (SEO). Affiliate links always stay "sponsored".', 'pingrid-connect' ) );

		$this->add_checkbox_field( 'ads_enabled', __( 'Show Ads', 'pingrid-connect' ), 'monetization', __( 'Render the ad slots below', 'pingrid-connect' ) );
		$this->add_number_field( 'ads_frequency', __( 'Grid Ad Every N Pins', 'pingrid-connect' ), 'monetization', 6, 60 );
		$this->add_text_field( 'ads_hide_for_roles', __( 'Hide Ads From Roles', 'pingrid-connect' ), 'monetization', __( 'Comma separated, for example administrator,editor', 'pingrid-connect' ) );
		/*
		 * The in-grid / sidebar / pin ad-code fields were removed. WordPress.org
		 * does not permit a plugin to accept arbitrary ad markup or script, so
		 * the plugin no longer offers a box to paste it into.
		 */
	}

	private function register_general_settings(): void {
		add_settings_section(
			'pinpress_general',
			__( 'General Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure general Pingrid settings.', 'pingrid-connect' ) ),
			'pinpress-settings-general'
		);

		$this->add_number_field( 'pins_per_page', __( 'Pins Per Page', 'pingrid-connect' ), 'general', 5, 100 );
		$this->add_checkbox_field( 'enable_comments', __( 'Enable Comments', 'pingrid-connect' ), 'general', __( 'Allow users to comment on pins', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'enable_likes', __( 'Enable Likes', 'pingrid-connect' ), 'general', __( 'Allow users to like pins', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'enable_saves', __( 'Enable Saves', 'pingrid-connect' ), 'general', __( 'Allow users to save pins to boards', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'enable_follows', __( 'Enable Follows', 'pingrid-connect' ), 'general', __( 'Allow users to follow each other', 'pingrid-connect' ) );
		$this->add_select_field(
			'pin_creation_role',
			__( 'Who Can Create Pins', 'pingrid-connect' ),
			'general',
			[
				'all'           => __( 'All Registered Users', 'pingrid-connect' ),
				'contributor'   => __( 'Contributors+', 'pingrid-connect' ),
				'author'        => __( 'Authors+', 'pingrid-connect' ),
				'editor'        => __( 'Editors+', 'pingrid-connect' ),
				'administrator' => __( 'Admins Only', 'pingrid-connect' ),
			]
		);
		$this->add_checkbox_field( 'enable_skin_tone_search', __( 'Enable Skin Tone Search', 'pingrid-connect' ), 'general', __( 'Allow users to filter pins by skin tone (Monk Skin Tone Scale)', 'pingrid-connect' ) );
	}

	private function register_upload_settings(): void {
		add_settings_section(
			'pinpress_upload',
			__( 'Upload Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure image upload settings and restrictions.', 'pingrid-connect' ) ),
			'pinpress-settings-upload'
		);

		$this->add_number_field( 'max_file_size', __( 'Max File Size (MB)', 'pingrid-connect' ), 'upload', 1, 50 );
		$this->add_number_field( 'max_image_width', __( 'Max Image Width (px)', 'pingrid-connect' ), 'upload', 500, 10000 );
		$this->add_number_field( 'max_image_height', __( 'Max Image Height (px)', 'pingrid-connect' ), 'upload', 500, 10000 );
	}

	private function register_display_settings(): void {
		add_settings_section(
			'pinpress_display',
			__( 'Display Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure how pins are displayed on the frontend.', 'pingrid-connect' ) ),
			'pinpress-settings-display'
		);

		$this->add_number_field( 'grid_column_width', __( 'Grid Column Width (px)', 'pingrid-connect' ), 'display', 150, 500 );
		$this->add_number_field( 'grid_gap', __( 'Grid Gap (px)', 'pingrid-connect' ), 'display', 0, 50 );
		$this->add_checkbox_field( 'show_pin_titles', __( 'Show Pin Titles', 'pingrid-connect' ), 'display', __( 'Display pin titles below images', 'pingrid-connect' ) );
		$this->add_select_field(
			'feed_type',
			__( 'Homepage Feed Type', 'pingrid-connect' ),
			'display',
			[
				'hybrid'        => __( 'Personalized + Discovery', 'pingrid-connect' ),
				'chronological' => __( 'Newest First', 'pingrid-connect' ),
				'trending'      => __( 'Trending Only', 'pingrid-connect' ),
			]
		);
	}

	private function register_moderation_settings(): void {
		add_settings_section(
			'pinpress_moderation',
			__( 'Moderation Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure content moderation and reporting settings.', 'pingrid-connect' ) ),
			'pinpress-settings-moderation'
		);

		$this->add_checkbox_field( 'moderate_new_pins', __( 'Moderate New Pins', 'pingrid-connect' ), 'moderation', __( 'Require approval for new pin submissions', 'pingrid-connect' ) );
		$this->add_number_field( 'report_threshold', __( 'Report Threshold', 'pingrid-connect' ), 'moderation', 1, 20, __( 'Number of reports before auto-hiding a pin', 'pingrid-connect' ) );
		$this->add_checkbox_field( 'auto_hide_reported', __( 'Auto-Hide Reported', 'pingrid-connect' ), 'moderation', __( 'Automatically hide pins that reach report threshold', 'pingrid-connect' ) );
		$this->add_number_field( 'max_pins_per_day', __( 'Max Pins Per User Per Day', 'pingrid-connect' ), 'moderation', 1, 100, __( 'Maximum number of pins a user can create per day', 'pingrid-connect' ) );
	}

	private function register_privacy_settings(): void {
		add_settings_section(
			'pinpress_privacy',
			__( 'Privacy Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure privacy and visibility settings.', 'pingrid-connect' ) ),
			'pinpress-settings-privacy'
		);

		$this->add_select_field(
			'default_board_privacy',
			__( 'Default Board Privacy', 'pingrid-connect' ),
			'privacy',
			[
				'public'  => __( 'Public', 'pingrid-connect' ),
				'private' => __( 'Private', 'pingrid-connect' ),
			]
		);
		$this->add_checkbox_field( 'allow_private_boards', __( 'Allow Private Boards', 'pingrid-connect' ), 'privacy', __( 'Allow users to create private boards', 'pingrid-connect' ) );
	}

	private function register_visual_search_settings(): void {
		add_settings_section(
			'pinpress_visualsearch',
			__( 'Visual Search Settings', 'pingrid-connect' ),
			fn() => $this->render_section_description( __( 'Configure Google Cloud Vision API for image-based search.', 'pingrid-connect' ) ),
			'pinpress-settings-visualsearch'
		);

		$this->add_checkbox_field( 'enable_visual_search', __( 'Enable Visual Search', 'pingrid-connect' ), 'visualsearch', __( 'Allow users to search by uploading images', 'pingrid-connect' ) );

		add_settings_field(
			'visual_search_credentials',
			__( 'Service Account Credentials (JSON)', 'pingrid-connect' ),
			fn() => $this->render_credentials_json_field(),
			'pinpress-settings-visualsearch',
			'pinpress_visualsearch'
		);

		$this->add_number_field( 'visual_search_max_labels', __( 'Max Labels', 'pingrid-connect' ), 'visualsearch', 1, 20, __( 'Maximum number of labels to detect per image', 'pingrid-connect' ) );
		$this->add_number_field( 'visual_search_min_confidence', __( 'Min Confidence (%)', 'pingrid-connect' ), 'visualsearch', 1, 100, __( 'Minimum confidence percentage for label detection', 'pingrid-connect' ) );
		$this->add_number_field( 'visual_search_rate_limit', __( 'Rate Limit', 'pingrid-connect' ), 'visualsearch', 1, 60, __( 'Maximum searches per user per minute', 'pingrid-connect' ) );
	}

	private function add_number_field( string $field, string $title, string $section, int $min, int $max, string $description = '' ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_number_field( $field, $min, $max, $description ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	private function add_checkbox_field( string $field, string $title, string $section, string $label ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_checkbox_field( $field, $label ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	private function add_password_field( string $field, string $title, string $section, string $description = '' ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_password_field( $field, $description ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	private function add_text_field( string $field, string $title, string $section, string $description = '' ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_text_field( $field, $description ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	private function add_textarea_field( string $field, string $title, string $section, string $description = '' ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_textarea_field( $field, $description ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	private function render_text_field( string $field, string $description = '' ): void {
		$value = $this->get( $field, '' );

		printf(
			'<input type="text" name="%1$s[%2$s]" value="%3$s" class="regular-text">',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $field ),
			esc_attr( (string) $value )
		);

		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	private function render_textarea_field( string $field, string $description = '' ): void {
		$value = $this->get( $field, '' );

		printf(
			'<textarea name="%1$s[%2$s]" rows="6" class="large-text code">%3$s</textarea>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $field ),
			esc_textarea( (string) $value )
		);

		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	private function add_select_field( string $field, string $title, string $section, array $options ): void {
		add_settings_field(
			$field,
			$title,
			fn() => $this->render_select_field( $field, $options ),
			"pinpress-settings-{$section}",
			"pinpress_{$section}"
		);
	}

	public function get( string $key, mixed $default = null ): mixed {
		$settings = get_option( self::OPTION_NAME, self::DEFAULTS );
		return $settings[$key] ?? $default ?? self::DEFAULTS[$key] ?? null;
	}

	public function get_all(): array {
		return array_merge( self::DEFAULTS, get_option( self::OPTION_NAME, [] ) );
	}

	public function sanitize_settings( array $input ): array {
		// Start with existing settings so fields from other tabs are preserved.
		// Each tab only submits its own fields — without merging, saving one tab
		// would wipe checkbox values from all other tabs.
		$existing  = get_option( 'pinpress_settings', self::DEFAULTS );
		$sanitized = is_array( $existing ) ? array_merge( self::DEFAULTS, $existing ) : self::DEFAULTS;

		// Determine which tab is being saved to only update those fields.
		$active_tab = isset( $input['_active_tab'] ) ? sanitize_text_field( $input['_active_tab'] ) : '';

		// Map fields to their tabs.
		$tab_fields = array(
			'general'      => array(
				'numbers'    => array( 'pins_per_page' ),
				'checkboxes' => array( 'enable_comments', 'enable_likes', 'enable_saves', 'enable_follows', 'require_login_to_view', 'enable_skin_tone_search' ),
				'selects'    => array( 'pin_creation_role' ),
			),
			'upload'       => array(
				'numbers'    => array( 'max_file_size', 'max_image_width', 'max_image_height' ),
				'checkboxes' => array( 'generate_thumbnails' ),
				'selects'    => array(),
			),
			'display'      => array(
				'numbers'    => array( 'grid_column_width', 'grid_gap' ),
				'checkboxes' => array( 'show_pin_titles', 'show_pin_authors', 'lazy_load_images' ),
				'selects'    => array( 'feed_type' ),
			),
			'moderation'   => array(
				'numbers'    => array( 'report_threshold', 'max_pins_per_day' ),
				'checkboxes' => array( 'moderate_new_pins', 'auto_hide_reported', 'notify_admin_reports' ),
				'selects'    => array(),
			),
			'privacy'      => array(
				'numbers'    => array(),
				'checkboxes' => array( 'allow_private_boards', 'show_user_stats' ),
				'selects'    => array( 'default_board_privacy' ),
			),
			'visualsearch' => array(
				'numbers'    => array( 'visual_search_max_labels', 'visual_search_min_confidence', 'visual_search_rate_limit' ),
				'checkboxes' => array( 'enable_visual_search' ),
				'selects'    => array(),
			),
			'media'        => array(
				'numbers'    => array( 'watermark_logo_id', 'watermark_opacity', 'watermark_scale', 'watermark_margin' ),
				'checkboxes' => array( 'video_poster_auto', 'watermark_enabled', 'cdn_enabled', 'cdn_delete_local' ),
				'selects'    => array( 'image_format', 'watermark_position', 'cdn_provider' ),
				'texts'      => array( 'video_ffmpeg_path', 'watermark_text', 'cdn_bucket', 'cdn_region', 'cdn_prefix', 'cdn_access_key', 'cdn_secret_key' ),
				'urls'       => array( 'cdn_endpoint', 'cdn_public_url' ),
			),
			'monetization' => array(
				'numbers'    => array( 'ads_frequency', 'pwa_icon_id' ),
				'checkboxes' => array( 'affiliate_enabled', 'ads_enabled', 'pwa_enabled', 'pwa_push_enabled', 'outbound_dofollow' ),
				'selects'    => array(),
				'texts'      => array( 'ads_hide_for_roles', 'pwa_short_name', 'pwa_theme_color' ),
				'textareas'  => array( 'affiliate_rules' ),
			),
			'ai'           => array(
				'numbers'    => array(),
				'checkboxes' => array( 'ai_auto_tag', 'ai_auto_tag_apply' ),
				'selects'    => array( 'ai_provider' ),
				'texts'      => array( 'licence_key', 'ai_api_key', 'ai_model_text', 'ai_model_vision', 'ai_model_embed', 'ai_model_image' ),
				'floats'     => array( 'ai_monthly_cap_usd' ),
			),
		);

		// If we know which tab, only sanitize that tab's fields.
		// Otherwise fall back to sanitizing everything (backwards compat).
		$tabs_to_process = $active_tab && isset( $tab_fields[ $active_tab ] )
			? array( $active_tab => $tab_fields[ $active_tab ] )
			: $tab_fields;

		foreach ( $tabs_to_process as $tab => $fields ) {
			// Numbers.
			foreach ( $fields['numbers'] as $field ) {
				if ( array_key_exists( $field, $input ) ) {
					$sanitized[ $field ] = absint( $input[ $field ] );
				}
			}

			// Checkboxes — unchecked = not in $input = false.
			foreach ( $fields['checkboxes'] as $field ) {
				$sanitized[ $field ] = ! empty( $input[ $field ] );
			}

			// Selects.
			foreach ( $fields['selects'] as $field ) {
				if ( isset( $input[ $field ] ) ) {
					$sanitized[ $field ] = sanitize_text_field( $input[ $field ] );
				}
			}

			/*
			 * Money. absint would round a $2.50 cap down to $2, and a cap
			 * that quietly differs from what the owner typed is the last
			 * thing a spending control should do.
			 */
			foreach ( $fields['floats'] ?? array() as $field ) {
				if ( array_key_exists( $field, $input ) ) {
					$sanitized[ $field ] = max( 0, min( 10000, round( (float) $input[ $field ], 2 ) ) );
				}
			}

			// Single-line text.
			foreach ( $fields['texts'] ?? array() as $field ) {
				if ( isset( $input[ $field ] ) ) {
					$sanitized[ $field ] = sanitize_text_field( wp_unslash( $input[ $field ] ) );
				}
			}

			// URL fields, validated with esc_url_raw so a bad scheme cannot slip in.
			foreach ( $fields['urls'] ?? array() as $field ) {
				if ( isset( $input[ $field ] ) ) {
					$sanitized[ $field ] = esc_url_raw( trim( (string) wp_unslash( $input[ $field ] ) ) );
				}
			}

			// Multi-line text that carries no markup.
			foreach ( $fields['textareas'] ?? array() as $field ) {
				if ( isset( $input[ $field ] ) ) {
					$sanitized[ $field ] = sanitize_textarea_field( wp_unslash( $input[ $field ] ) );
				}
			}

			/*
			 * Ad tags are scripts and iframes by nature, so they cannot pass
			 * through a sanitiser and still work. Only a user who may post
			 * unfiltered HTML can set them; for anyone else the stored value
			 * is left exactly as it was.
			 */
		}

		// Validate select fields with allowed values.
		$select_allowed = array(
			'default_board_privacy' => array( 'public', 'private' ),
			'pin_creation_role'     => array( 'all', 'contributor', 'author', 'editor', 'administrator' ),
			'feed_type'             => array( 'hybrid', 'chronological', 'trending' ),
			'image_format'          => array( 'auto', 'webp', 'original' ),
			'cdn_provider'          => array( 's3', 'spaces', 'r2', 'bunny' ),
			'ai_provider'           => array( 'openai', 'anthropic', 'gemini', 'openrouter' ),
			'watermark_position'    => array(
				'top-left',
				'top-center',
				'top-right',
				'middle-left',
				'middle-center',
				'middle-right',
				'bottom-left',
				'bottom-center',
				'bottom-right',
			),
		);
		foreach ( $select_allowed as $field => $allowed ) {
			if ( isset( $sanitized[ $field ] ) && ! in_array( $sanitized[ $field ], $allowed, true ) ) {
				$sanitized[ $field ] = self::DEFAULTS[ $field ] ?? $allowed[0];
			}
		}

		$sanitized['allowed_file_types'] = isset( $input['allowed_file_types'] ) && is_array( $input['allowed_file_types'] )
			? array_map( 'sanitize_text_field', $input['allowed_file_types'] )
			: self::DEFAULTS['allowed_file_types'];

		// Sanitize service account credentials.
		// We decode the JSON at save time and store the PHP array directly.
		// This avoids WordPress escaping layers corrupting \n in the private key.
		$sanitized['visual_search_credentials'] = [];
		if ( ! empty( $input['remove_visual_search_credentials'] ) ) {
			// User checked "Remove" — clear credentials and token cache.
			$sanitized['visual_search_credentials'] = [];
			delete_transient( 'pinpress_vision_access_token' );
		} elseif ( ! empty( $input['visual_search_credentials_raw'] ) ) {
			$raw = $input['visual_search_credentials_raw'];

			// Try decoding — handle both slashed and unslashed input.
			$decoded = json_decode( $raw, true );

			if ( ! $decoded ) {
				$decoded = json_decode( wp_unslash( $raw ), true );
			}
			if ( ! $decoded ) {
				$decoded = json_decode( stripslashes( stripslashes( $raw ) ), true );
			}
			if ( $decoded && isset( $decoded['client_email'], $decoded['private_key'], $decoded['type'] ) && 'service_account' === $decoded['type'] ) {
				$sanitized['visual_search_credentials'] = [
					'client_email' => sanitize_email( $decoded['client_email'] ),
					'private_key'  => $decoded['private_key'],
					'project_id'   => isset( $decoded['project_id'] ) ? sanitize_text_field( $decoded['project_id'] ) : '',
				];
				// Clear cached access token when credentials change.
				delete_transient( 'pinpress_vision_access_token' );
			} elseif ( ! empty( trim( $raw ) ) ) {
				add_settings_error(
					'pinpress_settings',
					'invalid_credentials',
					__( 'Invalid service account JSON. Ensure it contains "type", "client_email", and "private_key" fields.', 'pingrid-connect' ),
					'error'
				);
				// Preserve the old value on error.
				$existing = get_option( self::OPTION_NAME, [] );
				$sanitized['visual_search_credentials'] = $existing['visual_search_credentials'] ?? [];
			}
		} else {
			// Preserve existing credentials if the field was left empty.
			$existing = get_option( self::OPTION_NAME, [] );
			if ( ! empty( $existing['visual_search_credentials'] ) ) {
				$sanitized['visual_search_credentials'] = $existing['visual_search_credentials'];
			}
		}

		/*
		 * A changed key means every cached answer about this site is now
		 * about a different licence. Say so, so the token, the grant and
		 * the update check are all thrown away together rather than each
		 * expiring on its own schedule and disagreeing in between.
		 */
		$before = is_array( $existing ) ? (string) ( $existing['licence_key'] ?? '' ) : '';

		if ( $before !== (string) ( $sanitized['licence_key'] ?? '' ) ) {
			/**
			 * Fires when the licence key is replaced.
			 *
			 * @since 2.1.0
			 */
			do_action( 'pinpress_licence_key_changed' );
		}

		return $sanitized;
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'general';
		$tabs = [
			'general'        => __( 'General', 'pingrid-connect' ),
			'upload'         => __( 'Upload', 'pingrid-connect' ),
			'display'        => __( 'Display', 'pingrid-connect' ),
			'moderation'     => __( 'Moderation', 'pingrid-connect' ),
			'privacy'        => __( 'Privacy', 'pingrid-connect' ),
			'visualsearch'   => __( 'Visual Search', 'pingrid-connect' ),
			'media'          => __( 'Media', 'pingrid-connect' ),
			'monetization'   => __( 'Monetization', 'pingrid-connect' ),
			'ai'             => __( 'AI', 'pingrid-connect' ),
		];
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?page=pinpress-settings&tab=' . $tab_key ) ); ?>"
					   class="nav-tab <?php echo $tab_key === $active_tab ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php">
				<?php
				settings_fields( 'pinpress_settings_group' );
				// Pass active tab so sanitize_settings() only processes this tab's fields.
				echo '<input type="hidden" name="pinpress_settings[_active_tab]" value="' . esc_attr( $active_tab ) . '">';
				do_settings_sections( "pinpress-settings-{$active_tab}" );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	private function render_section_description( string $text ): void {
		echo '<p>' . esc_html( $text ) . '</p>';
	}

	private function render_number_field( string $field, int $min, int $max, string $description = '' ): void {
		$settings = $this->get_all();
		$value = $settings[$field] ?? self::DEFAULTS[$field];
		$name = self::OPTION_NAME . "[{$field}]";
		?>
		<input type="number"
			   name="<?php echo esc_attr( $name ); ?>"
			   value="<?php echo esc_attr( $value ); ?>"
			   min="<?php echo esc_attr( $min ); ?>"
			   max="<?php echo esc_attr( $max ); ?>"
			   class="small-text">
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif;
	}

	private function render_checkbox_field( string $field, string $label ): void {
		$settings = $this->get_all();
		$checked = $settings[$field] ?? self::DEFAULTS[$field];
		$name = self::OPTION_NAME . "[{$field}]";
		?>
		<label>
			<input type="checkbox"
				   name="<?php echo esc_attr( $name ); ?>"
				   value="1"
				   <?php checked( $checked, true ); ?>>
			<?php echo esc_html( $label ); ?>
		</label>
		<?php
	}

	private function render_password_field( string $field, string $description = '' ): void {
		$settings = $this->get_all();
		$value = $settings[$field] ?? self::DEFAULTS[$field] ?? '';
		$name = self::OPTION_NAME . "[{$field}]";
		?>
		<input type="password"
			   name="<?php echo esc_attr( $name ); ?>"
			   value="<?php echo esc_attr( $value ); ?>"
			   class="regular-text"
			   autocomplete="off">
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif;
	}

	private function render_credentials_json_field(): void {
		$settings = $this->get_all();
		$credentials = $settings['visual_search_credentials'] ?? [];
		$name = self::OPTION_NAME . '[visual_search_credentials_raw]';
		$is_configured = ! empty( $credentials['client_email'] ) && ! empty( $credentials['private_key'] );
		?>
		<?php if ( $is_configured ) : ?>
			<div style="display: flex; align-items: center; gap: 12px; margin-bottom: 8px;">
				<p class="description" style="color: green; margin: 0;">
					<strong>&#10003; <?php esc_html_e( 'Configured', 'pingrid-connect' ); ?></strong>
					&mdash; <?php echo esc_html( $credentials['client_email'] ); ?>
				</p>
				<label style="color: #b32d2e; cursor: pointer;">
					<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remove_visual_search_credentials]" value="1" style="margin-right: 4px;">
					<?php esc_html_e( 'Remove', 'pingrid-connect' ); ?>
				</label>
			</div>
		<?php endif; ?>
		<textarea
			name="<?php echo esc_attr( $name ); ?>"
			rows="4"
			class="large-text code"
			placeholder='<?php esc_attr_e( 'Paste your service account JSON key here...', 'pingrid-connect' ); ?>'
			autocomplete="off"
		></textarea>
		<p class="description">
			<?php if ( $is_configured ) : ?>
				<?php esc_html_e( 'Credentials are saved. Paste new JSON here only to replace them. Check "Remove" and save to delete them.', 'pingrid-connect' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'Paste the contents of your Google Cloud service account JSON key file. Go to Google Cloud Console > IAM & Admin > Service Accounts > Create a key (JSON format). The service account needs the Cloud Vision API enabled on its project.', 'pingrid-connect' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private function render_select_field( string $field, array $options ): void {
		$settings = $this->get_all();
		$value = $settings[$field] ?? self::DEFAULTS[$field];
		$name = self::OPTION_NAME . "[{$field}]";
		?>
		<select name="<?php echo esc_attr( $name ); ?>">
			<?php foreach ( $options as $key => $label ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $value, $key ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}
}

// Initialize settings
Pinpress_Settings::get_instance();

// pinpress_get_setting() is defined in inc/helper-functions.php for global availability.
