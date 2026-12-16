<?php
/**
 * Email verification page template.
 *
 * Opened with a DOCTYPE, so a direct request used to render the markup and
 * then fatal on the first translation call. It is a template, not a page.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php esc_html_e( 'Verify Your Email - Pingrid', 'pingrid-connect' ); ?></title>
	<style>
		body {
			font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', sans-serif;
			background-color: #f5f5f5;
			color: #333;
			line-height: 1.6;
		}
		.email-container {
			max-width: 600px;
			margin: 0 auto;
			background-color: #ffffff;
			border-radius: 12px;
			overflow: hidden;
			box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
		}
		.email-header {
			background: linear-gradient(135deg, #e60023 0%, #d00020 100%);
			padding: 40px 20px;
			text-align: center;
			color: white;
		}
		.logo {
			width: 48px;
			height: 48px;
			background-color: rgba(255, 255, 255, 0.2);
			border-radius: 50%;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			font-size: 28px;
			font-weight: bold;
			margin-bottom: 16px;
		}
		.email-header h1 {
			margin: 0;
			font-size: 28px;
			font-weight: 700;
		}
		.email-header p {
			margin: 8px 0 0;
			font-size: 14px;
			opacity: 0.9;
		}
		.email-body {
			padding: 40px 30px;
		}
		.email-body h2 {
			color: #222;
			font-size: 20px;
			font-weight: 600;
			margin: 0 0 16px;
		}
		.email-body p {
			color: #666;
			margin: 0 0 16px;
			font-size: 14px;
		}
		.cta-button {
			display: inline-block;
			background-color: #e60023;
			color: white;
			text-decoration: none;
			padding: 14px 32px;
			border-radius: 24px;
			font-weight: 600;
			font-size: 14px;
			margin: 24px 0;
			transition: background-color 0.3s ease;
		}
		.cta-button:hover {
			background-color: #d00020;
		}
		.fallback-link {
			color: #e60023;
			text-decoration: none;
			word-break: break-all;
			font-size: 12px;
		}
		.divider {
			border-top: 1px solid #eee;
			margin: 32px 0;
		}
		.notice-box {
			background-color: #f0f4f9;
			border-left: 4px solid #0066cc;
			padding: 12px 16px;
			margin: 24px 0;
			font-size: 13px;
			color: #003366;
		}
		.email-footer {
			background-color: #f9f9f9;
			padding: 24px 30px;
			border-top: 1px solid #eee;
			font-size: 12px;
			color: #999;
			text-align: center;
		}
		.email-footer a {
			color: #e60023;
			text-decoration: none;
		}
		.email-footer p {
			margin: 8px 0;
		}
	</style>
</head>
<body>
	<div class="email-container">
		<!-- Header -->
		<div class="email-header">
			<?php
			$pinpress_logo_id  = get_theme_mod( 'custom_logo' );
			$pinpress_logo_url = $pinpress_logo_id ? wp_get_attachment_image_url( $pinpress_logo_id, 'full' ) : '';
			?>
			<?php if ( $pinpress_logo_url ) : ?>
				<img src="<?php echo esc_url( $pinpress_logo_url ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" width="48" height="48" style="width:48px;height:48px;object-fit:contain;border-radius:50%;margin-bottom:16px;display:inline-block;">
			<?php else : ?>
				<div class="logo">P</div>
			<?php endif; ?>
			<h1><?php esc_html_e( 'Verify Your Email', 'pingrid-connect' ); ?></h1>
			<p><?php esc_html_e( 'Complete your registration with Pingrid', 'pingrid-connect' ); ?></p>
		</div>

		<!-- Body -->
		<div class="email-body">
			<h2><?php esc_html_e( 'Welcome to Pingrid!', 'pingrid-connect' ); ?></h2>

			<p><?php esc_html_e( 'Thank you for creating an account. To get started, please verify your email address by clicking the button below.', 'pingrid-connect' ); ?></p>

			<div style="text-align: center;">
				<a href="{verification_url}" class="cta-button">
					<?php esc_html_e( 'Verify Email Address', 'pingrid-connect' ); ?>
				</a>
			</div>

			<p style="color: #999; font-size: 12px; margin-top: 16px;">
				<?php esc_html_e( 'Or copy and paste this link in your browser:', 'pingrid-connect' ); ?>
			</p>
			<p style="word-break: break-all; font-size: 12px;">
				<a href="{verification_url}" class="fallback-link">{verification_url}</a>
			</p>

			<!-- Info Box -->
			<div class="notice-box">
				<strong><?php esc_html_e( 'Link Expiration:', 'pingrid-connect' ); ?></strong> <?php esc_html_e( 'This verification link will expire in 24 hours. If you don\'t verify within this time, you\'ll need to request a new link.', 'pingrid-connect' ); ?>
			</div>

			<!-- Divider -->
			<div class="divider"></div>

			<p><?php esc_html_e( 'If you didn\'t create this account, you can ignore this email.', 'pingrid-connect' ); ?></p>

			<p><?php esc_html_e( 'Need help? Check out our support page or contact our team.', 'pingrid-connect' ); ?></p>
		</div>

		<!-- Footer -->
		<div class="email-footer">
			<p><?php bloginfo( 'name' ); ?> — <?php esc_html_e( 'Share your ideas', 'pingrid-connect' ); ?></p>
			<p>
				<a href="{home_url}"><?php esc_html_e( 'Visit our website', 'pingrid-connect' ); ?></a>
			</p>
			<p style="margin-top: 16px; color: #ccc;">
				&copy; <?php echo esc_html( current_time( 'Y' ) ); ?> <?php bloginfo( 'name' ); ?>. <?php esc_html_e( 'All rights reserved.', 'pingrid-connect' ); ?>
			</p>
		</div>
	</div>
</body>
</html>
