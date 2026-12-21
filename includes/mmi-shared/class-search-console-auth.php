<?php
/**
 * Shared library copy (owner 2026-12-21: no plugin needs another to do its job). MMI SEO and MMI Google Services both
 * load this; connecting Search Console in either connects both. Edit only mmi-admin/lib/mmi-shared/, then run sync-to-plugins.sh.
 *
 * Google service-account sign-in shared by the Search Console code and the mmi-seo bridge.
 *
 * Search Console's service account key lives in this plugin's own settings
 * (`mmi_gsc_service_account_key`, encrypted at rest by MMI_Settings because the name ends in
 * `_service_account_key`). On a site that kept it in SEOPress's Instant Indexing option (a
 * plaintext copy in wp_options), migrate_legacy_gsc() copies it across once.
 *
 * Access tokens are kept for the request only, never stored.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_GS_Google_Auth {

	const GSC_KEY        = 'mmi_gsc_service_account_key';
	const GSC_EMAIL      = 'mmi_gsc_service_account_email';
	const LEGACY_OPTION  = 'seopress_instant_indexing_option_name';
	const LEGACY_FIELD   = 'seopress_instant_indexing_google_api_key';
	const SCOPE_GSC      = 'https://www.googleapis.com/auth/webmasters';
	const THROTTLE_KEY   = 'google_api';
	const THROTTLE       = [ 'min_gap_ms' => 200, 'backoff_ms' => 5000, 'max_backoff_ms' => 60000 ]; // Search Console allows 1,200 queries a minute
	const THROTTLE_GBP   = [ 'min_gap_ms' => 1000, 'backoff_ms' => 10000, 'max_backoff_ms' => 120000 ]; // Business Profile: a small per-minute quota, 0 until Google approves access
	const THROTTLE_GTM   = [ 'min_gap_ms' => 1000, 'backoff_ms' => 15000, 'max_backoff_ms' => 120000 ]; // Tag Manager: 25 queries per 100 s per user; our checks make 3–8 in a burst, a 429 backs off

	/** Wait for this API's turn before calling it (rate-limiting.md: every outbound call goes through the throttler). */
	public static function throttle( string $key = self::THROTTLE_KEY, array $opts = self::THROTTLE ): void {
		if ( class_exists( 'MMI_API_Throttler' ) ) {
			MMI_API_Throttler::throttle( $key, $opts );
		}
	}

	/** After the call: a 429 makes every later call to that API wait longer (Retry-After when Google sends it). */
	public static function throttle_settle( string $key, $res ): void {
		if ( class_exists( 'MMI_API_Throttler' ) && ! is_wp_error( $res ) && 429 === (int) wp_remote_retrieve_response_code( $res ) ) {
			MMI_API_Throttler::penalize( $key, (int) wp_remote_retrieve_header( $res, 'retry-after' ) );
		}
	}

	/** @var array<string,array{0:string,1:int}> access tokens for this request, by account and scope: [ token, expires at ] */
	private static $tokens = [];

	/**
	 * Search Console's service account: { client_email, private_key, … } or null when not set.
	 */
	public static function gsc_credentials() {
		self::migrate_legacy_gsc();
		$stored = (string) MMI_Settings::get( self::GSC_KEY, '' );
		$cred   = $stored !== '' ? json_decode( $stored, true ) : null;
		if ( ! is_array( $cred ) && strpos( $stored, 'PRIVATE KEY' ) !== false ) {
			// Settings' "Service Account JSON" upload keeps the private key alone and the address beside it.
			$cred = [ 'client_email' => (string) MMI_Settings::get( self::GSC_EMAIL, '' ), 'private_key' => $stored ];
		}
		return is_array( $cred ) && ! empty( $cred['client_email'] ) && ! empty( $cred['private_key'] ) ? $cred : null;
	}

	/** Whether a usable Search Console service account key (client email and private key) is saved. */
	public static function gsc_connected(): bool {
		return (bool) self::gsc_credentials();
	}

	/**
	 * Saves the Search Console service account from its key file's JSON (and the property, when given).
	 * Either plugin's screen calls this; both read the same encrypted settings.
	 *
	 * @return true|WP_Error
	 */
	public static function save_account( string $json, string $property = '' ) {
		$cred = json_decode( $json, true );
		foreach ( [ 'client_email', 'private_key' ] as $field ) {
			if ( ! is_array( $cred ) || empty( $cred[ $field ] ) ) {
				/* translators: %s: JSON field name */
				return new WP_Error( 'mmi_gsc_key', sprintf( __( 'That is not a Google service account key file: "%s" is missing.', 'mmi-shared' ), $field ) );
			}
		}
		if ( strpos( (string) $cred['private_key'], 'PRIVATE KEY' ) === false ) {
			return new WP_Error( 'mmi_gsc_key', __( 'That is not a Google service account key file: the private key is missing.', 'mmi-shared' ) );
		}
		MMI_Settings::set( self::GSC_KEY, wp_json_encode( $cred ) );
		MMI_Settings::set( self::GSC_EMAIL, (string) $cred['client_email'] );
		if ( ! empty( $cred['project_id'] ) ) {
			MMI_Settings::set( 'mmi_gsc_service_account_project', (string) $cred['project_id'] );
		}
		$property = trim( $property );
		if ( $property !== '' && $property !== '/' ) {
			MMI_Settings::set( 'mmi_gsc_site_url', $property );
		} else {
			MMI_Settings::delete( 'mmi_gsc_site_url' );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			MMI_Audit_Log::record( 'mmi-google-services', 'credentials.update', [ 'details' => [ 'keys' => [ self::GSC_KEY, self::GSC_EMAIL ] ] ] );
		}
		return true;
	}

	/** Changes the Search Console property alone (blank goes back to this site's domain property). */
	public static function save_property( string $property ): void {
		$property = trim( $property );
		if ( $property !== '' && $property !== '/' && $property !== self::gsc_site() ) {
			MMI_Settings::set( 'mmi_gsc_site_url', $property );
		} elseif ( $property === '' || $property === '/' ) {
			MMI_Settings::delete( 'mmi_gsc_site_url' );
		}
	}

	/** Deletes the saved service account. Per-service keys for Analytics, Merchant Center and Business Profile are left alone. */
	public static function disconnect(): void {
		foreach ( [ self::GSC_KEY, self::GSC_EMAIL, 'mmi_gsc_service_account_project' ] as $key ) {
			MMI_Settings::delete( $key );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			MMI_Audit_Log::record( 'mmi-google-services', 'credentials.delete', [ 'details' => [ 'keys' => [ self::GSC_KEY, self::GSC_EMAIL ] ] ] );
		}
	}

	/**
	 * Whether the service account can read this site's Search Console property.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function check(): array {
		$site = self::gsc_site();
		[ $code, $body ] = self::gsc_request( 'GET', 'https://www.googleapis.com/webmasters/v3/sites' );
		if ( $code !== 200 ) {
			return [ 'ok' => false, 'message' => (string) ( $body['error']['message'] ?? 'HTTP ' . $code ) ];
		}
		foreach ( (array) ( $body['siteEntry'] ?? [] ) as $entry ) {
			if ( ( $entry['siteUrl'] ?? '' ) === $site && ( $entry['permissionLevel'] ?? '' ) !== 'siteUnverifiedUser' ) {
				/* translators: 1: property, 2: permission level */
				return [ 'ok' => true, 'message' => sprintf( __( 'Connected to %1$s (%2$s).', 'mmi-shared' ), $site, (string) $entry['permissionLevel'] ) ];
			}
		}
		/* translators: %s: Search Console property */
		return [ 'ok' => false, 'message' => sprintf( __( 'The service account has no access to %s. Add its email address as a user in Search Console → Settings → Users and permissions.', 'mmi-shared' ), $site ) ];
	}

	/**
	 * Copy the key SEOPress kept for Instant Indexing into this plugin's encrypted settings, once,
	 * when this plugin has none. SEOPress's copy is left for the owner to delete (it belongs to SEOPress).
	 */
	public static function migrate_legacy_gsc(): bool {
		static $checked = false;
		if ( $checked ) {
			return false;
		}
		$checked = true;
		if ( (string) MMI_Settings::get( self::GSC_KEY, '' ) !== '' ) {
			return false;
		}
		$opt  = get_option( self::LEGACY_OPTION );
		$json = is_array( $opt ) ? (string) ( $opt[ self::LEGACY_FIELD ] ?? '' ) : '';
		$cred = $json !== '' ? json_decode( $json, true ) : null;
		if ( ! is_array( $cred ) || empty( $cred['client_email'] ) || empty( $cred['private_key'] ) ) {
			return false;
		}
		MMI_Settings::set( self::GSC_KEY, wp_json_encode( $cred ) );
		MMI_Settings::set( self::GSC_EMAIL, (string) $cred['client_email'] );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			MMI_Audit_Log::record( 'mmi-google-services', 'credentials.update', [ 'details' => [ 'keys' => [ self::GSC_KEY, self::GSC_EMAIL ], 'source' => 'SEOPress Instant Indexing option' ] ] );
		}
		MMI_Logger::info( 'Search Console service account copied from SEOPress into Google Services settings', [], 'integrations', 'MMI_GS_Google_Auth' );
		return true;
	}

	/**
	 * An access token for a service account and scope, or a WP_Error.
	 *
	 * @param array  $cred  { client_email, private_key }
	 * @param string $scope OAuth scope
	 * @return string|WP_Error
	 */
	public static function token( array $cred, string $scope = self::SCOPE_GSC ) {
		$key = md5( ( $cred['client_email'] ?? '' ) . '|' . $scope );
		// A long background run (WP-CLI, a busy worker) can outlive the hour a token lasts: mint a new one near its end
		if ( isset( self::$tokens[ $key ] ) && self::$tokens[ $key ][1] > time() + MINUTE_IN_SECONDS ) {
			return self::$tokens[ $key ][0];
		}
		$b64 = static function ( $s ) {
			return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // base64url, as JWT requires
		};
		$now    = time();
		$header = $b64( wp_json_encode( [ 'alg' => 'RS256', 'typ' => 'JWT' ] ) );
		$claim  = $b64( wp_json_encode( [ 'iss' => $cred['client_email'], 'scope' => $scope, 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600 ] ) );
		if ( ! openssl_sign( $header . '.' . $claim, $sig, (string) $cred['private_key'], 'SHA256' ) ) {
			return new WP_Error( 'mmi_gs_sign', 'The service account key could not sign a request.' );
		}
		if ( class_exists( 'MMI_API_Throttler' ) ) {
			MMI_API_Throttler::throttle( self::THROTTLE_KEY, self::THROTTLE );
		}
		$res = wp_remote_post( 'https://oauth2.googleapis.com/token', [
			'timeout' => 20,
			'body'    => [ 'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $header . '.' . $claim . '.' . $b64( $sig ) ],
		] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'mmi_gs_token', 'Google refused the service account: ' . (string) ( $body['error_description'] ?? $body['error'] ?? wp_remote_retrieve_response_code( $res ) ) );
		}
		self::$tokens[ $key ] = [ (string) $body['access_token'], $now + (int) ( $body['expires_in'] ?? 3600 ) ];
		return self::$tokens[ $key ][0];
	}

	/**
	 * A Search Console API call: [ HTTP code, decoded body ]. Code 0 with an `error` body when it
	 * could not be sent (not connected, sign-in refused, network).
	 *
	 * @param string     $method GET|POST|PUT
	 * @param string     $url    Full API URL
	 * @param array|null $json    Request body
	 * @param int        $timeout Seconds
	 */
	public static function gsc_request( string $method, string $url, $json = null, int $timeout = 30 ): array {
		$cred = self::gsc_credentials();
		if ( ! $cred ) {
			return [ 0, [ 'error' => [ 'message' => 'Search Console is not connected in Google Services.' ] ] ];
		}
		$token = self::token( $cred );
		if ( is_wp_error( $token ) ) {
			return [ 0, [ 'error' => [ 'message' => $token->get_error_message() ] ] ];
		}
		if ( class_exists( 'MMI_API_Throttler' ) ) {
			MMI_API_Throttler::throttle( self::THROTTLE_KEY, self::THROTTLE );
		}
		$args = [ 'method' => $method, 'timeout' => $timeout, 'headers' => [ 'Authorization' => 'Bearer ' . $token ] ];
		if ( $json !== null ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $json );
		} elseif ( $method !== 'GET' ) {
			$args['headers']['Content-Length'] = '0';
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return [ 0, [ 'error' => [ 'message' => $res->get_error_message() ] ] ];
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code === 429 && class_exists( 'MMI_API_Throttler' ) && method_exists( 'MMI_API_Throttler', 'penalize' ) ) {
			MMI_API_Throttler::penalize( self::THROTTLE_KEY, (int) wp_remote_retrieve_header( $res, 'retry-after' ) );
		}
		return [ $code, (array) json_decode( wp_remote_retrieve_body( $res ), true ) ];
	}

	/** Settings prefixes of keys uploaded for one service only ({prefix}_email, {prefix}_key). */
	const SERVICE_SLOTS = [
		'ga4' => 'mmi_google_ga4_service_account',
		'gmc' => 'mmi_gmc_service_account',
		'gbp' => 'mmi_gbp_service_account',
	];

	/**
	 * The service account a Google service signs in with: a key uploaded for that service alone,
	 * else the site's account (Settings → Search Console). One account can hold every role.
	 *
	 * @param string $service ga4|gmc|gbp|gsc
	 * @return array|null { client_email, private_key }
	 */
	public static function account( string $service ) {
		$prefix = self::SERVICE_SLOTS[ $service ] ?? '';
		if ( $prefix !== '' ) {
			$email = (string) MMI_Settings::get( $prefix . '_email', '' );
			$key   = (string) MMI_Settings::get( $prefix . '_key', '' );
			if ( $email !== '' && strpos( $key, 'PRIVATE KEY' ) !== false ) {
				return [ 'client_email' => $email, 'private_key' => $key ];
			}
		}
		return self::gsc_credentials();
	}

	/** An access token for a service's account, or a WP_Error. */
	public static function service_token( string $service, string $scope ) {
		$cred = self::account( $service );
		return $cred ? self::token( $cred, $scope ) : new WP_Error( 'mmi_gs_not_connected', 'No Google service account is set up in Google Services settings.' );
	}

	/** The Search Console property: the saved one, or this site's domain property. */
	public static function gsc_site(): string {
		$saved = trim( (string) MMI_Settings::get( 'mmi_gsc_site_url', '' ) );
		return $saved !== '' ? $saved : 'sc-domain:' . preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/** The sitemap Search Console should read: mmi-seo's when it serves one, else WordPress's own. */
	public static function sitemap_url(): string {
		return (string) apply_filters( 'mmi_seo_sitemap_url', home_url( '/wp-sitemap.xml' ) );
	}
	/* ── Scheduling: Action Scheduler when present, WP-Cron otherwise ──── */

	/** True when the hook is already queued, in either scheduler. */
	public static function job_queued( string $hook, string $group ): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return (bool) as_next_scheduled_action( $hook, [], $group );
		}
		return (bool) wp_next_scheduled( $hook );
	}

	/** Queues one run. Without Action Scheduler (no WooCommerce) it uses WP-Cron. */
	public static function job_single( int $when, string $hook, string $group ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, $hook, [], $group );
		} else {
			wp_schedule_single_event( $when, $hook );
		}
	}

	/** Queues a repeating job. WP-Cron gets a schedule named for the interval. */
	public static function job_recurring( int $first, int $every, string $hook, string $group ): void {
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( $first, $every, $hook, [], $group );
			return;
		}
		self::register_cron_intervals();
		$name = 'mmi_gsc_' . $every;
		wp_schedule_event( $first, $name, $hook );
	}

	/** Registers the WP-Cron interval names on every request so queued jobs keep repeating. */
	public static function register_cron_intervals(): void {
		add_filter( 'cron_schedules', static function ( $schedules ) {
			foreach ( [ 600, DAY_IN_SECONDS ] as $every ) {
				$schedules[ 'mmi_gsc_' . $every ] = [ 'interval' => $every, 'display' => 'mmi_gsc_' . $every ];
			}
			return $schedules;
		} );
	}
}
