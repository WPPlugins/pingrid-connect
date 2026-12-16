<?php
/**
 * Pingrid Settings API
 *
 * Provides a centralized API for managing Pinpress settings across plugins.
 *
 * @package Pingrid_Core
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Settings API Class
 *
 * Provides standardized methods for:
 * - Registering settings sections and fields
 * - Getting and updating settings with validation
 * - Rendering settings UI
 * - Sanitizing and validating setting values
 *
 * @since 1.0.0
 */
class Pinpress_Settings_API {

	/**
	 * Settings storage key
	 *
	 * @var string
	 */
	private static $option_name = 'pinpress_settings';

	/**
	 * Registered sections
	 *
	 * @var array
	 */
	private static $sections = array();

	/**
	 * Registered fields
	 *
	 * @var array
	 */
	private static $fields = array();

	/**
	 * Initialize the settings API
	 *
	 * @since 1.0.0
	 */
	public static function init() {
		// Settings are stored per-section for flexibility
	}

	/**
	 * Register a settings section
	 *
	 * @param string $section_id Unique section identifier
	 * @param array  $args Section arguments
	 *   - title: Section title
	 *   - description: Section description
	 *   - page: Settings page (optional)
	 * @return bool True if registered
	 *
	 * @since 1.0.0
	 */
	public static function register_section( $section_id, $args = array() ) {
		$defaults = array(
			'title'       => '',
			'description' => '',
			'page'        => 'pinpress',
		);

		$args = wp_parse_args( $args, $defaults );

		if ( empty( $args['title'] ) ) {
			return false;
		}

		self::$sections[ $section_id ] = $args;

		/**
		 * Hook: pinpress_settings_section_registered
		 * Fires when a settings section is registered
		 *
		 * @since 1.0.0
		 * @param string $section_id The section ID
		 * @param array $args Section arguments
		 */
		do_action( 'pinpress_settings_section_registered', $section_id, $args );

		return true;
	}

	/**
	 * Register a settings field
	 *
	 * @param string $section_id Section ID
	 * @param string $field_id Field identifier
	 * @param array  $args Field arguments
	 *   - title: Field label/title
	 *   - type: Field type (text, textarea, select, checkbox, radio, etc.)
	 *   - description: Field description
	 *   - default: Default value
	 *   - options: Array of options for select/radio/checkbox
	 *   - sanitize_callback: Sanitization function
	 *   - validate_callback: Validation function
	 * @return bool True if registered
	 *
	 * @since 1.0.0
	 */
	public static function register_field( $section_id, $field_id, $args = array() ) {
		if ( ! isset( self::$sections[ $section_id ] ) ) {
			return false;
		}

		$defaults = array(
			'title'              => '',
			'type'               => 'text',
			'description'        => '',
			'default'            => '',
			'options'            => array(),
			'sanitize_callback'  => 'sanitize_text_field',
			'validate_callback'  => null,
		);

		$args = wp_parse_args( $args, $defaults );

		if ( empty( $args['title'] ) ) {
			return false;
		}

		if ( ! isset( self::$fields[ $section_id ] ) ) {
			self::$fields[ $section_id ] = array();
		}

		self::$fields[ $section_id ][ $field_id ] = $args;

		/**
		 * Hook: pinpress_settings_field_registered
		 * Fires when a settings field is registered
		 *
		 * @since 1.0.0
		 * @param string $section_id The section ID
		 * @param string $field_id The field ID
		 * @param array $args Field arguments
		 */
		do_action( 'pinpress_settings_field_registered', $section_id, $field_id, $args );

		return true;
	}

	/**
	 * Get a setting value
	 *
	 * @param string $section_id Section ID
	 * @param string $field_id Field ID
	 * @param mixed  $default Default value if not found
	 * @return mixed The setting value
	 *
	 * @since 1.0.0
	 */
	public static function get_option( $section_id, $field_id = null, $default = null ) {
		$option_key = "pinpress_settings_{$section_id}";
		$values     = get_option( $option_key, array() );

		if ( null === $field_id ) {
			return $values;
		}

		if ( isset( $values[ $field_id ] ) ) {
			return $values[ $field_id ];
		}

		// Check for registered field default
		if ( isset( self::$fields[ $section_id ][ $field_id ] ) ) {
			return self::$fields[ $section_id ][ $field_id ]['default'];
		}

		return $default;
	}

	/**
	 * Update a setting value
	 *
	 * @param string $section_id Section ID
	 * @param string $field_id Field ID
	 * @param mixed  $value The value to update
	 * @return bool True if updated
	 *
	 * @since 1.0.0
	 */
	public static function update_option( $section_id, $field_id, $value ) {
		if ( ! isset( self::$fields[ $section_id ][ $field_id ] ) ) {
			return false;
		}

		$field_config = self::$fields[ $section_id ][ $field_id ];
		$option_key   = "pinpress_settings_{$section_id}";
		$values       = get_option( $option_key, array() );

		// Sanitize value
		if ( isset( $field_config['sanitize_callback'] ) && is_callable( $field_config['sanitize_callback'] ) ) {
			$value = call_user_func( $field_config['sanitize_callback'], $value );
		}

		// Validate value
		if ( isset( $field_config['validate_callback'] ) && is_callable( $field_config['validate_callback'] ) ) {
			$is_valid = call_user_func( $field_config['validate_callback'], $value );
			if ( ! $is_valid ) {
				return false;
			}
		}

		$values[ $field_id ] = $value;

		$result = update_option( $option_key, $values );

		/**
		 * Hook: pinpress_settings_field_updated
		 * Fires when a settings field is updated
		 *
		 * @since 1.0.0
		 * @param string $section_id The section ID
		 * @param string $field_id The field ID
		 * @param mixed $value The new value
		 */
		do_action( 'pinpress_settings_field_updated', $section_id, $field_id, $value );

		return $result;
	}

