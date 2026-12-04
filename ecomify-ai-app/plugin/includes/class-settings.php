<?php
/**
 * Settings page (wp-admin → Settings → Ecomify AI App). Secrets are stored
 * encrypted with a key derived from this site's WordPress salts and are never
 * printed back into the page.
 */

defined( 'ABSPATH' ) || exit;

class Ecomify_App_Settings {

	const OPTION = 'ecomify_app_settings';

	/** key => [label, secret?, help] */
	const FIELDS = array(
		'app_url'                   => array( 'App URL', false, 'Where the app is served. Default: this site + /app. Use https://app.teamecomify.com once the subdomain exists.' ),
		'anthropic_api_key'         => array( 'Anthropic API key', true, 'From console.anthropic.com → API keys. Powers the AI assistant.' ),
		'claude_model'              => array( 'Claude model', false, 'Default: claude-opus-5-5' ),
		'daily_ai_limit'            => array( 'Free AI messages per user per day', false, 'Default: 30' ),
		'sp_app_id'                 => array( 'SP-API application ID', false, 'amzn1.sp.solution.… from Seller Central → Develop Apps' ),
		'sp_client_id'              => array( 'SP-API LWA client ID', false, 'amzn1.application-oa2-client.…' ),
		'sp_client_secret'          => array( 'SP-API LWA client secret', true, '' ),
		'sp_draft_app'              => array( 'SP-API app is still in Draft (adds version=beta)', false, 'Type 1 while the app is not published yet' ),
		'sp_platform_refresh_token' => array( 'Team Ecomify\'s own SP-API refresh token', true, 'Used for public ASIN lookups (catalog, fees) by visitors who have not connected.' ),
		'sp_platform_region'        => array( 'Platform region (na / eu / fe)', false, 'Default: na' ),
		'ads_client_id'             => array( 'Amazon Ads LWA client ID', false, 'Security profile client ID approved for the Ads API' ),
		'ads_client_secret'         => array( 'Amazon Ads LWA client secret', true, '' ),
		'keepa_api_key'             => array( 'Keepa API key (optional)', true, 'Paid key from keepa.com/#!api — price & BSR history.' ),
	);

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_ecomify_app_save', array( __CLASS__, 'save' ) );
	}

	/* ---------------- Read ---------------- */

	public static function get( string $key ): string {
		static $cache = null;
		if ( null === $cache ) {
			$cache = (array) get_option( self::OPTION, array() );
		}
		$val = (string) ( $cache[ $key ] ?? '' );
		if ( '' !== $val && ( self::FIELDS[ $key ][1] ?? false ) ) {
			$val = self::decrypt( $val );
		}
		if ( '' === $val ) {
			$defaults = array( 'claude_model' => 'claude-opus-5-5', 'daily_ai_limit' => '30', 'sp_platform_region' => 'na' );
			$val      = $defaults[ $key ] ?? '';
		}
		return $val;
	}

	public static function app_url(): string {
		return self::get( 'app_url' ) ?: home_url( '/app' );
	}

	/* ---------------- Crypto ---------------- */

	private static function key(): string {
		return hash( 'sha256', 'ecomify-app|' . wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
	}

	public static function encrypt( string $plain ): string {
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return 'v1:' . base64_encode( $iv . $tag . $ct );
	}

	public static function decrypt( string $blob ): string {
		if ( 0 !== strpos( $blob, 'v1:' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $blob, 3 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $out ? '' : $out;
	}

	/* ---------------- Admin page ---------------- */

	public static function menu(): void {
		add_options_page( 'Ecomify AI App', 'Ecomify AI App', 'manage_options', 'ecomify-ai-app', array( __CLASS__, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stored = (array) get_option( self::OPTION, array() );
		echo '<div class="wrap"><h1>Ecomify AI App</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success"><p>Saved.</p></div>';
		}
		echo '<p>Secret fields are stored encrypted and are never shown again. Leave a secret blank to keep the saved value; type <code>-</code> to clear it.</p>';
		echo '<p>OAuth redirect URIs to register with Amazon:<br><code>' . esc_html( self::app_url() ) . '/api/amazon/sp/callback</code> (SP-API login/redirect URI)<br><code>' . esc_html( self::app_url() ) . '/api/amazon/ads/callback</code> (Ads API allowed return URL)</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ecomify_app_save' );
		echo '<input type="hidden" name="action" value="ecomify_app_save"><table class="form-table">';
		foreach ( self::FIELDS as $key => list( $label, $secret, $help ) ) {
			$has = ! empty( $stored[ $key ] );
			echo '<tr><th><label for="f_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( $secret ) {
				echo '<input type="password" autocomplete="new-password" class="regular-text" id="f_' . esc_attr( $key ) . '" name="f[' . esc_attr( $key ) . ']" placeholder="' . ( $has ? '•••••••• saved' : 'not set' ) . '">';
			} else {
				echo '<input type="text" class="regular-text" id="f_' . esc_attr( $key ) . '" name="f[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) ( $stored[ $key ] ?? '' ) ) . '">';
			}
			if ( $help ) {
				echo '<p class="description">' . esc_html( $help ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
		submit_button();
		echo '</form></div>';
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'ecomify_app_save' );
		$stored = (array) get_option( self::OPTION, array() );
		$in     = isset( $_POST['f'] ) && is_array( $_POST['f'] ) ? wp_unslash( $_POST['f'] ) : array();
		foreach ( self::FIELDS as $key => list( , $secret ) ) {
			$val = trim( (string) ( $in[ $key ] ?? '' ) );
			if ( $secret ) {
				if ( '-' === $val ) {
					unset( $stored[ $key ] );
				} elseif ( '' !== $val ) {
					$stored[ $key ] = self::encrypt( $val );
				}
			} else {
				$stored[ $key ] = sanitize_text_field( $val );
			}
		}
		update_option( self::OPTION, $stored, false );
		wp_safe_redirect( admin_url( 'options-general.php?page=ecomify-ai-app&saved=1' ) );
		exit;
	}
}
