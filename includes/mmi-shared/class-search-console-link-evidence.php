<?php
/**
 * Broken links: what Google and crawlers saw (built in changelog 2026-11-11.22).
 *
 * MMI SEO finds broken links on the pages and groups the 404s crawlers hit by
 * address shape. This class answers, through hooks only (never a call into
 * MMI SEO's classes, so each plugin stands alone):
 *
 *   - `mmi_google_link_evidence( null, $subject )` — per finding or shape:
 *       · who follows them, by crawler kind (AI crawlers, search engines, SEO
 *         tools, browsers), from the shape's own counts (`mmi_seo_404_shapes`);
 *       · whether Google's copy of a page with the links was crawled before or
 *         after the fix (URL Inspection, cached, asked in the background);
 *       · how many of these addresses Search Console's "Not found (404)" export
 *         lists, when one was imported on the Search Console tab;
 *       · before and after a fix: 404s a day before it and since.
 *   - `mmi_seo_broken_link_fixed` — records each fix with the shape's daily
 *     404s before it (like `mmi_gs_bot_changes` for Cloudflare changes).
 *   - Trend Watch: a fix whose shape's 404s haven't halved after 7 days is an
 *     alert (metric `links-<shape>`), with the next thing to try.
 *
 * @package MMI_Google_Services
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_GS_Link_Evidence {

	const FIXES        = 'mmi_gs_link_fixes';    // JSON list of { what, subject, shape, time, before }
	const INSPECTED    = 'mmi_gs_link_inspected'; // JSON { md5(url): { url, at, crawl, verdict, coverage, error } }
	const INSPECT_HOOK = 'mmi_gs_link_inspect';
	const AS_GROUP     = 'mmi-google-services';
	const INSPECT_TTL  = 3 * DAY_IN_SECONDS;
	const INSPECT_MAX  = 3;                       // pages asked about per change
	const WAIT_DAYS    = 7;                       // a fix has this long to halve its shape's 404s

	const AI     = '/ElevenLabs|GPTBot|ChatGPT|OAI-Search|ClaudeBot|Claude-|anthropic|Perplexity|Bytespider|CCBot|meta-external|meta-webindexer|facebookexternalhit|FacebookBot|Amazonbot|Reflectionbot|Diffbot|cohere|YouBot|GrokBot|xAI|ChatGLM|Timpibot|ImagesiftBot|PanguBot|Kangaroo|Ai2Bot|DuckAssist|MistralAI|Google-Extended|GoogleOther|RiverBot/i';
	const SEARCH = '/Googlebot|bingbot|Applebot|YandexBot|Baiduspider|DuckDuckBot|Slurp|Qwantbot|SeznamBot|PetalBot|Sogou|NaverBot|Yeti/i';
	const SEO    = '/AhrefsBot|SemrushBot|DotBot|MJ12bot|DataForSeoBot|BLEXBot|Screaming|serpstat|rogerbot|SEOkicks|Barkrowler|SiteAuditBot/i';

	/** Hooks the link-evidence filter, mmi-seo's fix and findings actions, and the background inspection. */
	public static function init(): void {
		static $done = false; // MMI SEO and MMI Google Services both call this
		if ( $done ) {
			return;
		}
		$done = true;
		add_filter( 'mmi_google_link_evidence', [ __CLASS__, 'evidence' ], 10, 2 );
		add_action( 'mmi_seo_broken_link_fixed', [ __CLASS__, 'record_fix' ], 10, 3 );
		add_action( 'mmi_seo_link_findings_changed', [ __CLASS__, 'findings_changed' ], 10, 1 );
		add_action( self::INSPECT_HOOK, [ __CLASS__, 'inspect_pages' ] );
	}

	/* ── Stored ───────────────────────────────────────────────────────── */

	/** A JSON setting decoded, or [] when unset or unreadable. */
	private static function json( string $key ): array {
		$v = MMI_Settings::get( $key, '' );
		$v = is_string( $v ) ? json_decode( $v, true ) : $v;
		return is_array( $v ) ? $v : [];
	}

	/** The recorded fixes, each with its shape's daily 404s before it. */
	public static function fixes(): array {
		return self::json( self::FIXES );
	}

	/* ── MMI SEO's shapes, through its filter ─────────────────────────── */

	/** MMI SEO's 404 shape rows (last 7 days), keyed by shape. */
	private static function shapes(): array {
		static $rows = null;
		if ( $rows === null ) {
			$rows = [];
			foreach ( (array) apply_filters( 'mmi_seo_404_shapes', [] ) as $row ) {
				if ( is_array( $row ) && isset( $row['shape'] ) ) {
					$rows[ (string) $row['shape'] ] = $row;
				}
			}
		}
		return $rows;
	}

	/** Average 404s a day for a shape over the full days before $time (up to 3), from its row. */
	private static function per_day_before( array $row, int $time ): float {
		$days = [];
		foreach ( (array) ( $row['days'] ?? [] ) as $day => $n ) {
			if ( strtotime( $day . ' 23:59:59 UTC' ) < $time ) {
				$days[ $day ] = (int) $n;
			}
		}
		krsort( $days );
		$days = array_slice( $days, 0, 3 );
		return $days ? array_sum( $days ) / count( $days ) : 0.0;
	}

	/** Average 404s a day for a shape over the full days after $time. */
	private static function per_day_after( array $row, int $time ): ?float {
		$days = [];
		foreach ( (array) ( $row['days'] ?? [] ) as $day => $n ) {
			$start = strtotime( $day . ' 00:00:00 UTC' );
			if ( $start > $time && $day < gmdate( 'Y-m-d' ) ) {
				$days[] = (int) $n;
			}
		}
		return $days ? array_sum( $days ) / count( $days ) : null;
	}

	/* ── Recording fixes ──────────────────────────────────────────────── */

	/**
	 * MMI SEO says a fix was made: 'link' (I fixed it, $subject = finding id), 'gone' or
	 * 'robots' ($subject = shape). Kept with the shape's 404s a day before it.
	 */
	public static function record_fix( $what, $subject, $time ): void {
		$what    = sanitize_key( (string) $what );
		$subject = sanitize_key( (string) $subject );
		$shape   = in_array( $subject, [ 'markup', 'tag', 'junk' ], true ) ? $subject : self::shape_of_finding( $subject );
		$row     = $shape !== '' ? ( self::shapes()[ $shape ] ?? [] ) : [];
		$fixes   = self::fixes();
		$fixes[] = [
			'what'    => $what,
			'subject' => $subject,
			'shape'   => $shape,
			'time'    => (int) $time,
			'before'  => round( self::per_day_before( $row, (int) $time ), 1 ),
		];
		MMI_Settings::set( self::FIXES, wp_json_encode( array_slice( $fixes, -50 ) ) );
		if ( $what === 'link' ) {
			self::queue_inspect();
		}
	}

	/** The 404 shape a link finding makes, from MMI SEO's findings filter. */
	private static function shape_of_finding( string $id ): string {
		foreach ( (array) apply_filters( 'mmi_seo_link_findings', [] ) as $f ) {
			if ( is_array( $f ) && ( $f['id'] ?? '' ) === $id ) {
				return in_array( $f['kind'] ?? '', [ 'markup', 'tag', 'junk' ], true ) ? (string) $f['kind'] : '';
			}
		}
		return '';
	}

	/** The newest fix for a shape or finding. */
	private static function last_fix( string $shape, string $finding = '' ): ?array {
		$found = null;
		foreach ( self::fixes() as $fix ) {
			if ( ( $shape !== '' && $fix['shape'] === $shape ) || ( $finding !== '' && $fix['subject'] === $finding ) ) {
				$found = ( ! $found || $fix['time'] > $found['time'] ) ? $fix : $found;
			}
		}
		return $found;
	}

	/* ── Google's copy of a page ──────────────────────────────────────── */

	/** Action mmi_seo_link_findings_changed: queue a background check of Google's copy of the pages with broken links. */
	public static function findings_changed( $findings ): void {
		self::queue_inspect();
	}

	/** Queues the URL Inspection job 30 seconds out, unless one is already queued. */
	private static function queue_inspect(): void {
		if ( ! MMI_GS_Google_Auth::job_queued( self::INSPECT_HOOK, self::AS_GROUP ) ) {
			MMI_GS_Google_Auth::job_single( time() + 30, self::INSPECT_HOOK, self::AS_GROUP );
		}
	}

	/** Ask Google about one page of each finding not asked in INSPECT_TTL (background job). */
	public static function inspect_pages(): void {
		if ( ! class_exists( 'MMI_GS_Google_Auth' ) || ! MMI_GS_Google_Auth::gsc_connected() || ! class_exists( 'MMI_GS_Inspections' ) ) {
			return;
		}
		$known = self::json( self::INSPECTED );
		$urls  = [];
		foreach ( (array) apply_filters( 'mmi_seo_link_findings', [] ) as $f ) {
			$page = (string) ( $f['pages'][0] ?? '' );
			if ( $page === '' || isset( $urls[ $page ] ) ) {
				continue;
			}
			$k = md5( $page );
			if ( isset( $known[ $k ] ) && time() - (int) $known[ $k ]['at'] < self::INSPECT_TTL && empty( $f['fixed_at'] ) ) {
				continue;
			}
			$urls[ $page ] = true;
			if ( count( $urls ) >= self::INSPECT_MAX ) {
				break;
			}
		}
		foreach ( MMI_GS_Inspections::inspect_many( array_keys( $urls ) ) as $url => $r ) {
			$known[ md5( $url ) ] = is_wp_error( $r )
				? [ 'url' => $url, 'at' => time(), 'crawl' => 0, 'verdict' => '', 'coverage' => '', 'error' => $r->get_error_message() ]
				: [ 'url' => $url, 'at' => time(), 'crawl' => ! empty( $r['last_crawl'] ) ? (int) strtotime( $r['last_crawl'] . ' UTC' ) : 0, 'verdict' => (string) ( $r['verdict'] ?? '' ), 'coverage' => (string) ( $r['coverage'] ?? '' ), 'error' => '' ];
		}
		uasort( $known, static fn( $a, $b ) => $b['at'] <=> $a['at'] );
		MMI_Settings::set( self::INSPECTED, wp_json_encode( array_slice( $known, 0, 50, true ) ) );
	}

	/** What Google said about a page: from this class's cache, else Search Console's sitemap inspections. */
	private static function google_copy( string $url ): ?array {
		$known = self::json( self::INSPECTED )[ md5( $url ) ] ?? null;
		if ( $known ) {
			return $known;
		}
		if ( class_exists( 'MMI_GS_Inspections' ) ) {
			$row = MMI_GS_Inspections::row( $url );
			if ( $row && ! empty( $row['inspected_at'] ) ) {
				return [ 'url' => $url, 'at' => (int) strtotime( $row['inspected_at'] . ' UTC' ), 'crawl' => ! empty( $row['last_crawl'] ) ? (int) strtotime( $row['last_crawl'] . ' UTC' ) : 0, 'verdict' => (string) $row['verdict'], 'coverage' => (string) $row['coverage'], 'error' => '' ];
			}
		}
		return null;
	}

	/* ── Search Console's own 404 list ────────────────────────────────── */

	/**
	 * Whether a URL from a Search Console export has a shape's form. Exports are stored
	 * cleaned (tags and %xx removed), so the patterns allow for that: "<a href=" can arrive
	 * as "ahref=".
	 */
	private static function url_is( string $shape, string $url ): bool {
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		switch ( $shape ) {
			case 'markup':
				return (bool) preg_match( '/<|>|&lt;|&quot;|%3C|\/a\s?href=|\/ahref=/i', $path . ( strpos( $url, '%3C' ) !== false ? '%3C' : '' ) );
			case 'tag':
				return (bool) preg_match( '/\{[^}\/]*\}|%7B|post_terms_|\/woo_[a-z_]+$/i', $url );
			case 'junk':
				return (bool) preg_match( '#/(?:null|undefined|NaN|Array)/?$#', $path );
		}
		return false;
	}

	/** { count, title, imported_at } from the newest imported report whose tables list 404s, or null. */
	private static function gsc_404s( string $shape ): ?array {
		if ( ! class_exists( 'MMI_GS_GSC_Import' ) ) {
			return null;
		}
		static $reports = null; // read and decoded once per request, however many shapes ask
		$reports        = $reports ?? MMI_GS_GSC_Import::reports();
		foreach ( $reports as $report ) {
			$about = strtolower( $report['title'] . ' ' . implode( ' ', array_map( 'strval', (array) $report['meta'] ) ) );
			if ( strpos( $about, '404' ) === false && strpos( $about, 'not found' ) === false ) {
				continue;
			}
			$n = 0;
			foreach ( (array) $report['files'] as $file ) {
				$col = array_search( 'URL', (array) ( $file['columns'] ?? [] ), true );
				if ( $col === false ) {
					continue;
				}
				foreach ( (array) $file['rows'] as $r ) {
					$n += self::url_is( $shape, (string) ( $r[ $col ] ?? '' ) ) ? 1 : 0;
				}
			}
			return [ 'count' => $n, 'title' => $report['title'], 'imported_at' => $report['imported_at'] ];
		}
		return null;
	}

	/* ── The answer ───────────────────────────────────────────────────── */

	/** Crawler kinds behind a shape's 404s: [ kind => [ share, names[] ] ], largest first. */
	public static function crawler_kinds( array $agents ): array {
		$total = max( 1, array_sum( $agents ) );
		$kinds = [];
		foreach ( $agents as $name => $n ) {
			$kind = preg_match( self::AI, $name ) ? 'ai' : ( preg_match( self::SEARCH, $name ) ? 'search' : ( preg_match( self::SEO, $name ) ? 'seo' : ( $name === 'Browser' ? 'browser' : 'other' ) ) );
			$kinds[ $kind ]['n']       = ( $kinds[ $kind ]['n'] ?? 0 ) + (int) $n;
			$kinds[ $kind ]['names'][] = $name;
		}
		uasort( $kinds, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
		foreach ( $kinds as $k => $v ) {
			$kinds[ $k ]['share'] = $v['n'] / $total;
		}
		return $kinds;
	}

	/** A crawler kind in words (AI crawlers, search engines …). */
	private static function kind_label( string $kind ): string {
		$labels = [
			'ai'      => __( 'AI crawlers', 'mmi-shared' ),
			'search'  => __( 'search engines', 'mmi-shared' ),
			'seo'     => __( 'SEO tools', 'mmi-shared' ),
			'browser' => __( 'browsers', 'mmi-shared' ),
			'other'   => __( 'other software', 'mmi-shared' ),
		];
		return $labels[ $kind ] ?? $kind;
	}

	/**
	 * Answers `mmi_google_link_evidence`.
	 *
	 * @param array|null $evidence
	 * @param array      $subject { type: finding|shape, id?, shape, example, pages[], fixed_at }
	 * @return array|null { lines: string[], alert?: string }
	 */
	public static function evidence( $evidence, $subject ) {
		if ( is_array( $evidence ) || ! is_array( $subject ) ) {
			return $evidence;
		}
		$shape  = (string) ( $subject['shape'] ?? '' );
		$row    = $shape !== '' ? ( self::shapes()[ $shape ] ?? null ) : null;
		$lines  = [];
		$alert  = '';
		$format = get_option( 'date_format' );

		// Who follows them.
		if ( $row && ! empty( $row['agents'] ) ) {
			$agents = (array) $row['agents'];
			$kinds  = self::crawler_kinds( $agents );
			$top    = array_key_first( $kinds );
			$name   = (string) array_key_first( $agents );
			$google = 0;
			foreach ( $agents as $a => $n ) {
				$google += stripos( (string) $a, 'Googlebot' ) !== false ? (int) $n : 0;
			}
			$lines[] = sprintf(
				/* translators: 1: crawler kind, 2: share, 3: biggest crawler, 4: its share */
				__( 'Followed mostly by %1$s: %2$s%%, the most %3$s with %4$s%%.', 'mmi-shared' ),
				self::kind_label( (string) $top ),
				number_format_i18n( 100 * $kinds[ $top ]['share'] ),
				$name,
				number_format_i18n( 100 * $agents[ $name ] / max( 1, array_sum( $agents ) ) )
			) . ' ' . ( $google
				/* translators: %s: count */
				? sprintf( _n( 'Googlebot asked for %s of them.', 'Googlebot asked for %s of them.', $google, 'mmi-shared' ), number_format_i18n( $google ) )
				: __( 'Googlebot hasn\'t asked for any.', 'mmi-shared' ) );
		}

		// Google's copy of a page with the links.
		$fix      = self::last_fix( $shape, (string) ( $subject['id'] ?? '' ) );
		$fixed_at = max( (int) ( $subject['fixed_at'] ?? 0 ), $fix ? (int) $fix['time'] : 0 );
		if ( ( $subject['type'] ?? '' ) === 'finding' && ! empty( $subject['pages'][0] ) ) {
			$page = (string) $subject['pages'][0];
			$copy = self::google_copy( $page );
			$path = (string) wp_parse_url( $page, PHP_URL_PATH ) ?: '/';
			if ( ! $copy ) {
				self::queue_inspect();
				/* translators: %s: page path */
				$lines[] = sprintf( __( 'Asking Google about %s…', 'mmi-shared' ), $path );
			} elseif ( $copy['error'] !== '' ) {
				/* translators: %s: error */
				$lines[] = sprintf( __( 'Google couldn\'t be asked: %s', 'mmi-shared' ), $copy['error'] );
			} elseif ( ! $copy['crawl'] ) {
				/* translators: %s: page path */
				$lines[] = sprintf( __( 'Google hasn\'t crawled %s, so its copy has none of these links.', 'mmi-shared' ), $path );
			} else {
				$lines[] = sprintf(
					/* translators: 1: page path, 2: date */
					__( 'Google last crawled %1$s on %2$s', 'mmi-shared' ),
					$path,
					wp_date( $format, $copy['crawl'] )
				) . ( $fixed_at
					? ( $copy['crawl'] < $fixed_at ? __( ', before the fix: its copy still has these links until it crawls again.', 'mmi-shared' ) : __( ', after the fix: its copy is clean.', 'mmi-shared' ) )
					: __( ': its copy has these links.', 'mmi-shared' ) );
			}
		}

		// Search Console's own 404 list.
		if ( $shape !== '' ) {
			$gsc = self::gsc_404s( $shape );
			if ( $gsc && $gsc['count'] ) {
				/* translators: 1: count, 2: report, 3: date */
				$lines[] = sprintf( __( 'Search Console lists %1$s of these in "%2$s" (imported %3$s).', 'mmi-shared' ), number_format_i18n( $gsc['count'] ), $gsc['title'], wp_date( $format, (int) strtotime( $gsc['imported_at'] . ' UTC' ) ) );
			} elseif ( $gsc ) {
				/* translators: %s: report */
				$lines[] = sprintf( __( 'Search Console\'s "%s" export lists none of these.', 'mmi-shared' ), $gsc['title'] );
			}
		}

		// Before and after the fix.
		if ( $fix && $row ) {
			$after = self::per_day_after( $row, (int) $fix['time'] );
			$days  = (int) floor( ( time() - (int) $fix['time'] ) / DAY_IN_SECONDS );
			if ( $after === null ) {
				/* translators: 1: date, 2: per day */
				$lines[] = sprintf( __( 'Fixed %1$s; %2$s a day before. The first full day after it is counted tomorrow.', 'mmi-shared' ), wp_date( $format, (int) $fix['time'] ), number_format_i18n( (float) $fix['before'], 1 ) );
			} else {
				/* translators: 1: date, 2: before per day, 3: after per day */
				$lines[] = sprintf( __( 'Fixed %1$s: %2$s 404s a day before, %3$s a day since.', 'mmi-shared' ), wp_date( $format, (int) $fix['time'] ), number_format_i18n( (float) $fix['before'], 1 ), number_format_i18n( $after, 1 ) );
				if ( $days >= self::WAIT_DAYS && (float) $fix['before'] > 0 && $after > (float) $fix['before'] / 2 ) {
					$alert = self::next_step( $shape );
				}
			}
		}

		return $lines ? [ 'lines' => $lines, 'alert' => $alert ] : null;
	}

	/** What to try when a shape's 404s haven't halved a week after its fix. */
	private static function next_step( string $shape ): string {
		$done = [];
		foreach ( self::fixes() as $fix ) {
			if ( $fix['shape'] === $shape ) {
				$done[ $fix['what'] ] = true;
			}
		}
		if ( empty( $done['gone'] ) ) {
			return __( 'Not halved after 7 days: answer these addresses with Gone (410).', 'mmi-shared' );
		}
		if ( empty( $done['robots'] ) ) {
			return __( 'Not halved after 7 days: add the robots.txt line.', 'mmi-shared' );
		}
		return __( 'Not halved after 7 days: the links may still be on a page; check links again, and purge the page cache.', 'mmi-shared' );
	}

	/** Trend Watch alerts: a fix whose shape's 404s haven't halved within WAIT_DAYS. */
	public static function alerts(): array {
		$out  = [];
		$seen = [];
		foreach ( array_reverse( self::fixes() ) as $fix ) {
			$shape = (string) $fix['shape'];
			if ( $shape === '' || isset( $seen[ $shape ] ) ) {
				continue;
			}
			$seen[ $shape ] = true;
			$row            = self::shapes()[ $shape ] ?? null;
			if ( ! $row || time() - (int) $fix['time'] < self::WAIT_DAYS * DAY_IN_SECONDS || (float) $fix['before'] <= 0 ) {
				continue;
			}
			$after = self::per_day_after( $row, (int) $fix['time'] );
			if ( $after === null || $after <= (float) $fix['before'] / 2 ) {
				continue;
			}
			$out[] = [
				'metric'  => 'links-' . $shape,
				'tone'    => 'warning',
				/* translators: %s: kind of address */
				'title'   => sprintf( __( 'Broken-link 404s haven\'t halved since the fix: %s', 'mmi-shared' ), (string) ( $row['label'] ?? $shape ) ),
				/* translators: 1: before, 2: after, 3: date */
				'body'    => sprintf( __( '%1$s a day before the fix on %3$s, %2$s a day since.', 'mmi-shared' ), number_format_i18n( (float) $fix['before'], 1 ), number_format_i18n( $after, 1 ), wp_date( get_option( 'date_format' ), (int) $fix['time'] ) ),
				'sig'     => 'links|' . $shape . '|' . (int) $fix['time'],
				'steps'   => [ self::next_step( $shape ) ],
				'actions' => [ [ 'label' => __( 'Broken links in MMI SEO', 'mmi-shared' ), 'href' => admin_url( 'admin.php?page=mmi-seo&tab=crawling#mmi-seo-404s' ) ] ],
			];
		}
		return $out;
	}
}
