<?php
/**
 * Setup Wizard Page Template
 *
 * Full-page admin template for the Pingrid setup wizard.
 * Included by Pinpress_Setup_Wizard::render_page().
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! current_user_can( 'manage_options' ) ) {
	return;
}

$pinpress_env_checks    = Pinpress_Setup_Wizard::run_environment_checks();
$pinpress_has_dummy_data = ! empty( get_option( 'pinpress_dummy_data_batch_id' ) ) || get_option( 'pinpress_curated_demo_imported', false );

// The curated demo importer ships only in the paid build. When it is absent the
// Demo Content step and the Quick Setup shortcut are left out entirely, so the
// wizard never offers a control for a feature this build does not include.
$pinpress_demo_available = class_exists( 'Pinpress_Data_Importer' );
$pinpress_done_step      = $pinpress_demo_available ? 7 : 6;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php esc_html_e( 'Pingrid Setup Wizard', 'pingrid-connect' ); ?></title>
	<?php wp_head(); ?>
</head>
<body class="pinpress-wizard-body">

	<div class="pinpress-wizard-wrapper">

		<!-- Progress Bar -->
		<div class="pinpress-wizard-progress">
			<div class="pinpress-wizard-progress-steps">
				<?php
				$pinpress_step_labels = [
					1 => __( 'Welcome', 'pingrid-connect' ),
					2 => __( 'Environment', 'pingrid-connect' ),
					3 => __( 'Branding', 'pingrid-connect' ),
					4 => __( 'Settings', 'pingrid-connect' ),
					5 => __( 'Image Search', 'pingrid-connect' ),
				];
				if ( $pinpress_demo_available ) {
					$pinpress_step_labels[6] = __( 'Demo Content', 'pingrid-connect' );
				}
				$pinpress_step_labels[ $pinpress_done_step ] = __( 'Done', 'pingrid-connect' );
				foreach ( $pinpress_step_labels as $pinpress_num => $pinpress_label ) :
				?>
					<div class="pinpress-wizard-step-indicator<?php echo 1 === $pinpress_num ? ' active' : ''; ?>" data-step="<?php echo esc_attr( $pinpress_num ); ?>">
						<span class="step-number"><?php echo esc_html( $pinpress_num ); ?></span>
						<span class="step-label"><?php echo esc_html( $pinpress_label ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="pinpress-wizard-progress-bar">
				<div class="pinpress-wizard-progress-fill"></div>
			</div>
		</div>

		<!-- Wizard Card -->
		<div class="pinpress-wizard-card">

			<!-- Step 1: Welcome -->
			<div class="pinpress-wizard-step" data-step="1">
				<div class="step-icon">
					<span class="dashicons dashicons-admin-customizer"></span>
				</div>
				<h1><?php esc_html_e( 'Welcome to Pingrid', 'pingrid-connect' ); ?></h1>
				<p class="step-description">
					<?php
					if ( $pinpress_demo_available ) {
						esc_html_e( 'Thank you for choosing Pingrid! This wizard will help you configure your site in just a few steps. You can customize your branding, adjust key settings, and optionally import demo content to get started quickly.', 'pingrid-connect' );
					} else {
						esc_html_e( 'Thank you for choosing Pingrid! This wizard will help you configure your site in just a few steps. You can customize your branding and adjust key settings to get started.', 'pingrid-connect' );
					}
					?>
				</p>
				<div class="step-actions">
					<button type="button" class="button button-primary button-hero pinpress-wizard-btn" data-action="custom-setup">
						<?php echo $pinpress_demo_available ? esc_html__( 'Custom Setup', 'pingrid-connect' ) : esc_html__( 'Get Started', 'pingrid-connect' ); ?>
					</button>
					<?php if ( $pinpress_demo_available ) : ?>
						<button type="button" class="button button-secondary button-hero pinpress-wizard-btn" data-action="quick-setup">
							<?php esc_html_e( 'Quick Setup', 'pingrid-connect' ); ?>
						</button>
					<?php endif; ?>
				</div>
				<?php if ( $pinpress_demo_available ) : ?>
					<p class="step-hint">
						<?php esc_html_e( 'Quick Setup skips configuration and imports demo content right away.', 'pingrid-connect' ); ?>
					</p>
				<?php endif; ?>
			</div>

			<!-- Step 2: Environment Check -->
			<div class="pinpress-wizard-step" data-step="2" style="display:none;">
				<h2><?php esc_html_e( 'Environment Check', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Let\'s make sure your server meets the requirements for running Pingrid.', 'pingrid-connect' ); ?></p>

				<ul class="pinpress-env-checks">
					<?php foreach ( $pinpress_env_checks['checks'] as $pinpress_check ) : ?>
						<?php
						if ( 'pass' === $pinpress_check['status'] ) {
							$pinpress_status_class = 'passed';
							$pinpress_icon         = 'dashicons-yes-alt';
						} elseif ( 'fail' === $pinpress_check['status'] ) {
							$pinpress_status_class = 'failed';
							$pinpress_icon         = 'dashicons-dismiss';
						} else {
							$pinpress_status_class = 'warning';
							$pinpress_icon         = 'dashicons-warning';
						}
						?>
						<li class="env-check <?php echo esc_attr( $pinpress_status_class ); ?>">
							<span class="check-icon dashicons <?php echo esc_attr( $pinpress_icon ); ?>"></span>
							<span class="check-label"><?php echo esc_html( $pinpress_check['label'] ); ?></span>
							<span class="check-message"><?php echo esc_html( $pinpress_check['message'] ); ?></span>
							<?php if ( ! empty( $pinpress_check['fix_url'] ) ) : ?>
								<a href="<?php echo esc_url( $pinpress_check['fix_url'] ); ?>" class="button button-small">
									<?php esc_html_e( 'Fix', 'pingrid-connect' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( ! empty( $pinpress_check['can_create'] ) ) : ?>
								<button type="button" class="button button-small pinpress-wizard-btn" data-action="create-pages">
									<?php esc_html_e( 'Create Now', 'pingrid-connect' ); ?>
								</button>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>

				<div class="step-actions">
					<button type="button" class="button button-secondary pinpress-wizard-btn" data-action="prev">
						<?php esc_html_e( 'Back', 'pingrid-connect' ); ?>
					</button>
					<button type="button" class="button button-primary pinpress-wizard-btn" data-action="next">
						<?php esc_html_e( 'Continue', 'pingrid-connect' ); ?>
					</button>
				</div>
			</div>

			<!-- Step 3: Branding -->
			<div class="pinpress-wizard-step" data-step="3" style="display:none;">
				<h2><?php esc_html_e( 'Branding', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Customize the look and feel of your Pingrid site. You can always change these later in the settings.', 'pingrid-connect' ); ?></p>

				<div class="wizard-form">
					<!-- Site Logo -->
					<div class="form-field">
						<label><?php esc_html_e( 'Site Logo', 'pingrid-connect' ); ?></label>
						<div class="logo-upload-area">
							<div class="logo-preview" id="wizard-logo-preview">
								<span class="dashicons dashicons-format-image"></span>
							</div>
							<button type="button" class="button pinpress-wizard-btn" data-action="upload-logo">
								<?php esc_html_e( 'Upload Logo', 'pingrid-connect' ); ?>
							</button>
							<button type="button" class="button pinpress-wizard-btn" data-action="remove-logo" style="display:none;">
								<?php esc_html_e( 'Remove', 'pingrid-connect' ); ?>
							</button>
							<input type="hidden" id="wizard-logo-id" value="">
						</div>
					</div>

					<!-- Accent Color -->
					<div class="form-field">
						<label for="wizard-accent-color"><?php esc_html_e( 'Accent Color', 'pingrid-connect' ); ?></label>
						<div class="color-field">
							<input type="color" id="wizard-accent-color" value="#e60023">
							<span class="color-value" id="wizard-color-value">#e60023</span>
						</div>
					</div>

					<!-- Site Tagline -->
					<div class="form-field">
						<label for="wizard-tagline"><?php esc_html_e( 'Site Tagline', 'pingrid-connect' ); ?></label>
						<input type="text" id="wizard-tagline" class="regular-text" value="">
					</div>
				</div>

				<div class="step-actions">
					<button type="button" class="button button-secondary pinpress-wizard-btn" data-action="prev">
						<?php esc_html_e( 'Back', 'pingrid-connect' ); ?>
					</button>
					<button type="button" class="button button-primary pinpress-wizard-btn" data-action="save-branding">
						<?php esc_html_e( 'Save & Continue', 'pingrid-connect' ); ?>
					</button>
				</div>
				<p class="step-hint">
					<a href="#" class="pinpress-wizard-btn" data-action="skip-to-next">
						<?php esc_html_e( 'Skip this step', 'pingrid-connect' ); ?>
					</a>
				</p>
			</div>

			<!-- Step 4: Key Settings -->
			<div class="pinpress-wizard-step" data-step="4" style="display:none;">
				<h2><?php esc_html_e( 'Key Settings', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Configure the core settings for your Pingrid site. These can be adjusted anytime from the settings page.', 'pingrid-connect' ); ?></p>

				<div class="wizard-form">
					<!-- Pins Per Page -->
					<div class="form-field">
						<label for="wizard-pins-per-page"><?php esc_html_e( 'Pins Per Page', 'pingrid-connect' ); ?></label>
						<input type="number" id="wizard-pins-per-page" min="1" max="100" value="20">
					</div>

					<!-- Enable Comments -->
					<div class="form-field toggle-field">
						<label for="wizard-enable-comments">
							<input type="checkbox" id="wizard-enable-comments" checked>
							<?php esc_html_e( 'Enable Comments', 'pingrid-connect' ); ?>
						</label>
					</div>

					<!-- Enable Likes -->
					<div class="form-field toggle-field">
						<label for="wizard-enable-likes">
							<input type="checkbox" id="wizard-enable-likes" checked>
							<?php esc_html_e( 'Enable Likes', 'pingrid-connect' ); ?>
						</label>
					</div>

					<!-- Enable Saves -->
					<div class="form-field toggle-field">
						<label for="wizard-enable-saves">
							<input type="checkbox" id="wizard-enable-saves" checked>
							<?php esc_html_e( 'Enable Saves', 'pingrid-connect' ); ?>
						</label>
					</div>

					<!-- Enable Follows -->
					<div class="form-field toggle-field">
						<label for="wizard-enable-follows">
							<input type="checkbox" id="wizard-enable-follows" checked>
							<?php esc_html_e( 'Enable Follows', 'pingrid-connect' ); ?>
						</label>
					</div>

					<!-- Show Pin Titles -->
					<div class="form-field toggle-field">
						<label for="wizard-show-pin-titles">
							<input type="checkbox" id="wizard-show-pin-titles">
							<?php esc_html_e( 'Show Pin Titles', 'pingrid-connect' ); ?>
						</label>
					</div>

					<!-- Feed Type -->
					<div class="form-field">
						<label for="wizard-feed-type"><?php esc_html_e( 'Homepage Feed', 'pingrid-connect' ); ?></label>
						<select id="wizard-feed-type">
							<option value="hybrid"><?php esc_html_e( 'Hybrid (Personalized + Discovery)', 'pingrid-connect' ); ?></option>
							<option value="chronological"><?php esc_html_e( 'Chronological (Newest First)', 'pingrid-connect' ); ?></option>
							<option value="trending"><?php esc_html_e( 'Trending (Most Popular)', 'pingrid-connect' ); ?></option>
						</select>
					</div>

					<!-- Default Board Privacy -->
					<div class="form-field">
						<label for="wizard-board-privacy"><?php esc_html_e( 'Default Board Privacy', 'pingrid-connect' ); ?></label>
						<select id="wizard-board-privacy">
							<option value="public"><?php esc_html_e( 'Public', 'pingrid-connect' ); ?></option>
							<option value="private"><?php esc_html_e( 'Private', 'pingrid-connect' ); ?></option>
						</select>
					</div>

					<!-- Require Approval -->
					<div class="form-field toggle-field">
						<label for="wizard-require-approval">
							<input type="checkbox" id="wizard-require-approval">
							<?php esc_html_e( 'Require Approval for New Pins', 'pingrid-connect' ); ?>
						</label>
					</div>
				</div>

				<div class="step-actions">
					<button type="button" class="button button-secondary pinpress-wizard-btn" data-action="prev">
						<?php esc_html_e( 'Back', 'pingrid-connect' ); ?>
					</button>
					<button type="button" class="button button-primary pinpress-wizard-btn" data-action="save-settings">
						<?php esc_html_e( 'Save & Continue', 'pingrid-connect' ); ?>
					</button>
				</div>
				<p class="step-hint">
					<a href="#" class="pinpress-wizard-btn" data-action="skip-to-next">
						<?php esc_html_e( 'Skip this step', 'pingrid-connect' ); ?>
					</a>
				</p>
			</div>

			<!-- Step 5: Image Search -->
			<div class="pinpress-wizard-step" data-step="5" style="display:none;">
				<h2><?php esc_html_e( 'Image Search', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Pingrid includes Visual Search — users can upload an image to find similar pins. This feature uses the Google Cloud Vision API. Configure your credentials below, or skip to set it up later.', 'pingrid-connect' ); ?></p>

				<details class="wizard-instructions">
					<summary><?php esc_html_e( 'How to get Google Cloud Vision API credentials', 'pingrid-connect' ); ?></summary>
					<ol class="wizard-instructions-list">
						<li><?php /* translators: %s: URL of the Google Cloud console. */ printf( wp_kses( __( 'Go to the <a href="%s" target="_blank" rel="noopener">Google Cloud Console</a>', 'pingrid-connect' ), [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ] ), 'https://console.cloud.google.com/' ); ?></li>
						<li><?php esc_html_e( 'Create a new project or select an existing one', 'pingrid-connect' ); ?></li>
						<li><?php esc_html_e( 'Enable the Cloud Vision API: Go to APIs & Services → Library → search "Cloud Vision API" → click Enable', 'pingrid-connect' ); ?></li>
						<li><?php esc_html_e( 'Create a service account: Go to IAM & Admin → Service Accounts → click "Create Service Account" → give it a name → click Done', 'pingrid-connect' ); ?></li>
						<li><?php esc_html_e( 'Create a JSON key: Click the service account → Keys tab → Add Key → Create new key → choose JSON → Download', 'pingrid-connect' ); ?></li>
						<li><?php esc_html_e( 'Paste the contents of the downloaded JSON file below', 'pingrid-connect' ); ?></li>
					</ol>
				</details>

				<div class="wizard-form">
					<?php
					$pinpress_vs_settings     = get_option( 'pinpress_settings', [] );
					$pinpress_vs_credentials  = $pinpress_vs_settings['visual_search_credentials'] ?? [];
					$pinpress_vs_is_configured = ! empty( $pinpress_vs_credentials['client_email'] ) && ! empty( $pinpress_vs_credentials['private_key'] );
					?>

					<div id="wizard-vs-status" class="wizard-vs-status" <?php echo $pinpress_vs_is_configured ? '' : 'style="display:none;"'; ?>>
						<span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span>
						<span>
							<?php esc_html_e( 'Configured', 'pingrid-connect' ); ?>
							— <code id="wizard-vs-email"><?php echo esc_html( $pinpress_vs_credentials['client_email'] ?? '' ); ?></code>
						</span>
					</div>

					<div class="form-field toggle-field">
						<label for="wizard-enable-vs">
							<input type="checkbox" id="wizard-enable-vs" <?php checked( ! empty( $pinpress_vs_settings['enable_visual_search'] ) || ! $pinpress_vs_is_configured ); ?>>
							<?php esc_html_e( 'Enable Visual Search', 'pingrid-connect' ); ?>
						</label>
					</div>

					<div class="form-field">
						<label for="wizard-vs-credentials"><?php esc_html_e( 'Service Account Credentials (JSON)', 'pingrid-connect' ); ?></label>
						<textarea id="wizard-vs-credentials" rows="4" class="large-text code" placeholder="<?php esc_attr_e( 'Paste your service account JSON key here...', 'pingrid-connect' ); ?>" autocomplete="off"></textarea>
						<?php if ( $pinpress_vs_is_configured ) : ?>
							<p class="description"><?php esc_html_e( 'Credentials are already saved. Paste new JSON only to replace them.', 'pingrid-connect' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<div class="step-actions">
					<button type="button" class="button button-secondary pinpress-wizard-btn" data-action="prev">
						<?php esc_html_e( 'Back', 'pingrid-connect' ); ?>
					</button>
					<button type="button" class="button button-primary pinpress-wizard-btn" data-action="save-image-search">
						<?php esc_html_e( 'Save & Continue', 'pingrid-connect' ); ?>
					</button>
				</div>
				<p class="step-hint">
					<a href="#" class="pinpress-wizard-btn" data-action="skip-to-next">
						<?php esc_html_e( 'Skip — I\'ll configure this later', 'pingrid-connect' ); ?>
					</a>
				</p>
			</div>

			<!-- Step 6: Demo Content (paid-build importer only) -->
			<?php if ( $pinpress_demo_available ) : ?>
			<div class="pinpress-wizard-step" data-step="6" style="display:none;">
				<h2><?php esc_html_e( 'Demo Content', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Import demo content to see Pingrid in action. This will create:', 'pingrid-connect' ); ?></p>
				<ul class="demo-content-list">
					<li><?php esc_html_e( '10 demo users with profiles and avatars', 'pingrid-connect' ); ?></li>
					<li><?php esc_html_e( '10 topics (Home Decor, Web Design, Fashion, Food, Travel, Photography, DIY, Architecture, Fitness, Art)', 'pingrid-connect' ); ?></li>
					<li><?php esc_html_e( '23 boards organized by topic', 'pingrid-connect' ); ?></li>
					<li><?php esc_html_e( '201 pins with curated images and descriptions', 'pingrid-connect' ); ?></li>
					<li><?php esc_html_e( 'Likes, saves, comments, and follow relationships', 'pingrid-connect' ); ?></li>
				</ul>

				<?php if ( $pinpress_has_dummy_data ) : ?>
					<div class="notice notice-warning">
						<p>
							<strong><?php esc_html_e( 'Note:', 'pingrid-connect' ); ?></strong>
							<?php esc_html_e( 'Demo content has already been imported.', 'pingrid-connect' ); ?>
						</p>
					</div>
				<?php endif; ?>

				<div id="wizard-import-progress" style="display:none;">
					<div class="import-progress-bar">
						<div id="wizard-import-fill" class="import-progress-fill"></div>
					</div>
					<p id="wizard-import-status" class="import-status"></p>
				</div>

				<div class="step-actions">
					<button type="button" class="button button-secondary pinpress-wizard-btn" data-action="prev">
						<?php esc_html_e( 'Back', 'pingrid-connect' ); ?>
					</button>
					<?php if ( ! $pinpress_has_dummy_data ) : ?>
						<button type="button" class="button button-primary pinpress-wizard-btn" data-action="import-demo" id="wizard-import-btn">
							<?php esc_html_e( 'Import Demo Content', 'pingrid-connect' ); ?>
						</button>
					<?php endif; ?>
				</div>
				<p class="step-hint">
					<a href="#" class="pinpress-wizard-btn" data-action="skip-to-next">
						<?php esc_html_e( 'Skip — I\'ll add my own content', 'pingrid-connect' ); ?>
					</a>
				</p>
			</div>
			<?php endif; ?>

			<!-- Final step: Done -->
			<div class="pinpress-wizard-step" data-step="<?php echo esc_attr( $pinpress_done_step ); ?>" style="display:none;">
				<div class="success-icon">
					<span class="dashicons dashicons-yes-alt"></span>
				</div>
				<h2><?php esc_html_e( 'You\'re All Set!', 'pingrid-connect' ); ?></h2>
				<p class="step-description"><?php esc_html_e( 'Pingrid is configured and ready to go. Here are some next steps to get you started.', 'pingrid-connect' ); ?></p>
				<div class="done-links">
					<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="button button-primary button-hero">
						<?php esc_html_e( 'View Your Site', 'pingrid-connect' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'edit.php?page=pinpress-settings' ) ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Pingrid Settings', 'pingrid-connect' ); ?>
					</a>
					<a href="<?php echo esc_url( home_url( '/create-pin/' ) ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Create Your First Pin', 'pingrid-connect' ); ?>
					</a>
				</div>
			</div>

		</div><!-- .pinpress-wizard-card -->

	</div><!-- .pinpress-wizard-wrapper -->

	<?php wp_footer(); ?>
</body>
</html>