	/**
	 * Update multiple settings at once
	 *
	 * @param string $section_id Section ID
	 * @param array  $data Field/value pairs to update
	 * @return bool True if updated
	 *
	 * @since 1.0.0
	 */
	public static function update_section( $section_id, $data = array() ) {
		$option_key = "pinpress_settings_{$section_id}";
		$values     = get_option( $option_key, array() );

		foreach ( $data as $field_id => $value ) {
			if ( ! isset( self::$fields[ $section_id ][ $field_id ] ) ) {
				continue;
			}

			$field_config = self::$fields[ $section_id ][ $field_id ];

			// Sanitize
			if ( isset( $field_config['sanitize_callback'] ) && is_callable( $field_config['sanitize_callback'] ) ) {
				$value = call_user_func( $field_config['sanitize_callback'], $value );
			}

			// Validate
			if ( isset( $field_config['validate_callback'] ) && is_callable( $field_config['validate_callback'] ) ) {
				$is_valid = call_user_func( $field_config['validate_callback'], $value );
				if ( ! $is_valid ) {
					continue;
				}
			}

			$values[ $field_id ] = $value;
		}

		return update_option( $option_key, $values );
	}

	/**
	 * Get all registered sections
	 *
	 * @return array Registered sections
	 *
	 * @since 1.0.0
	 */
	public static function get_sections() {
		return self::$sections;
	}

	/**
	 * Get all fields for a section
	 *
	 * @param string $section_id Section ID
	 * @return array Fields for the section
	 *
	 * @since 1.0.0
	 */
	public static function get_section_fields( $section_id ) {
		return isset( self::$fields[ $section_id ] ) ? self::$fields[ $section_id ] : array();
	}

	/**
	 * Render a settings field input
	 *
	 * @param string $section_id Section ID
	 * @param string $field_id Field ID
	 * @param array  $args Optional additional arguments
	 * @return string HTML for the field
	 *
	 * @since 1.0.0
	 */
	public static function render_field( $section_id, $field_id, $args = array() ) {
		if ( ! isset( self::$fields[ $section_id ][ $field_id ] ) ) {
			return '';
		}

		$field_config = self::$fields[ $section_id ][ $field_id ];
		$value        = self::get_option( $section_id, $field_id );
		$type         = $field_config['type'];
		$id           = "pinpress_{$section_id}_{$field_id}";
		$name         = "pinpress_settings[{$section_id}][{$field_id}]";

		$html = '';

		switch ( $type ) {
			case 'text':
			case 'email':
			case 'url':
			case 'number':
				$html .= sprintf(
					'<input type="%s" id="%s" name="%s" value="%s" class="regular-text" />',
					esc_attr( $type ),
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value )
				);
				break;

			case 'textarea':
				$html .= sprintf(
					'<textarea id="%s" name="%s" rows="5" class="large-text">%s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_textarea( $value )
				);
				break;

			case 'select':
				$html .= sprintf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $name ) );
				foreach ( $field_config['options'] as $option_value => $option_label ) {
					$selected = selected( $value, $option_value, false );
					$html    .= sprintf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $option_value ),
						$selected,
						esc_html( $option_label )
					);
				}
				$html .= '</select>';
				break;

			case 'checkbox':
				$checked = checked( $value, 1, false );
				$html   .= sprintf(
					'<input type="checkbox" id="%s" name="%s" value="1" %s />',
					esc_attr( $id ),
					esc_attr( $name ),
					$checked
				);
				break;

			case 'radio':
				foreach ( $field_config['options'] as $option_value => $option_label ) {
					$checked = checked( $value, $option_value, false );
					$html   .= sprintf(
						'<label><input type="radio" name="%s" value="%s" %s /> %s</label><br />',
						esc_attr( $name ),
						esc_attr( $option_value ),
						$checked,
						esc_html( $option_label )
					);
				}
				break;
		}

		if ( ! empty( $field_config['description'] ) ) {
			$html .= sprintf(
				'<p class="description">%s</p>',
				esc_html( $field_config['description'] )
			);
		}

		return $html;
	}

	/**
	 * Reset all settings in a section to defaults
	 *
	 * @param string $section_id Section ID
	 * @return bool True if reset
	 *
	 * @since 1.0.0
	 */
	public static function reset_section( $section_id ) {
		$option_key = "pinpress_settings_{$section_id}";
		return delete_option( $option_key );
	}
}

// Initialize settings API
Pinpress_Settings_API::init();
