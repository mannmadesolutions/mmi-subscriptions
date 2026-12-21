<?php
/**
 * How Google sees every page the sitemap lists, from Search Console's URL Inspection API.
 *
 * Search Console's Pages, Product snippets, Merchant listings and Breadcrumbs reports have no API.
 * URL Inspection does (2,000 calls a day per property, 600 a minute, no charge), and answers the
 * same questions for one URL: indexed or not and why, last crawl, canonical, and the rich results
 * Google found with their errors. So this class reads the sitemap once a day, keeps one row per URL,
 * and inspects them in the background — never-inspected first, then the oldest — within a daily
 * budget that leaves room for inspections asked for by hand (Search Console tab, mmi-seo's editor
 * box). The Search Console views (MMI_GS_Search_Console) total these rows into the reports.
 *
 * Background work is Action Scheduler: `mmi_gs_gsc_collect` (daily sitemap read, in steps of
 * STEP_SECONDS that continue as `mmi_gs_gsc_collect_more`) and `mmi_gs_gsc_inspect` (every 10
 * minutes, at most BATCH URLs in RUN_SECONDS, one run at a time). Each step stays far below the
 * 45 s at which this server's cron process is killed, even when it starts late in that process.
 * Google takes about 6 seconds per inspection, so a run sends PARALLEL of them at once.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_GS_Inspections {

	const COLLECT_HOOK = 'mmi_gs_gsc_collect';
	const MORE_HOOK    = 'mmi_gs_gsc_collect_more';
	const PASS         = 'mmi_gsc_inspect_pass';      // JSON: the sitemap read in progress
	const PASS_MAX_AGE = HOUR_IN_SECONDS;             // a pass older than this starts over
	const STEP_SECONDS = 15;
	const INSPECT_HOOK = 'mmi_gs_gsc_inspect';
	const LEGACY_HOOK  = 'mmi_gsc_auto_sync_indexing'; // a WP-Cron product check older installs may still have scheduled; schedule() clears it
	const AS_GROUP     = 'mmi-google-services';
	const DB_SETTING   = 'mmi_gsc_inspections_db';
	const DB_VERSION   = '2'; // 2: wider state columns
	const COLLECTED    = 'mmi_gsc_inspect_collected'; // { at, urls, files, errors[] }
	const USED         = 'mmi_gsc_inspect_used';      // { day (Pacific), n }
	const HISTORY      = 'mmi_gsc_index_history';     // JSON { Y-m-d: { coverage: n } }
	const LOCK         = 'mmi_gs_gsc_inspect_lock';
	const LOCK_TTL     = 4 * MINUTE_IN_SECONDS;
	const DAILY_BUDGET = 1500;   // of Google's 2,000 a day; the rest stays for inspections asked for by hand
	const BATCH        = 18;     // URLs per run…
	const RUN_SECONDS  = 20;     // …and seconds, far inside the 45 s cron limit
	const PARALLEL     = 6;      // inspections in flight at once (Google allows 600 a minute)
	const ROUND_TIME   = 10;     // seconds a round of PARALLEL may take; none starts with less left
	const TIMEOUT      = 20;
	const EVERY        = 10 * MINUTE_IN_SECONDS;
	const RECHECK      = 14 * DAY_IN_SECONDS; // an inspected URL is due again after this
	const HISTORY_DAYS = 120;
	const MAX_FILES    = 60;     // child sitemaps read per collection
	const QUOTA_TZ     = 'America/Los_Angeles'; // Google's quota day

	/** Hooks the collect and inspect jobs, their scheduling, and the table install. */
	public static function init(): void {
		static $done = false; // MMI SEO and MMI Google Services both call this
		if ( $done ) {
			return;
		}
		$done = true;
		add_action( self::COLLECT_HOOK, [ __CLASS__, 'collect' ] );
		add_action( self::MORE_HOOK, [ __CLASS__, 'collect' ] );
		add_action( self::INSPECT_HOOK, [ __CLASS__, 'run' ] );
		MMI_GS_Google_Auth::register_cron_intervals();
		add_action( 'init', [ __CLASS__, 'schedule' ] );
		add_action( 'admin_init', [ __CLASS__, 'install' ] );
	}

	/** The URL Inspection table, one row per URL. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'mmi_gsc_inspections';
	}

	/** Creates or updates the table when DB_VERSION changes; the version is saved only once the table exists. */
	public static function install(): void {
		if ( MMI_Settings::get( self::DB_SETTING, '' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
  url_hash char(32) NOT NULL,
  url varchar(2048) NOT NULL DEFAULT '',
  kind varchar(40) NOT NULL DEFAULT '',
  in_sitemap tinyint(1) NOT NULL DEFAULT 0,
  seen_at datetime NULL DEFAULT NULL,
  inspected_at datetime NULL DEFAULT NULL,
  verdict varchar(40) NOT NULL DEFAULT '',
  coverage varchar(120) NOT NULL DEFAULT '',
  indexing varchar(40) NOT NULL DEFAULT '',
  page_fetch varchar(40) NOT NULL DEFAULT '',
  robots varchar(40) NOT NULL DEFAULT '',
  crawled_as varchar(40) NOT NULL DEFAULT '',
  last_crawl datetime NULL DEFAULT NULL,
  google_canonical varchar(2048) NOT NULL DEFAULT '',
  user_canonical varchar(2048) NOT NULL DEFAULT '',
  sitemaps text NULL,
  referring text NULL,
  rich text NULL,
  link varchar(512) NOT NULL DEFAULT '',
  PRIMARY KEY  (url_hash),
  KEY due (in_sitemap,inspected_at),
  KEY coverage (coverage)
) {$wpdb->get_charset_collate()};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
			MMI_Settings::set( self::DB_SETTING, self::DB_VERSION );
		}
	}

	/** Both jobs while Search Console is connected; the replaced daily product check goes. */
	public static function schedule(): void {
		if ( wp_next_scheduled( self::LEGACY_HOOK ) ) {
			wp_clear_scheduled_hook( self::LEGACY_HOOK );
		}
		if ( ! MMI_GS_Google_Auth::gsc_connected() ) {
			return;
		}
		if ( ! MMI_GS_Google_Auth::job_queued( self::COLLECT_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_recurring( time() + MINUTE_IN_SECONDS, DAY_IN_SECONDS, self::COLLECT_HOOK, self::AS_GROUP );
		}
		if ( ! MMI_GS_Google_Auth::job_queued( self::INSPECT_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_recurring( time() + 5 * MINUTE_IN_SECONDS, self::EVERY, self::INSPECT_HOOK, self::AS_GROUP );
		}
	}

	/* ── The sitemap's URLs ──────────────────────────────────────────── */

	/**
	 * Read the sitemap Search Console reads (and the sitemaps it lists) as Google would, and mark
	 * which URLs it lists today. Runs in steps of STEP_SECONDS; a step that leaves files unread
	 * queues the next. A URL that drops out keeps its row and last inspection.
	 */
	public static function collect(): array { // audit-ok: reads this site's own sitemap files, sequentially, in a 15 s background step; no API
		self::install();
		global $wpdb;
		$t     = self::table();
		$pass  = json_decode( (string) MMI_Settings::get( self::PASS, '' ), true );
		$until = microtime( true ) + self::STEP_SECONDS;
		if ( ! is_array( $pass ) || time() - (int) ( $pass['at'] ?? 0 ) > self::PASS_MAX_AGE ) {
			$pass = [ 'at' => time(), 'started' => current_time( 'mysql', true ), 'queue' => [ MMI_GS_Google_Auth::sitemap_url() ], 'read' => 0, 'urls' => 0, 'errors' => [] ];
		}
		while ( $pass['queue'] && $pass['read'] < self::MAX_FILES && microtime( true ) < $until ) {
			$file = array_shift( $pass['queue'] );
			$pass['read']++;
			$res = wp_safe_remote_get( $file, [ 'timeout' => 10, 'redirection' => 2 ] );
			if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
				$pass['errors'][] = basename( (string) wp_parse_url( $file, PHP_URL_PATH ) ) . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
				continue;
			}
			$body = (string) wp_remote_retrieve_body( $res );
			preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#i', $body, $m );
			$locs = array_map( static fn( $u ) => html_entity_decode( $u, ENT_QUOTES | ENT_XML1 ), $m[1] );
			if ( stripos( $body, '<sitemapindex' ) !== false ) {
				$pass['queue'] = array_merge( $pass['queue'], $locs );
				continue;
			}
			$kind = self::kind_of( $file );
			foreach ( array_chunk( $locs, 500 ) as $chunk ) {
				$values = [];
				foreach ( $chunk as $u ) {
					$values[] = $wpdb->prepare( '(%s,%s,%s,1,%s)', md5( $u ), mb_substr( $u, 0, 2048 ), $kind, $pass['started'] );
				}
				$wpdb->query( "INSERT INTO {$t} (url_hash,url,kind,in_sitemap,seen_at) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE in_sitemap=1, seen_at=VALUES(seen_at), kind=VALUES(kind)' ); // phpcs:ignore WordPress.DB.PreparedSQL -- every value prepared above
			}
			$pass['urls'] += count( $locs );
		}
		if ( $pass['queue'] && $pass['read'] < self::MAX_FILES ) {
			$pass['at'] = time();
			MMI_Settings::set( self::PASS, wp_json_encode( $pass ) ); // JSON string: no serialized arrays in wp_mmi
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::MORE_HOOK, [], self::AS_GROUP );
			} else {
				MMI_GS_Google_Auth::job_single( time() + 30, self::MORE_HOOK, self::AS_GROUP );
			}
			return $pass;
		}
		MMI_Settings::set( self::PASS, '' );
		if ( $pass['urls'] > 0 && ! $pass['errors'] ) { // a partial read must not drop the files it missed
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET in_sitemap = 0 WHERE in_sitemap = 1 AND (seen_at IS NULL OR seen_at < %s)", $pass['started'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); the date is prepared
		}
		$out = [ 'at' => time(), 'urls' => $pass['urls'], 'files' => $pass['read'], 'errors' => array_slice( $pass['errors'], 0, 10 ) ];
		MMI_Settings::set( self::COLLECTED, wp_json_encode( $out ) );
		MMI_Logger::info( 'Search Console: sitemap URLs collected for inspection', $out, 'integrations', 'MMI_GS_Inspections' );
		return $out;
	}

	/** "product" from product-sitemap3.xml, "product_cat" from product_cat-sitemap1.xml, "page" from wp-sitemap-posts-page-1.xml. */
	private static function kind_of( string $file ): string {
		$base = basename( (string) wp_parse_url( $file, PHP_URL_PATH ), '.xml' );
		if ( preg_match( '/^wp-sitemap-(?:posts|taxonomies)-([a-z0-9_-]+?)-\d+$/', $base, $m ) ) {
			return $m[1];
		}
		return sanitize_key( (string) preg_replace( '/-?sitemap\d*$/', '', $base ) ) ?: 'other';
	}

	/** The last finished sitemap read: [ at, urls, files, errors ], or [] before the first. */
	public static function collected(): array {
		$c = MMI_Settings::get( self::COLLECTED, '' );
		$c = is_string( $c ) ? json_decode( $c, true ) : $c;
		return is_array( $c ) ? $c : [];
	}

	/* ── Inspecting ──────────────────────────────────────────────────── */

	/** Inspections used today (Google's quota day, Pacific time), by every caller in this plugin. */
	public static function used_today(): int {
		$u = (array) MMI_Settings::get( self::USED, [] );
		return ( $u['day'] ?? '' ) === self::quota_day() ? (int) ( $u['n'] ?? 0 ) : 0;
	}

	/** Today's date on Google's quota clock (Pacific time). */
	private static function quota_day(): string {
		return ( new DateTime( 'now', new DateTimeZone( self::QUOTA_TZ ) ) )->format( 'Y-m-d' );
	}

	/** Adds $n inspections to today's count. */
	private static function count_use( int $n = 1 ): void {
		if ( $n > 0 ) {
			MMI_Settings::set( self::USED, [ 'day' => self::quota_day(), 'n' => self::used_today() + $n ] );
		}
	}

	/** One background run: the most overdue sitemap URLs, inside the run's time and the day's budget. */
	public static function run(): void {
		if ( get_transient( self::LOCK ) || ! MMI_GS_Google_Auth::gsc_connected() ) {
			return;
		}
		set_transient( self::LOCK, 1, self::LOCK_TTL );
		try {
			self::install();
			self::snapshot();
			$left = min( self::BATCH, (int) apply_filters( 'mmi_gs_inspection_budget', self::DAILY_BUDGET ) - self::used_today() );
			if ( $left <= 0 ) {
				return;
			}
			global $wpdb;
			$due = $wpdb->get_col( $wpdb->prepare(
				'SELECT url FROM ' . self::table() . ' WHERE in_sitemap = 1 AND (inspected_at IS NULL OR inspected_at < %s) ORDER BY inspected_at IS NOT NULL, inspected_at LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); the values are prepared
				gmdate( 'Y-m-d H:i:s', time() - self::RECHECK ),
				$left
			) );
			$until = microtime( true ) + self::RUN_SECONDS;
			foreach ( array_chunk( $due, self::PARALLEL ) as $round ) {
				if ( $until - microtime( true ) < self::ROUND_TIME ) {
					break;
				}
				$stop = false;
				foreach ( self::inspect_many( $round ) as $r ) {
					$stop = $stop || ( is_wp_error( $r ) && in_array( $r->get_error_code(), [ 'gsc_429', 'gsc_403', 'gsc_401', 'gsc_0' ], true ) );
				}
				if ( $stop ) {
					break; // quota, permission or network: the next run tries again
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Inspect one URL now and store what Google says. Returns the stored row, or a WP_Error
	 * (code gsc_{HTTP status}).
	 */
	public static function inspect( string $url ) {
		[ $code, $body ] = MMI_GS_Google_Auth::gsc_request( 'POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [ 'inspectionUrl' => $url, 'siteUrl' => MMI_GS_Google_Auth::gsc_site() ], 20 );
		if ( $code !== 0 ) {
			self::count_use();
		}
		if ( $code !== 200 ) {
			$msg = (string) ( $body['error']['message'] ?? 'HTTP ' . $code );
			MMI_Logger::warn( 'Search Console URL inspection failed', [ 'url' => $url, 'code' => $code, 'message' => $msg ], 'integrations', 'MMI_GS_Inspections' );
			return new WP_Error( 'gsc_' . $code, $msg );
		}
		return self::store( $url, (array) ( $body['inspectionResult'] ?? [] ) );
	}

	/**
	 * Inspect several URLs at once (Google answers each in about 6 seconds) and store each answer.
	 * Returns [ url => stored row | WP_Error ].
	 */
	public static function inspect_many( array $urls ): array {
		$cred  = MMI_GS_Google_Auth::gsc_credentials();
		$token = $cred ? MMI_GS_Google_Auth::token( $cred ) : new WP_Error( 'gsc_0', 'Search Console is not connected in Google Services.' );
		if ( is_wp_error( $token ) || ! class_exists( 'WpOrg\\Requests\\Requests' ) ) {
			$out = [];
			foreach ( $urls as $url ) {
				$out[ $url ] = is_wp_error( $token ) ? new WP_Error( 'gsc_0', $token->get_error_message() ) : self::inspect( $url );
			}
			return $out;
		}
		$requests = [];
		foreach ( array_values( $urls ) as $i => $url ) {
			if ( class_exists( 'MMI_API_Throttler' ) ) {
				MMI_API_Throttler::throttle( MMI_GS_Google_Auth::THROTTLE_KEY, MMI_GS_Google_Auth::THROTTLE );
			}
			$requests[ $i ] = [
				'url'     => 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
				'type'    => \WpOrg\Requests\Requests::POST,
				'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
				'data'    => wp_json_encode( [ 'inspectionUrl' => $url, 'siteUrl' => MMI_GS_Google_Auth::gsc_site() ] ),
			];
		}
		// audit-ok: 6 calls to Google (not this server), each throttled above; daily budget + 429 penalize
		$responses = \WpOrg\Requests\Requests::request_multiple( $requests, [ 'timeout' => self::TIMEOUT, 'connect_timeout' => 10 ] );
		$out       = [];
		$answered  = 0;
		foreach ( array_values( $urls ) as $i => $url ) {
			$res = $responses[ $i ] ?? null;
			if ( ! $res instanceof \WpOrg\Requests\Response ) {
				$out[ $url ] = new WP_Error( 'gsc_0', $res instanceof \Exception ? $res->getMessage() : 'No answer' );
				continue;
			}
			$answered++;
			$body = (array) json_decode( (string) $res->body, true );
			if ( (int) $res->status_code !== 200 ) {
				if ( (int) $res->status_code === 429 && class_exists( 'MMI_API_Throttler' ) && method_exists( 'MMI_API_Throttler', 'penalize' ) ) {
					MMI_API_Throttler::penalize( MMI_GS_Google_Auth::THROTTLE_KEY, (int) ( $res->headers['retry-after'] ?? 0 ) );
				}
				$msg = (string) ( $body['error']['message'] ?? 'HTTP ' . $res->status_code );
				MMI_Logger::warn( 'Search Console URL inspection failed', [ 'url' => $url, 'code' => (int) $res->status_code, 'message' => $msg ], 'integrations', 'MMI_GS_Inspections' );
				$out[ $url ] = new WP_Error( 'gsc_' . (int) $res->status_code, $msg );
				continue;
			}
			$out[ $url ] = self::store( $url, (array) ( $body['inspectionResult'] ?? [] ) );
		}
		self::count_use( $answered ); // one settings write for the round
		return $out;
	}

	/** Keep one inspection result (from any caller) as the URL's row. */
	public static function store( string $url, array $result ): array {
		self::install();
		global $wpdb;
		$s     = (array) ( $result['indexStatusResult'] ?? [] );
		$time  = static fn( $v ) => is_string( $v ) && $v !== '' ? gmdate( 'Y-m-d H:i:s', strtotime( $v ) ) : null;
		$state = static fn( $v ) => is_string( $v ) && substr( $v, -12 ) !== '_UNSPECIFIED' ? substr( $v, 0, 40 ) : ''; // Google's "no answer" values
		$row  = [
			'url_hash'         => md5( $url ),
			'url'              => mb_substr( $url, 0, 2048 ),
			'inspected_at'     => current_time( 'mysql', true ),
			'verdict'          => $state( $s['verdict'] ?? '' ),
			'coverage'         => mb_substr( (string) ( $s['coverageState'] ?? '' ), 0, 120 ),
			'indexing'         => $state( $s['indexingState'] ?? '' ),
			'page_fetch'       => $state( $s['pageFetchState'] ?? '' ),
			'robots'           => $state( $s['robotsTxtState'] ?? '' ),
			'crawled_as'       => $state( $s['crawledAs'] ?? '' ),
			'last_crawl'       => $time( $s['lastCrawlTime'] ?? '' ),
			'google_canonical' => mb_substr( (string) ( $s['googleCanonical'] ?? '' ), 0, 2048 ),
			'user_canonical'   => mb_substr( (string) ( $s['userCanonical'] ?? '' ), 0, 2048 ),
			'sitemaps'         => implode( "\n", (array) ( $s['sitemap'] ?? [] ) ),
			'referring'        => implode( "\n", array_slice( (array) ( $s['referringUrls'] ?? [] ), 0, 10 ) ),
			'rich'             => wp_json_encode( self::rich_summary( (array) ( $result['richResultsResult'] ?? [] ) ) ),
			'link'             => mb_substr( (string) ( $result['inspectionResultLink'] ?? '' ), 0, 512 ),
		];
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT url_hash FROM ' . self::table() . ' WHERE url_hash = %s', $row['url_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); the hash is prepared
		$ok = $existing
			? $wpdb->update( self::table(), $row, [ 'url_hash' => $row['url_hash'] ] )
			: $wpdb->insert( self::table(), $row + [ 'kind' => 'other', 'in_sitemap' => 0 ] );
		if ( $ok === false ) {
			MMI_Logger::error( 'Search Console inspection could not be stored', [ 'url' => $url, 'error' => $wpdb->last_error ], 'integrations', 'MMI_GS_Inspections' );
		}
		return $row;
	}

	/** Rich results as [ { type, items, errors: [message…], warnings: [message…] } ], one entry per type. */
	private static function rich_summary( array $rich ): array {
		$out = [];
		foreach ( (array) ( $rich['detectedItems'] ?? [] ) as $d ) {
			$type = (string) ( $d['richResultType'] ?? '' );
			$e    = [];
			$w    = [];
			foreach ( (array) ( $d['items'] ?? [] ) as $item ) {
				foreach ( (array) ( $item['issues'] ?? [] ) as $i ) {
					if ( ( $i['severity'] ?? '' ) === 'ERROR' ) {
						$e[] = (string) $i['issueMessage'];
					} else {
						$w[] = (string) ( $i['issueMessage'] ?? '' );
					}
				}
			}
			$out[] = [ 'type' => $type, 'items' => count( (array) ( $d['items'] ?? [] ) ), 'errors' => array_values( array_unique( $e ) ), 'warnings' => array_values( array_unique( array_filter( $w ) ) ) ];
		}
		return $out;
	}

	/* ── Totals the views read ───────────────────────────────────────── */

	/** Sitemap URLs: listed, inspected, and how many Google indexes. */
	public static function totals(): array {
		global $wpdb;
		$r = $wpdb->get_row( 'SELECT COUNT(*) listed, SUM(inspected_at IS NOT NULL) inspected, SUM(verdict = \'PASS\') indexed, MIN(inspected_at) oldest FROM ' . self::table() . ' WHERE in_sitemap = 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); no input values
		return [ 'listed' => (int) ( $r['listed'] ?? 0 ), 'inspected' => (int) ( $r['inspected'] ?? 0 ), 'indexed' => (int) ( $r['indexed'] ?? 0 ), 'oldest' => (string) ( $r['oldest'] ?? '' ) ];
	}

	/** Inspected sitemap URLs per coverage state: [ coverage => n ], most first. */
	public static function by_coverage(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT coverage, COUNT(*) n FROM ' . self::table() . ' WHERE in_sitemap = 1 AND inspected_at IS NOT NULL GROUP BY coverage ORDER BY n DESC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); no input values
		$out  = [];
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['coverage'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** What examples() can order by: a column key from the Pages list => its SQL. The canonical sorts as shown: blank when it is the page itself. */
	const EXAMPLE_ORDER = [
		'url'     => 'url',
		'crawled' => 'last_crawl',
		'canon'   => "IF(google_canonical = url, '', google_canonical)",
	];

	/** Inspected sitemap URLs in one coverage state. */
	public static function count_examples( string $coverage ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE in_sitemap = 1 AND inspected_at IS NOT NULL AND coverage = %s', $coverage ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); $coverage is prepared
	}

	/** One page of stored rows for one coverage state (sitemap URLs), in EXAMPLE_ORDER[$orderby] (else most recently crawled first). */
	public static function examples( string $coverage, int $limit, int $offset = 0, string $orderby = 'crawled', bool $desc = true ): array {
		global $wpdb;
		$order = ( self::EXAMPLE_ORDER[ $orderby ] ?? self::EXAMPLE_ORDER['crawled'] ) . ( $desc ? ' DESC' : ' ASC' );
		// audit-ok: $order is built only from EXAMPLE_ORDER's fixed SQL and ASC/DESC; the values are prepared
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, kind, last_crawl, inspected_at, google_canonical, user_canonical, referring, link FROM ' . self::table() . " WHERE in_sitemap = 1 AND inspected_at IS NOT NULL AND coverage = %s ORDER BY {$order}, url_hash LIMIT %d OFFSET %d", $coverage, $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); $order comes from EXAMPLE_ORDER and ASC/DESC; the values are prepared
	}

	/** Every inspected sitemap URL's rich results: [ [ url, last_crawl, rich[] ] ]. */
	public static function rich_rows(): array {
		global $wpdb;
		$out = [];
		foreach ( (array) $wpdb->get_results( 'SELECT url, last_crawl, rich FROM ' . self::table() . " WHERE in_sitemap = 1 AND rich IS NOT NULL AND rich NOT IN ('','[]')", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); no input values
			$rich = json_decode( (string) $r['rich'], true );
			if ( is_array( $rich ) && $rich ) {
				$out[] = [ 'url' => $r['url'], 'last_crawl' => (string) $r['last_crawl'], 'rich' => $rich ];
			}
		}
		return $out;
	}

	/** Inspected sitemap URLs with a rich result of $type (and $issue, when given): [ [ url, last_crawl ] ] in EXAMPLE_ORDER[$orderby]. SQL narrows and sorts; PHP confirms the exact match. */
	public static function rich_hits( string $type, string $issue, string $orderby = 'crawled', bool $desc = true ): array {
		global $wpdb;
		$order = ( self::EXAMPLE_ORDER[ $orderby ] ?? self::EXAMPLE_ORDER['crawled'] ) . ( $desc ? ' DESC' : ' ASC' );
		$where = $wpdb->prepare( 'rich LIKE %s', '%' . $wpdb->esc_like( '"type":' . wp_json_encode( $type ) ) . '%' );
		if ( $issue !== '' ) {
			$where .= $wpdb->prepare( ' AND rich LIKE %s', '%' . $wpdb->esc_like( wp_json_encode( $issue ) ) . '%' );
		}
		$out = [];
		// audit-ok: $order is built only from EXAMPLE_ORDER's fixed SQL and ASC/DESC; $where is prepared above
		foreach ( (array) $wpdb->get_results( 'SELECT url, last_crawl, rich FROM ' . self::table() . " WHERE in_sitemap = 1 AND {$where} ORDER BY {$order}, url_hash", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); $order comes from EXAMPLE_ORDER, $where was prepared above
			foreach ( (array) json_decode( (string) $r['rich'], true ) as $d ) {
				if ( ( $d['type'] ?? '' ) === $type && ( $issue === '' || in_array( $issue, array_merge( (array) ( $d['errors'] ?? [] ), (array) ( $d['warnings'] ?? [] ) ), true ) ) ) {
					$out[] = [ 'url' => (string) $r['url'], 'last_crawl' => (string) $r['last_crawl'] ];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Addresses whose last inspection found no page, a server error or a redirect, the ones a
	 * redirect or a repair can answer, those waiting to be inspected again included: [ { url, problem: missing|error|redirect, reason, crawled,
	 * inspected, in_sitemap, link } ]. "Soft 404" isn't one: the page is there, only thin.
	 */
	public static function address_issues( int $limit = 1000 ): array {
		global $wpdb;
		$problem = "CASE WHEN coverage LIKE '%%server error%%' THEN 'error' WHEN coverage LIKE '%%redirect%%' THEN 'redirect' WHEN coverage LIKE 'not found%%' THEN 'missing' END";
		return array_map( static fn( $r ) => [ 'in_sitemap' => (bool) $r['in_sitemap'] ] + $r, (array) $wpdb->get_results( $wpdb->prepare( "SELECT url, {$problem} AS problem, coverage AS reason, COALESCE(last_crawl,'') AS crawled, COALESCE(inspected_at,'') AS inspected, in_sitemap, link FROM " . self::table() . " WHERE coverage <> '' HAVING problem IS NOT NULL ORDER BY in_sitemap DESC, url_hash LIMIT %d", $limit ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed SQL and the table name; the limit is prepared
	}

	/** The stored row for one URL, or null. */
	public static function row( string $url ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE url_hash = %s', md5( $url ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); the hash is prepared
		return $r ?: null;
	}

	/** Indexed URLs whose canonical Google keeps on http://. */
	public static function http_canonicals(): array {
		global $wpdb;
		return (array) $wpdb->get_col( "SELECT google_canonical FROM " . self::table() . " WHERE in_sitemap = 1 AND google_canonical LIKE 'http://%' LIMIT 20" ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is self::table() (prefix plus a fixed name); no input values
	}

	/* ── History ─────────────────────────────────────────────────────── */

	/** Once a day, the day's count per coverage state, so the report can show a trend. */
	private static function snapshot(): void {
		$hist  = self::history();
		$today = wp_date( 'Y-m-d' );
		if ( isset( $hist[ $today ] ) ) {
			return;
		}
		$hist[ $today ] = self::by_coverage();
		ksort( $hist );
		$hist = array_slice( $hist, -self::HISTORY_DAYS, null, true );
		MMI_Settings::set( self::HISTORY, wp_json_encode( $hist ) ); // JSON string: no serialized arrays in wp_mmi
	}

	/** [ Y-m-d => [ coverage => n ] ], oldest first. */
	public static function history(): array {
		$h = MMI_Settings::get( self::HISTORY, '' );
		$h = is_string( $h ) ? json_decode( $h, true ) : $h;
		return is_array( $h ) ? $h : [];
	}
}
