<?php
/**
 * Search Console for MMI SEO and MMI Google Services (shared library, 2026-12-21): the outcomes both plugins share (owner 2026-10-10: "they have a lot
 * of shared outcomes"). Every connection is a WordPress hook, so each plugin still works alone:
 *
 * - mmi-seo says which pages changed (`mmi_seo_urls_changed`) and where its sitemap is
 *   (`mmi_seo_sitemap_url`). This plugin resubmits that sitemap to Search Console, at most every
 *   six hours. Google reads changed pages from the sitemap; its Indexing API only takes job-posting
 *   and livestream pages, so it isn't used for products.
 * - This plugin keeps each page's Search Console clicks, impressions and position for the last
 *   28 days (one batched query a day, a table) and answers `mmi_google_search_performance` for a URL,
 *   and `mmi_google_inspect_url` (how Google sees one URL, on request). mmi-seo shows both in its
 *   editor box.
 * - mmi-seo's daily site check gains a line on the sitemap's state in Search Console
 *   (`mmi_seo_site_checks`).
 * - mmi-seo's site-wide screens read the same data in bulk (`mmi_google_search_rows`,
 *   `mmi_google_index_rows`, `mmi_google_query_rows`) and can ask for pages to be checked next
 *   (`mmi_google_inspect_soon`). Which searches found each page over the last 90 days are kept in
 *   their own table (one more query a day), because that is what mmi-seo's keyword analysis reads.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_GS_SEO_Bridge {

	const SUBMIT_HOOK  = 'mmi_gs_submit_sitemap';
	const PAGES_HOOK   = 'mmi_gs_sync_search_pages';
	const AS_GROUP     = 'mmi-google-services';
	const MIN_GAP      = 6 * HOUR_IN_SECONDS;  // sitemap resubmissions at most this often
	const SUBMITTED    = 'mmi_gsc_sitemap_submitted';
	const SYNCED       = 'mmi_gsc_pages_synced';
	const DB_VERSION   = '2';                  // 2: the queries table
	const DB_SETTING   = 'mmi_gsc_pages_db';
	const DAYS         = 28;
	const QUERIES_HOOK = 'mmi_gs_sync_search_queries';
	const QUERIES_DONE = 'mmi_gsc_queries_synced';
	const QUERY_DAYS   = 90;                   // searches are thin per page, so keyword analysis gets a longer view
	const LAG_DAYS     = 2;                    // Search Console's data trails by about two days
	const ROW_LIMIT    = 25000;                // the API's page size
	const MAX_ROWS     = 100000;
	const SITEMAP_TTL  = 12 * HOUR_IN_SECONDS;
	const CHILDREN     = 'mmi_gsc_sitemap_children'; // the last per-file list Google answered with
	const STALE_AFTER  = DAY_IN_SECONDS;           // a file Google read longer ago than this may have changed since
	const CHECK_BUDGET = 38;                       // seconds the whole site check may take before file reads stop
	const FILE_BUDGET  = 8;                        // seconds for reading flagged files when mmi-seo gives no start time
	const MAX_FILES    = 4;                        // flagged files read per check
	const SITEMAP_NS   = 'http://www.sitemaps.org/schemas/sitemap/0.9';

	/** Hooks the sitemap, page and query jobs, mmi-seo's filters and actions, the table install, and scheduling. */
	public static function init() {
		static $done = false; // MMI SEO and MMI Google Services both call this
		if ( $done ) {
			return;
		}
		$done = true;
		add_action( 'mmi_seo_urls_changed', [ __CLASS__, 'urls_changed' ] );
		add_action( self::SUBMIT_HOOK, [ __CLASS__, 'submit_sitemap' ] );
		add_action( self::PAGES_HOOK, [ __CLASS__, 'sync_pages' ] );
		add_action( self::QUERIES_HOOK, [ __CLASS__, 'sync_queries' ] );
		add_filter( 'mmi_google_search_connected', [ __CLASS__, 'connected' ] );
		add_filter( 'mmi_google_search_performance', [ __CLASS__, 'performance' ], 10, 2 );
		add_filter( 'mmi_google_inspect_url', [ __CLASS__, 'inspect' ], 10, 2 );
		add_filter( 'mmi_google_search_rows', [ __CLASS__, 'search_rows' ], 10, 2 );
		add_filter( 'mmi_google_index_rows', [ __CLASS__, 'index_rows' ], 10, 2 );
		add_filter( 'mmi_google_query_rows', [ __CLASS__, 'query_rows' ], 10, 2 );
		add_filter( 'mmi_google_inspect_soon', [ __CLASS__, 'inspect_soon' ], 10, 2 );
		add_filter( 'mmi_google_missing_views', [ __CLASS__, 'missing_views' ] );
		add_filter( 'mmi_google_address_issues', [ __CLASS__, 'address_issues' ] );
		add_filter( 'mmi_seo_site_checks', [ __CLASS__, 'site_checks' ], 10, 2 );
		add_action( 'admin_init', [ __CLASS__, 'install' ] );
		add_action( 'init', [ __CLASS__, 'schedule' ] );
	}

	/** Filter mmi_google_search_connected: whether Search Console is connected (the incoming value is ignored). */
	public static function connected( $connected = false ): bool {
		return MMI_GS_Google_Auth::gsc_connected();
	}

	/** The per-page Search Console figures table (last 28 days). */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'mmi_gsc_pages';
	}

	/** The per-page searches table (last 90 days). */
	public static function queries_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'mmi_gsc_page_queries';
	}

	/** Creates or updates both tables when DB_VERSION changes. */
	public static function install() {
		if ( MMI_Settings::get( self::DB_SETTING, '' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$q = self::queries_table();
		dbDelta( "CREATE TABLE {$t} (
  url_hash char(32) NOT NULL,
  url varchar(2048) NOT NULL DEFAULT '',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  ctr float NOT NULL DEFAULT 0,
  position float NOT NULL DEFAULT 0,
  PRIMARY KEY  (url_hash)
) {$wpdb->get_charset_collate()};" );
		dbDelta( "CREATE TABLE {$q} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL DEFAULT '',
  url varchar(2048) NOT NULL DEFAULT '',
  query varchar(190) NOT NULL DEFAULT '',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  position float NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY url_hash (url_hash),
  KEY query (query)
) {$wpdb->get_charset_collate()};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $q ) ) === $q ) {
			MMI_Settings::set( self::DB_SETTING, self::DB_VERSION );
		}
	}

	/** The daily page sync, while Search Console is connected. */
	public static function schedule() {
		if ( ! MMI_GS_Google_Auth::gsc_connected() ) {
			return;
		}
		if ( ! MMI_GS_Google_Auth::job_queued( self::PAGES_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_recurring( strtotime( 'tomorrow 06:00 UTC' ), DAY_IN_SECONDS, self::PAGES_HOOK, self::AS_GROUP );
		}
		// First read of the searches, without waiting for the next daily page sync.
		if ( ! MMI_Settings::get( self::QUERIES_DONE, [] ) && ! MMI_GS_Google_Auth::job_queued( self::QUERIES_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_single( time() + MINUTE_IN_SECONDS, self::QUERIES_HOOK, self::AS_GROUP );
		}
	}

	/* ── Sitemap ──────────────────────────────────────────────────────── */

	/** mmi-seo: pages changed. Resubmit the sitemap ten minutes later, or once six hours have passed since the last time. */
	public static function urls_changed( $urls = [] ) {
		static $done = false; // an import changes thousands of pages in one request; one look is enough
		if ( $done ) {
			return;
		}
		$done = true;
		if ( ! MMI_GS_Google_Auth::gsc_connected() || MMI_GS_Google_Auth::job_queued( self::SUBMIT_HOOK, self::AS_GROUP ) ) {
			return;
		}
		$prev = (array) MMI_Settings::get( self::SUBMITTED, [] );
		$last = (int) ( $prev['at'] ?? 0 );
		MMI_GS_Google_Auth::job_single( max( time() + 10 * MINUTE_IN_SECONDS, $last + self::MIN_GAP ), self::SUBMIT_HOOK, self::AS_GROUP );
	}

	/**
	 * Submit (or resubmit) the sitemap to Search Console. @return array{ok:bool,code:int,url:string,message:string,at:int}
	 */
	public static function submit_sitemap(): array {
		$sitemap = MMI_GS_Google_Auth::sitemap_url();
		[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'PUT', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( MMI_GS_Google_Auth::gsc_site() ) . '/sitemaps/' . rawurlencode( $sitemap ) );
		$ok  = in_array( $code, [ 200, 204 ], true );
		$out = [ 'ok' => $ok, 'code' => $code, 'url' => $sitemap, 'message' => $ok ? 'Submitted' : (string) ( $body['error']['message'] ?? 'HTTP ' . $code ), 'at' => time() ];
		MMI_Settings::set( self::SUBMITTED, $out );
		delete_transient( 'mmi_gsc_sitemap_status' );
		MMI_Logger::info( 'Sitemap submitted to Search Console', array_diff_key( $out, [ 'at' => 1 ] ), 'integrations', 'MMI_GS_SEO_Bridge' );
		return $out;
	}

	/**
	 * The sitemap's state in Search Console (cached 12 h): last submitted and read, pages submitted,
	 * and errors and warnings across the index and the sitemaps it lists. Search Console keeps a child
	 * sitemap's errors on the child, not the index, so `problems` names each child that has any.
	 * @return array|null null when not connected or not listed
	 */
	public static function sitemap_status() {
		$cached = get_transient( 'mmi_gsc_sitemap_status' );
		if ( is_array( $cached ) ) {
			return $cached ?: null;
		}
		$sitemap = MMI_GS_Google_Auth::sitemap_url();
		// Short timeout: mmi-seo's daily site check calls this and must finish inside the cron runner's limit.
		[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'GET', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( MMI_GS_Google_Auth::gsc_site() ) . '/sitemaps/' . rawurlencode( $sitemap ), null, 8 );
		$out = [];
		if ( $code === 200 ) {
			$submitted = 0;
			foreach ( (array) ( $body['contents'] ?? [] ) as $c ) {
				$submitted += (int) ( $c['submitted'] ?? 0 );
			}
			$problems      = [];
			$children_from = 0; // when the per-file list was read; 0 = this request
			if ( ! empty( $body['isSitemapsIndex'] ) ) {
				$problems = self::child_problems( $sitemap );
				if ( $problems === null ) { // Google didn't answer: use the last list it gave, never "no errors"
					$last          = (array) MMI_Settings::get( self::CHILDREN, [] );
					$problems      = (array) ( $last['problems'] ?? [] );
					$children_from = (int) ( $last['at'] ?? -1 );
				} else {
					MMI_Settings::set( self::CHILDREN, [ 'at' => time(), 'problems' => $problems ] );
				}
			}
			$out = [
				'url'             => $sitemap,
				'last_submitted'  => (string) ( $body['lastSubmitted'] ?? '' ),
				'last_downloaded' => (string) ( $body['lastDownloaded'] ?? '' ),
				'pending'         => ! empty( $body['isPending'] ),
				'index_errors'    => (int) ( $body['errors'] ?? 0 ),
				'errors'          => (int) ( $body['errors'] ?? 0 ) + array_sum( array_column( $problems, 'errors' ) ),
				'warnings'        => (int) ( $body['warnings'] ?? 0 ) + array_sum( array_column( $problems, 'warnings' ) ),
				'submitted'       => $submitted,
				'problems'        => $problems,
				'children_from'   => $children_from,
			];
		}
		set_transient( 'mmi_gsc_sitemap_status', $out, $code === 0 ? HOUR_IN_SECONDS : self::SITEMAP_TTL );
		return $out ?: null;
	}

	/**
	 * The index's child sitemaps that Search Console reports errors or warnings on, worst first.
	 * Null when the list can't be read, so a timeout is never taken for "no errors". Short timeout,
	 * as in sitemap_status().
	 * @return array<int,array{path:string,errors:int,warnings:int,last_downloaded:string}>|null
	 */
	private static function child_problems( string $index ) {
		[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'GET', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( MMI_GS_Google_Auth::gsc_site() ) . '/sitemaps?sitemapIndex=' . rawurlencode( $index ), null, 5 );
		if ( $code !== 200 ) {
			return null;
		}
		$out = [];
		foreach ( (array) ( $body['sitemap'] ?? [] ) as $s ) {
			$errors   = (int) ( $s['errors'] ?? 0 );
			$warnings = (int) ( $s['warnings'] ?? 0 );
			if ( $errors || $warnings ) {
				$out[] = [
					'path'            => (string) ( $s['path'] ?? '' ),
					'errors'          => $errors,
					'warnings'        => $warnings,
					'last_downloaded' => (string) ( $s['lastDownloaded'] ?? '' ),
				];
			}
		}
		usort( $out, static function ( $a, $b ) {
			return [ $b['errors'], $b['warnings'] ] <=> [ $a['errors'], $a['warnings'] ];
		} );
		return $out;
	}

	/** "product-sitemap8.xml (2 errors, read October 13, 2026)" for each problem child. */
	public static function describe_problems( array $problems ): string {
		$parts = [];
		foreach ( $problems as $p ) {
			$counts = [];
			if ( $p['errors'] ) {
				/* translators: %d: count */
				$counts[] = sprintf( _n( '%d error', '%d errors', $p['errors'], 'mmi-shared' ), $p['errors'] );
			}
			if ( $p['warnings'] ) {
				/* translators: %d: count */
				$counts[] = sprintf( _n( '%d warning', '%d warnings', $p['warnings'], 'mmi-shared' ), $p['warnings'] );
			}
			if ( $p['last_downloaded'] !== '' ) {
				/* translators: %s: date */
				$counts[] = sprintf( __( 'read %s', 'mmi-shared' ), mysql2date( get_option( 'date_format' ), $p['last_downloaded'] ) );
			}
			$parts[] = basename( (string) wp_parse_url( $p['path'], PHP_URL_PATH ) ) . ' (' . implode( ', ', $counts ) . ')';
		}
		return implode( '; ', $parts );
	}

	/** Search Console's Sitemaps report for this property, where Google names each error. */
	public static function search_console_url(): string {
		return 'https://search.google.com/search-console/sitemaps?resource_id=' . rawurlencode( MMI_GS_Google_Auth::gsc_site() );
	}

	/**
	 * This site's own reading of one sitemap file, fetched as Google fetches it (no redirects, no
	 * cache-buster), for the faults Search Console reports as sitemap errors: an HTTP error or
	 * redirect, HTML instead of XML, broken XML, a nested index, the wrong root tag or namespace, no
	 * URLs or more than 50,000, over 50 MB, a <loc> that isn't a full URL or is outside the sitemap's
	 * host and folder ("URL not allowed"), and a <lastmod> that isn't a W3C date. The Search Console
	 * API gives only counts, so this is how a check can say what is wrong.
	 *
	 * @return array{read:bool,urls:int,faults:string[],reason:string} read false = couldn't be fetched (timeout, DNS)
	 */
	public static function check_file( string $url, int $timeout ): array { // audit-ok: fetches this site's own sitemap file to validate it; no external API involved
		$out      = [ 'read' => true, 'urls' => 0, 'faults' => [], 'reason' => '' ];
		$max      = 50 * MB_IN_BYTES;
		$response = wp_remote_get( $url, [ 'timeout' => max( 1, $timeout ), 'redirection' => 0, 'user-agent' => 'MMI-Google-Services-Sitemap-Check', 'limit_response_size' => $max + 1 ] );
		if ( is_wp_error( $response ) ) {
			return [ 'read' => false, 'urls' => 0, 'faults' => [], 'reason' => $response->get_error_message() ];
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code >= 300 && $code < 400 ) {
			/* translators: 1: HTTP status, 2: URL */
			$out['faults'][] = sprintf( __( 'it redirects (HTTP %1$d) to %2$s; Google does not follow sitemap redirects', 'mmi-shared' ), $code, (string) wp_remote_retrieve_header( $response, 'location' ) );
			return $out;
		}
		if ( $code !== 200 ) {
			/* translators: %d: HTTP status */
			$out['faults'][] = sprintf( __( 'it answers HTTP %d', 'mmi-shared' ), $code );
			return $out;
		}
		if ( strlen( $body ) > $max ) {
			$out['faults'][] = __( 'it is over 50 MB', 'mmi-shared' );
			return $out;
		}
		if ( stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'html' ) !== false || preg_match( '/^\s*(<!doctype\s+html|<html)/i', $body ) ) {
			$out['faults'][] = __( 'it is an HTML page, not XML', 'mmi-shared' );
			return $out;
		}

		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$ok   = $body !== '' && $dom->loadXML( $body, LIBXML_NONET | LIBXML_COMPACT );
		$err  = libxml_get_last_error();
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			$out['faults'][] = $err
				/* translators: 1: line number, 2: parser message */
				? sprintf( __( 'it is not valid XML (line %1$d: %2$s)', 'mmi-shared' ), (int) $err->line, trim( $err->message ) )
				: __( 'it is empty', 'mmi-shared' );
			return $out;
		}
		$root = $dom->documentElement;
		if ( $root->localName === 'sitemapindex' ) {
			$out['faults'][] = __( 'it is a sitemap index listed inside the index (Google does not read nested indexes)', 'mmi-shared' );
			return $out;
		}
		if ( $root->localName !== 'urlset' ) {
			/* translators: %s: tag name */
			$out['faults'][] = sprintf( __( 'its root tag is <%s>, not <urlset>', 'mmi-shared' ), $root->localName );
			return $out;
		}
		if ( $root->namespaceURI !== self::SITEMAP_NS ) {
			/* translators: %s: namespace */
			$out['faults'][] = sprintf( __( 'its namespace is "%s", not the sitemap namespace', 'mmi-shared' ), (string) $root->namespaceURI );
			return $out;
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$folder = rtrim( str_replace( '\\', '/', dirname( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ), '/' ) . '/';
		$tally  = []; // fault => [ count, first example ]
		$note   = static function ( string $fault, string $example ) use ( &$tally ) {
			$tally[ $fault ] = [ ( $tally[ $fault ][0] ?? 0 ) + 1, $tally[ $fault ][1] ?? $example ];
		};
		foreach ( $dom->getElementsByTagNameNS( self::SITEMAP_NS, 'url' ) as $node ) {
			++$out['urls'];
			$loc_node = $node->getElementsByTagNameNS( self::SITEMAP_NS, 'loc' )->item( 0 );
			$loc      = $loc_node ? trim( $loc_node->textContent ) : '';
			if ( $loc === '' ) {
				$note( 'no_loc', '' );
			} elseif ( ! filter_var( $loc, FILTER_VALIDATE_URL ) ) {
				$note( 'bad_url', $loc );
			} elseif ( strtolower( (string) wp_parse_url( $loc, PHP_URL_SCHEME ) ) !== $scheme || strtolower( (string) wp_parse_url( $loc, PHP_URL_HOST ) ) !== $host || strpos( (string) ( wp_parse_url( $loc, PHP_URL_PATH ) ?: '/' ), $folder ) !== 0 ) {
				$note( 'not_allowed', $loc );
			} elseif ( strlen( $loc ) > 2048 ) {
				$note( 'too_long', $loc );
			}
			$mod = $node->getElementsByTagNameNS( self::SITEMAP_NS, 'lastmod' )->item( 0 );
			if ( $mod && ! preg_match( '/^\d{4}(-\d{2}(-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2}))?)?)?$/', trim( $mod->textContent ) ) ) {
				$note( 'bad_date', trim( $mod->textContent ) );
			}
		}
		if ( $out['urls'] === 0 ) {
			$out['faults'][] = __( 'it lists no URLs', 'mmi-shared' );
		} elseif ( $out['urls'] > 50000 ) {
			/* translators: %s: count */
			$out['faults'][] = sprintf( __( 'it lists %s URLs; the limit is 50,000', 'mmi-shared' ), number_format_i18n( $out['urls'] ) );
		}
		$words = [
			/* translators: %s: count */
			'no_loc'      => __( '%s entries have no <loc>', 'mmi-shared' ),
			/* translators: %s: count */
			'bad_url'     => __( '%s URLs are not full URLs', 'mmi-shared' ),
			/* translators: %s: count */
			'not_allowed' => __( '%s URLs are on another host or protocol than the sitemap ("URL not allowed")', 'mmi-shared' ),
			/* translators: %s: count */
			'too_long'    => __( '%s URLs are longer than 2,048 characters', 'mmi-shared' ),
			/* translators: %s: count */
			'bad_date'    => __( '%s <lastmod> dates are not W3C dates', 'mmi-shared' ),
		];
		foreach ( $tally as $fault => [ $n, $example ] ) {
			$text = sprintf( $words[ $fault ], number_format_i18n( $n ) );
			/* translators: %s: example value */
			$out['faults'][] = $example !== '' ? $text . ' ' . sprintf( __( '(first: %s)', 'mmi-shared' ), $example ) : $text;
		}
		return $out;
	}

	/**
	 * The files today's sitemap index lists, fetched as Google fetches it (logged out, no redirects).
	 * A post type can be public only for editors, so the index Google last read may have named a
	 * file the logged-out index doesn't.
	 *
	 * @return array<string,true>|false keyed by normal() URL; false when the index can't be read
	 */
	private static function index_files( string $url, int $timeout ) { // audit-ok: fetches this site's own sitemap index; no external API involved
		$response = wp_remote_get( $url, [ 'timeout' => max( 1, $timeout ), 'redirection' => 0, 'user-agent' => 'MMI-Google-Services-Sitemap-Check' ] );
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return false;
		}
		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$ok   = $dom->loadXML( (string) wp_remote_retrieve_body( $response ), LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok || $dom->documentElement->localName !== 'sitemapindex' ) {
			return false;
		}
		$out = [];
		foreach ( $dom->getElementsByTagNameNS( self::SITEMAP_NS, 'loc' ) as $loc ) {
			$out[ self::normal( trim( $loc->textContent ) ) ] = true;
		}
		return $out;
	}

	/**
	 * mmi-seo's daily site check: the sitemap as Search Console sees it. Each file Google reports
	 * errors in is read again as it is today: faults found are listed; a clean file Google last read
	 * more than a day ago means the errors are from an older copy (they clear when Google rereads it),
	 * so they don't fail the check.
	 *
	 * @param array[]    $checks
	 * @param float|null $started When mmi-seo's run began (microtime), so file reads stop in time.
	 */
	public static function site_checks( $checks, $started = null ) {
		$checks = (array) $checks;
		if ( ! MMI_GS_Google_Auth::gsc_connected() ) {
			return $checks;
		}
		$deadline = $started ? (float) $started + self::CHECK_BUDGET : microtime( true ) + self::FILE_BUDGET + 13;
		delete_transient( 'mmi_gsc_sitemap_status' ); // the check runs daily: read it fresh
		$s     = self::sitemap_status();
		$label = __( 'Search Console sitemap', 'mmi-shared' );
		$links = [ [ 'label' => __( 'Search Console → Sitemaps', 'mmi-shared' ), 'url' => self::search_console_url() ] ];
		if ( ! $s ) {
			$checks[] = [
				'id'     => 'gsc_sitemap',
				'label'  => $label,
				'ok'     => false,
				'detail' => __( 'Search Console has no record of this site\'s sitemap.', 'mmi-shared' ),
				'help'   => __( 'It is submitted after the next page change. To submit it now, open Search Console → Sitemaps and add sitemaps.xml.', 'mmi-shared' ),
				'links'  => $links,
			];
			return $checks;
		}
		$fmt  = get_option( 'date_format' );
		$read = $s['last_downloaded'] !== '' ? mysql2date( $fmt, $s['last_downloaded'] ) : __( 'not yet', 'mmi-shared' );
		$detail = sprintf(
			/* translators: 1: date Google last read the sitemap, 2: URLs submitted, 3: "2 errors", 4: "0 warnings" */
			__( 'Google last read it %1$s; %2$s URLs submitted; %3$s, %4$s.', 'mmi-shared' ),
			$read,
			number_format_i18n( $s['submitted'] ),
			/* translators: %d: count */
			sprintf( _n( '%d error', '%d errors', $s['errors'], 'mmi-shared' ), $s['errors'] ),
			/* translators: %d: count */
			sprintf( _n( '%d warning', '%d warnings', $s['warnings'], 'mmi-shared' ), $s['warnings'] )
		);
		if ( $s['children_from'] !== 0 ) {
			$detail .= ' ' . ( $s['children_from'] > 0
				/* translators: %s: date */
				? sprintf( __( 'Google did not answer for the files in the index this time; their counts are from %s.', 'mmi-shared' ), wp_date( $fmt, $s['children_from'] ) )
				: __( 'Google did not answer for the files in the index this time, so errors inside them are not counted.', 'mmi-shared' ) );
		}

		// Each file Google flags, read as it is today.
		$stale = $found = $unexplained = $unread = $dropped = [];
		$files = 0;
		$listed = null; // today's index, read once when a file has errors
		foreach ( $s['problems'] as $p ) {
			$name = basename( (string) wp_parse_url( $p['path'], PHP_URL_PATH ) );
			$line = self::describe_problems( [ $p ] );
			if ( ! $p['errors'] ) {
				continue; // warnings don't fail the check
			}
			if ( $listed === null ) {
				$left   = (int) floor( $deadline - microtime( true ) );
				$listed = $left >= 2 ? self::index_files( $s['url'], min( 5, $left ) ) : false;
			}
			// Google still has a file an older copy of the index named. Nothing to fix in the file:
			// it goes when Google next reads the index (JetEngine's jet-engine-sitemap1.xml, 2026-11-23).
			if ( is_array( $listed ) && ! isset( $listed[ self::normal( $p['path'] ) ] ) ) {
				/* translators: %s: file with counts */
				$dropped[] = sprintf( __( '%s, which today\'s sitemaps.xml no longer lists', 'mmi-shared' ), $line );
				continue;
			}
			$links[] = [ 'label' => $name, 'url' => $p['path'] ];
			$left    = (int) floor( $deadline - microtime( true ) );
			if ( $files >= self::MAX_FILES || $left < 2 ) {
				/* translators: %s: file with counts */
				$unread[] = sprintf( __( '%s, not checked this run', 'mmi-shared' ), $line );
				continue;
			}
			++$files;
			$file = self::check_file( $p['path'], min( 5, $left ) );
			if ( ! $file['read'] ) {
				/* translators: 1: file with counts, 2: reason */
				$unread[] = sprintf( __( '%1$s, which could not be fetched to check it (%2$s)', 'mmi-shared' ), $line, $file['reason'] );
			} elseif ( $file['faults'] ) {
				/* translators: 1: file with counts, 2: what is wrong */
				$found[] = sprintf( __( '%1$s: today\'s file has these faults: %2$s', 'mmi-shared' ), $line, implode( '; ', $file['faults'] ) );
			} elseif ( $p['last_downloaded'] !== '' && strtotime( $p['last_downloaded'] ) < time() - self::STALE_AFTER ) {
				/* translators: 1: file with counts, 2: URL count */
				$stale[] = sprintf( _n( '%1$s: today\'s file checks clean (%2$s URL), so the errors are from an older copy', '%1$s: today\'s file checks clean (%2$s URLs), so the errors are from an older copy', $file['urls'], 'mmi-shared' ), $line, number_format_i18n( $file['urls'] ) );
			} else {
				/* translators: 1: file with counts, 2: URL count */
				$unexplained[] = sprintf( _n( '%1$s: Google read it within the last day, and today\'s file (%2$s URL) has none of the faults this check looks for', '%1$s: Google read it within the last day, and today\'s file (%2$s URLs) has none of the faults this check looks for', $file['urls'], 'mmi-shared' ), $line, number_format_i18n( $file['urls'] ) );
			}
		}
		$all = array_merge( $found, $unexplained, $unread, $stale, $dropped );
		if ( $all ) {
			/* translators: %s: one line per file */
			$detail .= ' ' . sprintf( __( 'Errors are in %s.', 'mmi-shared' ), implode( '. ', $all ) );
		}
		$help = [];
		if ( $s['index_errors'] ) {
			$help[] = __( 'Google reports errors on sitemaps.xml itself. In Search Console → Sitemaps, click sitemaps.xml: Google names each error there.', 'mmi-shared' );
		}
		if ( $found ) {
			$help[] = __( 'Fix the faults listed (open the file to see them), then in Search Console → Sitemaps add that file again so Google rereads it now instead of on its own schedule.', 'mmi-shared' );
		}
		if ( $unexplained ) {
			$help[] = __( 'Google\'s error is one this check can\'t see from here. In Search Console → Sitemaps, click sitemaps.xml, then the file: Google names each error and the URL it is on.', 'mmi-shared' );
		}
		if ( $unread ) {
			$help[] = __( 'Click Run checks now to read the remaining files; if one still can\'t be fetched, open it from the link below.', 'mmi-shared' );
		}
		if ( $dropped ) {
			self::urls_changed(); // resubmit the index (within the six-hour gap) so Google rereads it sooner
			$help[] = __( 'A file the index no longer lists needs nothing: its error clears when Google next reads sitemaps.xml. The sitemap is resubmitted to Search Console so that happens sooner.', 'mmi-shared' );
		}
		if ( $stale && ! $help ) {
			$help[] = __( 'Nothing to fix: Google rereads each file on its own schedule and the errors clear then. To clear them now, add the file in Search Console → Sitemaps.', 'mmi-shared' );
		}

		$checks[] = [
			'id'     => 'gsc_sitemap',
			'label'  => $label,
			'ok'     => $s['errors'] === 0 || ( $s['index_errors'] === 0 && ! $found && ! $unexplained && ! $unread ),
			'detail' => $detail,
			'help'   => implode( ' ', $help ),
			'links'  => $s['errors'] ? $links : [],
		];
		return $checks;
	}

	/* ── Search performance per page ──────────────────────────────────── */

	/**
	 * Every page's clicks, impressions, CTR and position for the last 28 days, in one batched query a
	 * day (25,000 rows a request), into the table. Runs from Action Scheduler.
	 */
	public static function sync_pages(): array {
		self::install();
		global $wpdb;
		$to    = gmdate( 'Y-m-d', time() - self::LAG_DAYS * DAY_IN_SECONDS );
		$from  = gmdate( 'Y-m-d', time() - ( self::LAG_DAYS + self::DAYS - 1 ) * DAY_IN_SECONDS );
		$rows  = [];
		$start = 0;
		do {
			[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'POST', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( MMI_GS_Google_Auth::gsc_site() ) . '/searchAnalytics/query', [
				'startDate'  => $from,
				'endDate'    => $to,
				'dimensions' => [ 'page' ],
				'rowLimit'   => self::ROW_LIMIT,
				'startRow'   => $start,
				'dataState'  => 'final',
			] );
			if ( $code !== 200 ) {
				$msg = (string) ( $body['error']['message'] ?? 'HTTP ' . $code );
				MMI_Logger::warn( 'Search Console page sync failed', [ 'message' => $msg ], 'integrations', 'MMI_GS_SEO_Bridge' );
				return [ 'ok' => false, 'message' => $msg ];
			}
			$batch = (array) ( $body['rows'] ?? [] );
			foreach ( $batch as $r ) {
				$rows[] = $r;
			}
			$start += self::ROW_LIMIT;
		} while ( count( $batch ) === self::ROW_LIMIT && $start < self::MAX_ROWS );

		$t = self::table();
		$wpdb->query( 'START TRANSACTION' ); // readers keep seeing the previous 28 days until the new rows are in
		$wpdb->query( "DELETE FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = [];
			foreach ( $chunk as $r ) {
				$url      = (string) ( $r['keys'][0] ?? '' );
				$values[] = $wpdb->prepare( '(%s,%s,%d,%d,%f,%f)', md5( self::normal( $url ) ), mb_substr( $url, 0, 2048 ), (int) $r['clicks'], (int) $r['impressions'], (float) $r['ctr'], (float) $r['position'] );
			}
			$wpdb->query( "INSERT INTO {$t} (url_hash,url,clicks,impressions,ctr,position) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE position=IF(impressions+VALUES(impressions)>0,(position*impressions+VALUES(position)*VALUES(impressions))/(impressions+VALUES(impressions)),0), clicks=clicks+VALUES(clicks), impressions=impressions+VALUES(impressions), ctr=IF(impressions>0,clicks/impressions,0)' ); // phpcs:ignore WordPress.DB.PreparedSQL -- every value prepared above; one page under two addresses (www., trailing slash) is summed
		}
		$wpdb->query( 'COMMIT' );
		$out = [ 'ok' => true, 'rows' => count( $rows ), 'from' => $from, 'to' => $to, 'at' => time() ];
		MMI_Settings::set( self::SYNCED, $out );
		MMI_Logger::info( 'Search Console page data synced', $out, 'integrations', 'MMI_GS_SEO_Bridge' );
		if ( ! MMI_GS_Google_Auth::job_queued( self::QUERIES_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_single( time() + MINUTE_IN_SECONDS, self::QUERIES_HOOK, self::AS_GROUP ); // its own step: each stays far under the cron limit
		}
		return $out;
	}

	/**
	 * Which searches found each page in the last QUERY_DAYS days (dimensions page + query), replacing
	 * the last read. Google leaves out rare searches for privacy, so this is the visible part only.
	 */
	public static function sync_queries(): array {
		self::install();
		global $wpdb;
		$to    = gmdate( 'Y-m-d', time() - self::LAG_DAYS * DAY_IN_SECONDS );
		$from  = gmdate( 'Y-m-d', time() - ( self::LAG_DAYS + self::QUERY_DAYS - 1 ) * DAY_IN_SECONDS );
		$rows  = [];
		$start = 0;
		do {
			[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'POST', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( MMI_GS_Google_Auth::gsc_site() ) . '/searchAnalytics/query', [
				'startDate'  => $from,
				'endDate'    => $to,
				'dimensions' => [ 'page', 'query' ],
				'rowLimit'   => self::ROW_LIMIT,
				'startRow'   => $start,
				'dataState'  => 'final',
			] );
			if ( $code !== 200 ) {
				$msg = (string) ( $body['error']['message'] ?? 'HTTP ' . $code );
				MMI_Logger::warn( 'Search Console query sync failed', [ 'message' => $msg ], 'integrations', 'MMI_GS_SEO_Bridge' );
				return [ 'ok' => false, 'message' => $msg ];
			}
			$batch = (array) ( $body['rows'] ?? [] );
			foreach ( $batch as $r ) {
				$rows[] = $r;
			}
			$start += self::ROW_LIMIT;
		} while ( count( $batch ) === self::ROW_LIMIT && $start < self::MAX_ROWS );

		$t = self::queries_table();
		$wpdb->query( 'START TRANSACTION' ); // readers see the last read until the new one is in
		$wpdb->query( "DELETE FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = [];
			foreach ( $chunk as $r ) {
				$url      = (string) ( $r['keys'][0] ?? '' );
				$query    = mb_substr( (string) ( $r['keys'][1] ?? '' ), 0, 190 );
				$values[] = $wpdb->prepare( '(%s,%s,%s,%d,%d,%f)', md5( self::normal( $url ) ), mb_substr( $url, 0, 2048 ), $query, (int) $r['clicks'], (int) $r['impressions'], (float) $r['position'] );
			}
			if ( $values ) {
				$wpdb->query( "INSERT INTO {$t} (url_hash,url,query,clicks,impressions,position) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- every value prepared above
			}
		}
		$wpdb->query( 'COMMIT' );
		$out = [ 'ok' => true, 'rows' => count( $rows ), 'from' => $from, 'to' => $to, 'at' => time() ];
		MMI_Settings::set( self::QUERIES_DONE, $out );
		MMI_Logger::info( 'Search Console query data synced', $out, 'integrations', 'MMI_GS_SEO_Bridge' );
		return $out;
	}

	/**
	 * Every page's last 28 days, for mmi-seo's site-wide screens, a page of rows at a time.
	 *
	 * @param mixed $rows Unused: the filter's default.
	 * @param array $args { after: url_hash to continue from, limit }
	 * @return array{rows:array,from:string,to:string,at:int}|mixed
	 */
	public static function search_rows( $rows, $args = [] ) {
		$sync = (array) MMI_Settings::get( self::SYNCED, [] );
		if ( empty( $sync['ok'] ) ) {
			return $rows;
		}
		global $wpdb;
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, url, clicks, impressions, ctr, position FROM ' . self::table() . ' WHERE url_hash > %s ORDER BY url_hash LIMIT %d', (string) ( $args['after'] ?? '' ), min( 5000, max( 1, (int) ( $args['limit'] ?? 1000 ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		return [ 'rows' => (array) $found, 'from' => (string) $sync['from'], 'to' => (string) $sync['to'], 'at' => (int) $sync['at'] ];
	}

	/**
	 * What URL Inspection last said about every page it has seen, a page of rows at a time.
	 *
	 * @param mixed $rows Unused: the filter's default.
	 * @param array $args { after: url_hash to continue from, limit }
	 * @return array{rows:array}|mixed
	 */
	public static function index_rows( $rows, $args = [] ) {
		if ( ! class_exists( 'MMI_GS_Inspections' ) ) {
			return $rows;
		}
		global $wpdb;
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, url, verdict, coverage, last_crawl, inspected_at, google_canonical, user_canonical FROM ' . MMI_GS_Inspections::table() . ' WHERE url_hash > %s ORDER BY url_hash LIMIT %d', (string) ( $args['after'] ?? '' ), min( 5000, max( 1, (int) ( $args['limit'] ?? 1000 ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		return [ 'rows' => (array) $found ];
	}

	/**
	 * The searches that found each page (last QUERY_DAYS days), a page of rows at a time.
	 *
	 * @param mixed $rows Unused: the filter's default.
	 * @param array $args { after: id to continue from, limit }
	 * @return array{rows:array,from:string,to:string,at:int}|mixed
	 */
	public static function query_rows( $rows, $args = [] ) {
		$sync = (array) MMI_Settings::get( self::QUERIES_DONE, [] );
		if ( empty( $sync['ok'] ) ) {
			return $rows;
		}
		global $wpdb;
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, query, clicks, impressions, position FROM ' . self::queries_table() . ' WHERE id > %d ORDER BY id LIMIT %d', (int) ( $args['after'] ?? 0 ), min( 5000, max( 1, (int) ( $args['limit'] ?? 1000 ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		return [ 'rows' => (array) $found, 'from' => (string) $sync['from'], 'to' => (string) $sync['to'], 'at' => (int) $sync['at'] ];
	}

	/**
	 * Move pages to the front of the background inspections, inside the same daily budget. What
	 * Google said last stays until the new answer arrives. Answers how many pages were moved.
	 *
	 * @param mixed    $moved Unused: the filter's default.
	 * @param string[] $urls
	 */
	public static function inspect_soon( $moved, $urls = [] ): int {
		if ( ! class_exists( 'MMI_GS_Inspections' ) || ! $urls ) {
			return 0;
		}
		global $wpdb;
		$hashes = array_map( 'md5', array_map( 'strval', array_slice( (array) $urls, 0, 1000 ) ) );
		$marks  = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . MMI_GS_Inspections::table() . " SET inspected_at = NULL WHERE in_sitemap = 1 AND url_hash IN ({$marks})", $hashes ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders built above
	}

	/** Missing pages people opened in the last 28 days, for mmi-seo's address check: [ path => views ], from the trend watch's last collection. */
	public static function missing_views( $views ): array {
		$data = class_exists( 'MMI_GS_Trend_Watch' ) ? get_transient( MMI_GS_Trend_Watch::DATA_KEY ) : false; // Google Services' Analytics read; without it, no missing-page views
		return (array) $views + ( is_array( $data ) ? array_map( 'intval', (array) ( $data['missing'] ?? [] ) ) : [] );
	}

	/** Addresses Google found broken, for mmi-seo's address check (MMI_GS_Inspections::address_issues()). */
	public static function address_issues( $issues ): array {
		return class_exists( 'MMI_GS_Inspections' ) ? MMI_GS_Inspections::address_issues() : (array) $issues;
	}

	/** One URL, compared without scheme, www., query or trailing slash. */
	private static function normal( string $url ): string {
		$p = wp_parse_url( strtolower( $url ) );
		return preg_replace( '/^www\./', '', (string) ( $p['host'] ?? '' ) ) . untrailingslashit( (string) ( $p['path'] ?? '' ) );
	}

	/**
	 * A page's last 28 days in Google Search, for mmi-seo: { clicks, impressions, ctr, position, from,
	 * to, synced_at } with zeros when Google showed it nowhere; null when there is no data to say.
	 */
	public static function performance( $data, $url ) {
		$sync = (array) MMI_Settings::get( self::SYNCED, [] );
		if ( empty( $sync['ok'] ) || ! is_string( $url ) || $url === '' ) {
			return $data;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT clicks, impressions, ctr, position FROM ' . self::table() . ' WHERE url_hash = %s', md5( self::normal( $url ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table(); the hash is prepared
		return [
			'clicks'      => (int) ( $row['clicks'] ?? 0 ),
			'impressions' => (int) ( $row['impressions'] ?? 0 ),
			'ctr'         => (float) ( $row['ctr'] ?? 0 ),
			'position'    => (float) ( $row['position'] ?? 0 ),
			'from'        => (string) $sync['from'],
			'to'          => (string) $sync['to'],
			'synced_at'   => (int) $sync['at'],
		];
	}

	/**
	 * How Google sees one URL (Search Console URL Inspection, 2,000 a day; on request only):
	 * { verdict, coverage, indexing, robots, fetch, last_crawl, google_canonical, user_canonical } or a WP_Error.
	 * The result is kept with the background inspections (MMI_GS_Inspections) and counts toward the day's quota.
	 */
	public static function inspect( $result, $url ) {
		if ( ! MMI_GS_Google_Auth::gsc_connected() ) {
			return new WP_Error( 'mmi_gs_not_connected', __( 'Search Console is not connected in Google Services.', 'mmi-shared' ) );
		}
		$r = MMI_GS_Inspections::inspect( (string) $url );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mmi_gs_inspect', $r->get_error_message() );
		}
		return [
			'verdict'          => $r['verdict'],
			'coverage'         => $r['coverage'],
			'indexing'         => $r['indexing'],
			'robots'           => $r['robots'],
			'fetch'            => $r['page_fetch'],
			'last_crawl'       => $r['last_crawl'] ? gmdate( 'c', strtotime( $r['last_crawl'] . ' UTC' ) ) : '',
			'google_canonical' => $r['google_canonical'],
			'user_canonical'   => $r['user_canonical'],
			'link'             => $r['link'],
		];
	}
}
