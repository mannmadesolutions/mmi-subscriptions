<?php
/**
 * MMI_Email_Templates — shared HTML email design system (bundled/vendored copy).
 *
 * Its ~15 call sites across 6 plugins are all
 * `class_exists('MMI_Email_Templates')` guarded: without this class every
 * branded email silently falls back to plain text (or, for customer-facing
 * sends with no fallback, loses its styled body). The argument/return shapes
 * here are the ones every consumer uses (changelog 1.187.0).
 *
 * ── Two visual identities, deliberately ──────────────────────────────────
 * Reading every call site turned up a real design split, not an accident:
 *
 *   - render_alert(), render_daily_digest(), render_notice(), and the digest
 *     card/cell primitives are INTERNAL/OWNER-facing (failure alerts, the
 *     daily process digest, license-invalidation notices, cron-health
 *     warnings) — these use the MMI Suite's own brand tokens (green primary,
 *     etc.), because the recipient is the site owner looking at MMI's own
 *     admin tools, and every plugin's alert should look like it came from
 *     the same suite.
 *   - render_customer_notice() is CUSTOMER-facing (license trial/renewal
 *     mail, the XChange "your software is ready" email) — these deliberately
 *     read WooCommerce's own `woocommerce_email_*` options instead, so a
 *     customer sees the same brand identity their order-confirmation email
 *     already uses, not a visually distinct "MMI Suite" style. This was
 *     stated explicitly in every customer-notice call site's docblock
 *     ("render_customer_notice() ... so it matches WooCommerce's own email
 *     branding rather than a separate MMI Suite style") and is preserved
 *     here rather than "simplified" onto one shared palette.
 *
 * ── Three-layer token system (site-editable colors/logo/footer) ─────────
 * Per the design doc (`mmi-email-customization-layers` memory), tokens
 * resolve highest-priority first:
 *
 *   1. preview — request-scoped only, staged by either customizer's AJAX
 *      preview/test-send via set_preview_tokens(); never persisted.
 *   2. site    — MMI_Settings['mmi_email_site_tokens'], edited by the
 *      customer in MMI Email Customizer -> MMI Emails; only the diff from
 *      the published layer is stored, so it survives this file's own
 *      updates untouched.
 *   3. published — email-tokens-default.php (sibling file in this same
 *      directory), MMI's shipped defaults, written by the Email
 *      Customization tab's Ship action. See that file's own docblock.
 *
 * ── Sample registry ───────────────────────────────────────────────────────
 * get_samples() is a thin wrapper over the pre-existing
 * `mmi_email_customizer_samples` filter — every consuming plugin already
 * registers its own sample(s) through that filter (9 registrations found
 * live across 6 plugins), all already guarded with
 * `class_exists('MMI_Email_Templates')`. This class deliberately has zero
 * hardcoded knowledge of any specific plugin's email types — exactly the
 * extensibility the mmi-email-customizer doc comment described ("a new
 * plugin's email shows up here with no change to this file").
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source
 * (mmi-admin/lib/mmi-shared/) and re-sync (sync-to-plugins.sh) to every
 * plugin that bundles it. See ADR-0006.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_Email_Templates {

	const SITE_TOKENS_SETTING = 'mmi_email_site_tokens';

	/** Request-scoped preview override layer. Null = not staged. */
	private static ?array $preview_tokens = null;

	/**
	 * Cached published (shipped-default) token layer. Deliberately a plain
	 * private static property (not a method-local static) — mmi-admin's
	 * Email Customization "Ship" workflow resets this via ReflectionProperty
	 * after rewriting the defaults file mid-request, so a later call in the
	 * same request re-reads instead of serving a stale cache.
	 */
	private static ?array $published_tokens = null;

	/* ── Token system ────────────────────────────────────────────────────── */

	/**
	 * Hardcoded last-resort defaults — used only if email-tokens-default.php
	 * is ever missing or returns something malformed, so a broken/missing
	 * defaults file degrades to "usable suite colors" rather than empty
	 * strings or a fatal array-key error.
	 */
	private static function fallback_tokens(): array {
		return array(
			'primary'            => '#45852C',
			'accent'             => '#72aee6',
			'neutral'            => '#646970',
			'text_dark'          => '#1d2327',
			'danger'             => '#d63638',
			'danger_bg'          => '#f8d7da',
			'warning'            => '#dba617',
			'warning_bg'         => '#fff3cd',
			'bg_panel'           => '#f8f9fa',
			'border'             => '#e5e5e5',
			'logo_url'           => '',
			'footer_text'        => '',
			'digest_footer_text' => '',
		);
	}

	/** The shipped-default layer — loaded once per request, cached. */
	public static function published_tokens(): array {
		if ( self::$published_tokens === null ) {
			$file   = __DIR__ . '/email-tokens-default.php';
			$loaded = is_file( $file ) ? include $file : null;
			self::$published_tokens = is_array( $loaded )
				? array_merge( self::fallback_tokens(), $loaded )
				: self::fallback_tokens();
		}
		return self::$published_tokens;
	}

	/** This site's saved overrides only (diff from published) — not merged with defaults. */
	public static function site_tokens(): array {
		if ( ! class_exists( 'MMI_Settings' ) ) {
			return array();
		}
		$tokens = MMI_Settings::get( self::SITE_TOKENS_SETTING, array() );
		return is_array( $tokens ) ? $tokens : array();
	}

	/** True when this site has saved any override of the published tokens. */
	public static function has_site_tokens(): bool {
		return ! empty( self::site_tokens() );
	}

	/**
	 * Persist a site override set, storing only values that actually differ
	 * from the published default — so a future change to the shipped default
	 * (a new email-tokens-default.php) is inherited by any token this site
	 * never touched, instead of being permanently pinned to whatever the
	 * default happened to be the day this was first saved.
	 */
	public static function set_site_tokens( array $tokens ): void {
		if ( ! class_exists( 'MMI_Settings' ) ) {
			return;
		}
		$published = self::published_tokens();
		$diff      = array();
		foreach ( $tokens as $key => $value ) {
			if ( ! array_key_exists( $key, $published ) || (string) $published[ $key ] !== (string) $value ) {
				$diff[ $key ] = $value;
			}
		}
		MMI_Settings::set( self::SITE_TOKENS_SETTING, $diff );
	}

	/** Drops every site override, so the published defaults apply again. */
	public static function clear_site_tokens(): void {
		if ( class_exists( 'MMI_Settings' ) ) {
			MMI_Settings::delete( self::SITE_TOKENS_SETTING );
		}
	}

	/** Request-scoped-only staging for live preview / test-send — never persisted. */
	public static function set_preview_tokens( array $tokens ): void {
		self::$preview_tokens = $tokens;
	}

	/** Ends the preview staging for the rest of the request. */
	public static function clear_preview_tokens(): void {
		self::$preview_tokens = null;
	}

	/** Fully resolved token map: published, with site overrides, with preview staged on top. */
	public static function effective_tokens(): array {
		$tokens = array_merge( self::published_tokens(), self::site_tokens() );
		if ( self::$preview_tokens !== null ) {
			$tokens = array_merge( $tokens, self::$preview_tokens );
		}
		return $tokens;
	}

	/** A single resolved token value (a color, in almost every call site). */
	public static function token( string $name ): string {
		$tokens = self::effective_tokens();
		if ( isset( $tokens[ $name ] ) && $tokens[ $name ] !== '' ) {
			return (string) $tokens[ $name ];
		}
		$fallback = self::fallback_tokens();
		return $fallback[ $name ] ?? '#000000';
	}

	/**
	 * Preview-highlighting attribute only — NOT a CSS custom property.
	 *
	 * AGENTS.md's Styling & CSS Architecture rule requires dynamic values to
	 * flow through CSS custom properties, never literal inline styles — but
	 * email HTML is the documented exception (see this file's own docblock):
	 * most email clients don't reliably support `var()`, so every render
	 * method below inlines resolved hex values directly. What every call
	 * site actually wants from data_attr() is a plain `data-mmi-token="..."`
	 * marker consumed client-side, in the browser, by
	 * mmi-email-customizer/assets/js/mmi-emails.js's field-highlight and
	 * usage-badge logic (`$doc.find('[data-mmi-token]')` /
	 * `.split(' ')` on the attribute value) — it never reaches a real sent
	 * email's rendering, only the customizer's own preview iframe.
	 *
	 * @param string[] $keys Token names this element's styling depends on.
	 * @return string Leading-space HTML attribute fragment, e.g. ` data-mmi-token="bg_panel border"`.
	 */
	public static function data_attr( array $keys ): string {
		$keys = array_filter( array_map( 'sanitize_key', $keys ) );
		if ( empty( $keys ) ) {
			return '';
		}
		return ' data-mmi-token="' . esc_attr( implode( ' ', $keys ) ) . '"';
	}

	/**
	 * Editable-token schema, grouped for the editor UI.
	 *
	 * @param bool $include_site_only False excludes tokens meaningful only at
	 *   the per-site layer (currently just the logo) — used by mmi-admin's
	 *   staff "published defaults" editor, since a shipped logo default would
	 *   push MannMade's own logo onto every customer site.
	 */
	public static function field_schema( bool $include_site_only = true ): array {
		$schema = array(
			'Brand Colors'  => array(
				'primary'    => array( 'type' => 'color', 'label' => 'Primary / Success' ),
				'accent'     => array( 'type' => 'color', 'label' => 'Accent' ),
				'neutral'    => array( 'type' => 'color', 'label' => 'Neutral' ),
				'text_dark'  => array( 'type' => 'color', 'label' => 'Body Text' ),
			),
			'Status Colors' => array(
				'danger'     => array( 'type' => 'color', 'label' => 'Danger' ),
				'danger_bg'  => array( 'type' => 'color', 'label' => 'Danger Background' ),
				'warning'    => array( 'type' => 'color', 'label' => 'Warning' ),
				'warning_bg' => array( 'type' => 'color', 'label' => 'Warning Background' ),
			),
			'Layout'        => array(
				'bg_panel'   => array( 'type' => 'color', 'label' => 'Panel Background' ),
				'border'     => array( 'type' => 'color', 'label' => 'Border' ),
			),
			'Branding'      => array(
				'logo_url'           => array( 'type' => 'image', 'label' => 'Email Logo', 'site_only' => true ),
				'footer_text'        => array( 'type' => 'textarea', 'label' => 'Footer Text (all emails)' ),
				'digest_footer_text' => array( 'type' => 'textarea', 'label' => 'Footer Text (daily digest only)' ),
			),
		);

		if ( $include_site_only ) {
			return $schema;
		}

		foreach ( $schema as $group => $fields ) {
			foreach ( $fields as $key => $meta ) {
				if ( ! empty( $meta['site_only'] ) ) {
					unset( $schema[ $group ][ $key ] );
				}
			}
			if ( empty( $schema[ $group ] ) ) {
				unset( $schema[ $group ] );
			}
		}
		return $schema;
	}

	/** Sanitize a posted token map down to known keys, validated per field type. */
	public static function sanitize_tokens( array $raw, bool $include_site_only = true ): array {
		$flat = array();
		foreach ( self::field_schema( $include_site_only ) as $fields ) {
			foreach ( $fields as $key => $meta ) {
				$flat[ $key ] = $meta['type'];
			}
		}

		$clean = array();
		foreach ( $flat as $key => $type ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$value = $raw[ $key ];
			switch ( $type ) {
				case 'color':
					$value = is_string( $value ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? $value : '';
					break;
				case 'image':
					$value = esc_url_raw( (string) $value );
					break;
				case 'textarea':
					$value = wp_kses_post( (string) $value );
					break;
				case 'number':
					$value = (string) absint( $value );
					break;
				default:
					$value = sanitize_text_field( (string) $value );
			}
			$clean[ $key ] = $value;
		}
		return $clean;
	}

	/** Resolve the footer text a template should actually print. */
	private static function resolve_footer( string $caller_footer, string $site_name, ?string $specific_key = null ): string {
		$tokens = self::effective_tokens();
		$footer = $caller_footer;

		if ( ! empty( $tokens['footer_text'] ) ) {
			$footer = $tokens['footer_text'];
		}
		if ( $specific_key !== null && ! empty( $tokens[ $specific_key ] ) ) {
			$footer = $tokens[ $specific_key ];
		}

		return str_replace( '{site_name}', $site_name, $footer );
	}

	/* ── Sample registry ─────────────────────────────────────────────────── */

	/**
	 * Every registered [{id, group, label, render:closure}] — collected via
	 * the pre-existing `mmi_email_customizer_samples` filter every consuming
	 * plugin already hooks into. Not cached: samples' render closures often
	 * close over live option values, and this is only ever called from an
	 * admin-only preview/editor request, never a hot path.
	 */
	public static function get_samples(): array {
		return (array) apply_filters( 'mmi_email_customizer_samples', array() );
	}

	/** Grouped for an <optgroup> picker: [ group label => [ id => label ] ]. */
	public static function get_sample_groups(): array {
		$groups = array();
		foreach ( self::get_samples() as $sample ) {
			if ( empty( $sample['id'] ) ) {
				continue;
			}
			$group = $sample['group'] ?? 'Other';
			$groups[ $group ][ $sample['id'] ] = $sample['label'] ?? $sample['id'];
		}
		return $groups;
	}

	/** A registered sample's label, or the id itself when none has it. */
	public static function sample_label( string $id ): string {
		foreach ( self::get_samples() as $sample ) {
			if ( ( $sample['id'] ?? '' ) === $id ) {
				return $sample['label'] ?? $id;
			}
		}
		return $id;
	}

	/** A registered sample's email HTML, or a short "No sample registered" note. */
	public static function render_sample( string $id ): string {
		foreach ( self::get_samples() as $sample ) {
			if ( ( $sample['id'] ?? '' ) === $id && isset( $sample['render'] ) && is_callable( $sample['render'] ) ) {
				return (string) call_user_func( $sample['render'] );
			}
		}
		return '<p style="padding:24px;font-family:sans-serif;color:#767676;">No sample registered for "' . esc_html( $id ) . '".</p>';
	}

	/* ── Shared HTML scaffolding (internal/owner-facing frame) ──────────── */

	/**
	 * The outer envelope every internal/owner-facing template (render_alert,
	 * render_daily_digest, render_notice) shares: gray page background,
	 * centered white content column, optional logo, colored top status bar,
	 * inner content, footer. Table-based, inline-styled — no external
	 * stylesheet, matches the pattern already embedded inline in
	 * class-pipeline-cron.php's pre-existing fallback/alert HTML.
	 */
	private static function frame_html( string $inner_html, string $status_color, string $footer_text ): string {
		$logo_url = self::token( 'logo_url' );
		$bg_panel = self::token( 'bg_panel' );
		$border   = self::token( 'border' );

		$logo_html = $logo_url !== ''
			? '<tr><td style="padding:24px 32px 0;text-align:center;">'
				. '<img src="' . esc_url( $logo_url ) . '" alt="" style="max-height:48px;max-width:220px;">'
				. '</td></tr>'
			: '';

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"></head>'
			. '<body style="margin:0;padding:0;background:' . esc_attr( $bg_panel ) . ';font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . esc_attr( $bg_panel ) . ';padding:24px 12px;">'
			. '<tr><td align="center">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border:1px solid ' . esc_attr( $border ) . ';border-radius:8px;overflow:hidden;">'
			. $logo_html
			. '<tr><td style="height:6px;background:' . esc_attr( $status_color ) . ';font-size:0;line-height:0;">&nbsp;</td></tr>'
			. '<tr><td style="padding:28px 32px;">' . $inner_html . '</td></tr>'
			. '<tr><td style="padding:16px 32px 24px;border-top:1px solid ' . esc_attr( $border ) . ';">'
			. '<p style="margin:0;font-size:12px;line-height:1.5;color:#767676;">' . wp_kses_post( $footer_text ) . '</p>'
			. '</td></tr>'
			. '</table>'
			. '</td></tr>'
			. '</table>'
			. '</body></html>';
	}

	/** A table-based button for email clients, or '' when the URL or label is empty. */
	private static function cta_button_html( string $url, string $label, string $color ): string {
		if ( $url === '' || $label === '' ) {
			return '';
		}
		return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:20px 0 4px;">'
			. '<tr><td style="border-radius:6px;background:' . esc_attr( $color ) . ';">'
			. '<a href="' . esc_url( $url ) . '" style="display:inline-block;padding:11px 22px;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;border-radius:6px;">'
			. wp_kses_post( $label ) . '</a>'
			. '</td></tr></table>';
	}

	/* ── render_alert() — full incident/status report ────────────────────── */

	/**
	 * @param array $args {
	 *   site_name?, headline, status_color, status_label, completed_at,
	 *   duration, summary_stats: [{label, value, highlight?}], dashboard_url,
	 *   cta_label, footer_text?, detail_table_header?, detail_table_rows?
	 *   (both raw <tr>...</tr> HTML, appended into a detail <table> when either is set)
	 * }
	 */
	public static function render_alert( array $args ): string {
		$site_name     = (string) ( $args['site_name'] ?? get_bloginfo( 'name' ) );
		$headline      = (string) ( $args['headline'] ?? '' );
		$status_color  = (string) ( $args['status_color'] ?? self::token( 'primary' ) );
		$status_label  = (string) ( $args['status_label'] ?? '' );
		$completed_at  = (string) ( $args['completed_at'] ?? '' );
		$duration      = (string) ( $args['duration'] ?? '' );
		$summary_stats = (array) ( $args['summary_stats'] ?? array() );
		$dashboard_url = (string) ( $args['dashboard_url'] ?? admin_url() );
		$cta_label     = (string) ( $args['cta_label'] ?? 'View Dashboard &rarr;' );
		$detail_header = (string) ( $args['detail_table_header'] ?? '' );
		$detail_rows   = (string) ( $args['detail_table_rows'] ?? '' );
		$footer_text   = self::resolve_footer( (string) ( $args['footer_text'] ?? "Sent by the MMI Suite on {$site_name}." ), $site_name );

		$text_dark = self::token( 'text_dark' );
		$border    = self::token( 'border' );

		$stats_html = '';
		$total      = count( $summary_stats );
		$i          = 0;
		foreach ( $summary_stats as $stat ) {
			$i++;
			$color        = ! empty( $stat['highlight'] ) ? self::token( 'danger' ) : $text_dark;
			$border_style = $i < $total ? 'border-right:1px solid ' . esc_attr( $border ) . ';' : '';
			$stats_html  .= '<td style="padding:14px 8px;text-align:center;' . $border_style . '">'
				. '<div style="font-size:19px;font-weight:700;color:' . esc_attr( $color ) . ';">' . esc_html( (string) ( $stat['value'] ?? '' ) ) . '</div>'
				. '<div style="font-size:10px;text-transform:uppercase;letter-spacing:.04em;color:#767676;margin-top:3px;">' . esc_html( (string) ( $stat['label'] ?? '' ) ) . '</div>'
				. '</td>';
		}

		$meta_html = '';
		if ( $completed_at !== '' || $duration !== '' ) {
			$bits = array_filter( array(
				$completed_at !== '' ? 'Completed: ' . esc_html( $completed_at ) : '',
				$duration !== '' ? 'Duration: ' . esc_html( $duration ) : '',
			) );
			$meta_html = '<p style="margin:4px 0 16px;font-size:12px;color:#767676;">' . implode( ' &bull; ', $bits ) . '</p>';
		}

		$detail_html = '';
		if ( $detail_header !== '' || $detail_rows !== '' ) {
			$detail_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:18px;border:1px solid ' . esc_attr( $border ) . ';border-radius:6px;overflow:hidden;">'
				. $detail_header . $detail_rows . '</table>';
		}

		$inner = '<h1 style="margin:0 0 6px;font-size:19px;color:' . esc_attr( $text_dark ) . ';">' . esc_html( $headline ) . '</h1>'
			. '<p style="margin:0 0 10px;font-size:13px;font-weight:700;color:' . esc_attr( $status_color ) . ';text-transform:uppercase;letter-spacing:.03em;">' . esc_html( $status_label ) . '</p>'
			. $meta_html
			. ( $stats_html !== '' ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . esc_attr( $border ) . ';border-radius:6px;"><tr>' . $stats_html . '</tr></table>' : '' )
			. $detail_html
			. self::cta_button_html( $dashboard_url, $cta_label, self::token( 'primary' ) );

		return self::frame_html( $inner, $status_color, $footer_text );
	}

	/* ── render_notice() — lightweight single-box internal notice ───────── */

	/**
	 * @param array $args { site_name?, headline, body_html, status_color?,
	 *   cta_url?, cta_label?, footer_text? }
	 */
	public static function render_notice( array $args ): string {
		$site_name    = (string) ( $args['site_name'] ?? get_bloginfo( 'name' ) );
		$headline     = (string) ( $args['headline'] ?? '' );
		$body_html    = (string) ( $args['body_html'] ?? '' );
		$status_color = (string) ( $args['status_color'] ?? self::token( 'primary' ) );
		$cta_url      = (string) ( $args['cta_url'] ?? '' );
		$cta_label    = (string) ( $args['cta_label'] ?? '' );
		$footer_text  = self::resolve_footer( (string) ( $args['footer_text'] ?? "Sent by the MMI Suite on {$site_name}." ), $site_name );

		$inner = '<h1 style="margin:0 0 14px;font-size:19px;color:' . esc_attr( self::token( 'text_dark' ) ) . ';">' . esc_html( $headline ) . '</h1>'
			. '<div style="font-size:14px;line-height:1.6;color:' . esc_attr( self::token( 'text_dark' ) ) . ';">' . wp_kses_post( $body_html ) . '</div>'
			. self::cta_button_html( $cta_url, $cta_label, self::token( 'primary' ) );

		return self::frame_html( $inner, $status_color, $footer_text );
	}

	/* ── Daily digest primitives ─────────────────────────────────────────── */

	/** One big-number cell of the digest's top row, with a right border unless it's the last. */
	public static function render_hero_cell( string $value, string $label, ?string $color = null, bool $has_border = true ): string {
		$color        = $color ?? self::token( 'text_dark' );
		$border_style = $has_border ? 'border-right:1px solid ' . esc_attr( self::token( 'border' ) ) . ';' : '';
		return '<td style="padding:16px 8px;text-align:center;' . $border_style . '">'
			. '<div style="font-size:24px;font-weight:700;color:' . esc_attr( $color ) . ';">' . esc_html( $value ) . '</div>'
			. '<div style="font-size:10px;text-transform:uppercase;letter-spacing:.04em;color:#767676;margin-top:4px;">' . esc_html( $label ) . '</div>'
			. '</td>';
	}

	/** One small stat cell in a process card's row (see render_process_card()). */
	public static function render_card_stat_cell( string $value, string $label, ?string $color = null, bool $has_border = true ): string {
		$color        = $color ?? self::token( 'text_dark' );
		$border_style = $has_border ? 'border-right:1px solid ' . esc_attr( self::token( 'border' ) ) . ';' : '';
		return '<td style="padding:10px 6px;text-align:center;' . $border_style . '">'
			. '<div style="font-size:15px;font-weight:700;color:' . esc_attr( $color ) . ';">' . esc_html( $value ) . '</div>'
			. '<div style="font-size:9px;text-transform:uppercase;letter-spacing:.03em;color:#767676;margin-top:2px;">' . esc_html( $label ) . '</div>'
			. '</td>';
	}

	/** The muted full-width "✓ $text" row a process card can carry (its $stable_row_html). */
	public static function render_stable_banner( string $text ): string {
		$bg_panel = self::token( 'bg_panel' );
		return '<tr><td colspan="12" style="padding:6px 12px;font-size:11px;color:#767676;background:' . esc_attr( $bg_panel ) . ';">'
			. '&#10003; ' . wp_kses_post( $text ) . '</td></tr>';
	}

	/**
	 * One process card — a colored-accent block with a header (label + status
	 * badge), an optional subtitle/time range, an optional "stable" banner
	 * row, and a row of stat cells (built by render_card_stat_cell()).
	 */
	public static function render_process_card( string $color, string $label, string $badge, string $time_range, string $stable_row_html, string $cells_html ): string {
		$border = self::token( 'border' );
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:14px;border:1px solid ' . esc_attr( $border ) . ';border-left:4px solid ' . esc_attr( $color ) . ';border-radius:6px;overflow:hidden;">'
			. '<tr><td style="padding:12px 14px 6px;">'
			. '<span style="font-size:14px;font-weight:700;color:' . esc_attr( self::token( 'text_dark' ) ) . ';">' . esc_html( $label ) . '</span>'
			. '&nbsp;&nbsp;<span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:' . esc_attr( $color ) . ';">' . esc_html( $badge ) . '</span>'
			. ( $time_range !== '' ? '<div style="font-size:11px;color:#767676;margin-top:2px;">' . esc_html( $time_range ) . '</div>' : '' )
			. '</td></tr>'
			. $stable_row_html
			. '<tr>' . $cells_html . '</tr>'
			. '</table>';
	}

	/**
	 * A compact table card for a "family" of related processes (e.g. several
	 * per-supplier Data Fetch runs), instead of repeating a full card per member.
	 *
	 * @param string[] $columns Column header labels.
	 * @param array    $rows    [{cells: [colLabel => string|{value,color}]}]
	 */
	public static function render_process_table_card( string $color, string $family_label, string $badge, array $columns, array $rows ): string {
		$border    = self::token( 'border' );
		$text_dark = self::token( 'text_dark' );

		$head = '';
		foreach ( $columns as $col ) {
			$head .= '<th style="padding:6px 8px;text-align:left;font-size:10px;text-transform:uppercase;letter-spacing:.03em;color:#767676;border-bottom:1px solid ' . esc_attr( $border ) . ';">' . esc_html( $col ) . '</th>';
		}

		$body = '';
		foreach ( $rows as $row ) {
			$body .= '<tr>';
			foreach ( $columns as $col ) {
				$cell = $row['cells'][ $col ] ?? '';
				if ( is_array( $cell ) ) {
					$value = esc_html( (string) ( $cell['value'] ?? '' ) );
					$color_cell = esc_attr( $cell['color'] ?? $text_dark );
					$body .= '<td style="padding:6px 8px;font-size:12px;color:' . $color_cell . ';border-bottom:1px solid ' . esc_attr( $border ) . ';">' . $value . '</td>';
				} else {
					$body .= '<td style="padding:6px 8px;font-size:12px;color:' . esc_attr( $text_dark ) . ';border-bottom:1px solid ' . esc_attr( $border ) . ';">' . esc_html( (string) $cell ) . '</td>';
				}
			}
			$body .= '</tr>';
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:14px;border:1px solid ' . esc_attr( $border ) . ';border-left:4px solid ' . esc_attr( $color ) . ';border-radius:6px;overflow:hidden;">'
			. '<tr><td style="padding:12px 14px 8px;">'
			. '<span style="font-size:14px;font-weight:700;color:' . esc_attr( $text_dark ) . ';">' . esc_html( $family_label ) . '</span>'
			. '&nbsp;&nbsp;<span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:' . esc_attr( $color ) . ';">' . esc_html( $badge ) . '</span>'
			. '</td></tr>'
			. '<tr><td style="padding:0 14px 12px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $head . '</tr>' . $body . '</table>'
			. '</td></tr>'
			. '</table>';
	}

	/**
	 * @param array $args { site_name?, today, hero_cells (raw <td>s), process_cards
	 *   (raw card blocks), dashboard_url, cta_label, footer_text? }
	 */
	public static function render_daily_digest( array $args ): string {
		$site_name     = (string) ( $args['site_name'] ?? get_bloginfo( 'name' ) );
		$today         = (string) ( $args['today'] ?? '' );
		$hero_cells    = (string) ( $args['hero_cells'] ?? '' );
		$process_cards = (string) ( $args['process_cards'] ?? '' );
		$dashboard_url = (string) ( $args['dashboard_url'] ?? admin_url() );
		$cta_label     = (string) ( $args['cta_label'] ?? 'View Dashboard &rarr;' );
		$footer_text   = self::resolve_footer(
			(string) ( $args['footer_text'] ?? "Sent daily by the MMI Suite on {$site_name}." ),
			$site_name,
			'digest_footer_text'
		);

		$border = self::token( 'border' );

		$inner = '<h1 style="margin:0 0 2px;font-size:19px;color:' . esc_attr( self::token( 'text_dark' ) ) . ';">Daily Digest</h1>'
			. '<p style="margin:0 0 16px;font-size:12px;color:#767676;">' . esc_html( $today ) . '</p>'
			. ( $hero_cells !== '' ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:18px;border:1px solid ' . esc_attr( $border ) . ';border-radius:6px;"><tr>' . $hero_cells . '</tr></table>' : '' )
			. $process_cards
			. self::cta_button_html( $dashboard_url, $cta_label, self::token( 'primary' ) );

		return self::frame_html( $inner, self::token( 'primary' ), $footer_text );
	}

	/* ── render_summary() — the notifications dashboard as an email ─────── */

	/**
	 * MMI_Notifications' daily summary and urgent mail. Mirrors the dashboard:
	 * count tiles, "Needs attention" cards, "Recent activity" rows, a button
	 * to the dashboard. Every value arrives as plain text and is escaped here.
	 *
	 * @param array $args {
	 *   headline, date, urgent (bool), dashboard_url,
	 *   tiles:    [{value, label, tone: ''|'danger'|'warning'}],
	 *   problems: [{severity, source, title, body, url, meta, is_new}],
	 *   activity: [{when, source, title, body, url, solved}]
	 * }
	 */
	public static function render_summary( array $args ): string {
		$text_dark = self::token( 'text_dark' );
		$border    = self::token( 'border' );
		$danger    = self::token( 'danger' );
		$warning   = '#b45309';
		$muted     = '#767676';
		$urgent    = ! empty( $args['urgent'] );
		$tone      = array( 'danger' => $danger, 'warning' => $warning );

		$tiles = (array) ( $args['tiles'] ?? array() );
		$cells = '';
		foreach ( array_values( $tiles ) as $i => $tile ) {
			$cells .= self::render_hero_cell(
				number_format_i18n( (int) ( $tile['value'] ?? 0 ) ),
				(string) ( $tile['label'] ?? '' ),
				$tone[ $tile['tone'] ?? '' ] ?? null,
				$i < count( $tiles ) - 1
			);
		}

		// Long reports are cut at 10 lines; the dashboard shows the rest.
		$para = static function ( string $body, string $color ): string {
			if ( trim( $body ) === '' ) {
				return '';
			}
			$max   = 10;
			$lines = explode( "\n", trim( $body ) );
			$more  = count( $lines ) > $max;
			$body  = implode( "\n", array_slice( $lines, 0, $max ) );
			$out   = '';
			foreach ( preg_split( "/\n\s*\n/", trim( $body ) ) as $p ) {
				$out .= '<p style="margin:4px 0 0;font-size:13px;line-height:1.5;color:' . esc_attr( $color ) . ';">' . nl2br( esc_html( $p ) ) . '</p>';
			}
			if ( $more ) {
				$out .= '<p style="margin:4px 0 0;font-size:12px;font-style:italic;color:#767676;">' . esc_html__( 'More on the dashboard.', 'mmi-shared' ) . '</p>';
			}
			return $out;
		};

		$problems = (array) ( $args['problems'] ?? array() );
		$attn     = '';
		foreach ( $problems as $p ) {
			$is_critical = ( $p['severity'] ?? '' ) === 'critical';
			$color       = $is_critical ? $danger : $warning;
			$label       = $is_critical ? __( 'Critical', 'mmi-shared' ) : __( 'Warning', 'mmi-shared' );
			$chips       = '<span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:' . esc_attr( $color ) . ';">' . esc_html( $label ) . '</span>';
			if ( ! empty( $p['source'] ) ) {
				$chips .= '<span style="font-size:11px;color:' . esc_attr( $muted ) . ';">&nbsp;&middot;&nbsp;' . esc_html( $p['source'] ) . '</span>';
			}
			if ( ! empty( $p['is_new'] ) ) {
				$chips .= '<span style="font-size:10px;font-weight:700;text-transform:uppercase;color:' . esc_attr( self::token( 'primary' ) ) . ';">&nbsp;&middot;&nbsp;' . esc_html__( 'New', 'mmi-shared' ) . '</span>';
			}
			$link = ! empty( $p['url'] )
				? '<p style="margin:6px 0 0;font-size:13px;"><a href="' . esc_url( $p['url'] ) . '" style="color:' . esc_attr( self::token( 'primary' ) ) . ';">' . esc_html__( 'Open', 'mmi-shared' ) . ' &rarr;</a></p>'
				: '';
			$meta = ! empty( $p['meta'] ) ? '<p style="margin:4px 0 0;font-size:11px;color:' . esc_attr( $muted ) . ';">' . esc_html( $p['meta'] ) . '</p>' : '';
			$attn .= '<tr><td style="padding:12px 14px;border-bottom:1px solid ' . esc_attr( $border ) . ';border-left:4px solid ' . esc_attr( $color ) . ';">'
				. $chips
				. '<p style="margin:4px 0 0;font-size:14px;font-weight:700;color:' . esc_attr( $text_dark ) . ';">' . esc_html( (string) ( $p['title'] ?? '' ) ) . '</p>'
				. $para( (string) ( $p['body'] ?? '' ), '#50575e' )
				. $meta . $link
				. '</td></tr>';
		}
		if ( $attn === '' ) {
			$attn = '<tr><td style="padding:12px 14px;font-size:13px;color:' . esc_attr( $muted ) . ';">&#10003; ' . esc_html__( 'Nothing needs attention right now.', 'mmi-shared' ) . '</td></tr>';
		}

		$activity = (array) ( $args['activity'] ?? array() );
		$act      = '';
		foreach ( $activity as $a ) {
			$title = esc_html( (string) ( $a['title'] ?? '' ) );
			if ( ! empty( $a['url'] ) ) {
				$title = '<a href="' . esc_url( $a['url'] ) . '" style="color:' . esc_attr( $text_dark ) . ';">' . $title . '</a>';
			}
			if ( ! empty( $a['solved'] ) ) {
				$title .= ' <span style="font-size:10px;font-weight:700;text-transform:uppercase;color:' . esc_attr( self::token( 'success' ) ?: '#16a34a' ) . ';">' . esc_html__( 'Solved', 'mmi-shared' ) . '</span>';
			}
			$act .= '<tr>'
				. '<td style="padding:8px 10px;font-size:11px;color:' . esc_attr( $muted ) . ';white-space:nowrap;vertical-align:top;border-bottom:1px solid ' . esc_attr( $border ) . ';">' . esc_html( (string) ( $a['when'] ?? '' ) ) . '<br>' . esc_html( (string) ( $a['source'] ?? '' ) ) . '</td>'
				. '<td style="padding:8px 10px;vertical-align:top;border-bottom:1px solid ' . esc_attr( $border ) . ';"><span style="font-size:13px;font-weight:600;color:' . esc_attr( $text_dark ) . ';">' . $title . '</span>'
				. $para( (string) ( $a['body'] ?? '' ), $muted )
				. '</td></tr>';
		}

		$section = static function ( string $heading, string $rows ) use ( $border, $text_dark ): string {
			return '<p style="margin:22px 0 8px;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:' . esc_attr( $text_dark ) . ';">' . esc_html( $heading ) . '</p>'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . esc_attr( $border ) . ';border-radius:6px;overflow:hidden;">' . $rows . '</table>';
		};

		$inner = '<h1 style="margin:0 0 2px;font-size:19px;color:' . esc_attr( $text_dark ) . ';">' . esc_html( (string) ( $args['headline'] ?? '' ) ) . '</h1>'
			. '<p style="margin:0 0 16px;font-size:12px;color:' . esc_attr( $muted ) . ';">' . esc_html( (string) ( $args['date'] ?? '' ) ) . '</p>'
			. ( $cells !== '' ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . esc_attr( $border ) . ';border-radius:6px;"><tr>' . $cells . '</tr></table>' : '' )
			. $section( __( 'Needs attention', 'mmi-shared' ), $attn )
			. ( $act !== '' ? $section( __( 'Recent activity', 'mmi-shared' ), $act ) : '' )
			. self::cta_button_html( (string) ( $args['dashboard_url'] ?? admin_url() ), __( 'Open the dashboard', 'mmi-shared' ) . ' &rarr;', self::token( 'primary' ) );

		$site_name = get_bloginfo( 'name' );
		$footer    = $urgent
			? sprintf(
				/* translators: %s: site name */
				__( 'Sent right away because this problem is urgent. Everything else waits for the daily summary from %s.', 'mmi-shared' ),
				$site_name
			)
			: sprintf(
				/* translators: %s: site name */
				__( 'One summary a day from the MMI plugins on %s. Urgent problems are emailed when they happen.', 'mmi-shared' ),
				$site_name
			);
		$accent = $urgent ? $danger : ( $problems ? ( ( $problems[0]['severity'] ?? '' ) === 'critical' ? $danger : $warning ) : self::token( 'primary' ) );

		return self::frame_html( $inner, $accent, esc_html( $footer ) );
	}

	/* ── render_customer_notice() — customer-facing, WooCommerce-branded ──── */

	/**
	 * $hex mixed toward white by $amount (0 = the color, 1 = white): the
	 * light backgrounds and borders of a customer email come from the
	 * store's own accent color, so every store's emails carry its brand.
	 */
	public static function tint( string $hex, float $amount ): string {
		$hex = ltrim( trim( $hex ), '#' );
		if ( strlen( $hex ) === 3 ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			return '#ffffff';
		}
		$amount = max( 0.0, min( 1.0, $amount ) );
		$out    = '#';
		foreach ( str_split( $hex, 2 ) as $part ) {
			$value = hexdec( $part );
			$out  .= sprintf( '%02x', (int) round( $value + ( 255 - $value ) * $amount ) );
		}
		return $out;
	}

	/**
	 * Envelope for a real customer's inbox (license trial/renewal mail,
	 * XChange fulfillment). Deliberately reads WooCommerce's own
	 * `woocommerce_email_*` options for its chrome instead of this class's
	 * own site/published token layers — see this file's top docblock for why.
	 * Falls back to WooCommerce's own stock defaults when WooCommerce itself
	 * isn't active (a plugin like mmi-admin's licensing can send this without
	 * WooCommerce present).
	 *
	 * @param array $args { box_heading, box_subtext?, body_html, cta_url?, cta_label?, footer_text? }
	 */
	public static function render_customer_notice( array $args ): string {
		$box_heading = (string) ( $args['box_heading'] ?? '' );
		$box_subtext = (string) ( $args['box_subtext'] ?? '' );
		$body_html   = (string) ( $args['body_html'] ?? '' );
		$cta_url     = (string) ( $args['cta_url'] ?? '' );
		$cta_label   = (string) ( $args['cta_label'] ?? '' );
		$site_name   = get_bloginfo( 'name' );

		$accent = get_option( 'woocommerce_email_base_color', '#720eec' );
		$dark   = get_option( 'woocommerce_email_text_color', '#3c3c3c' );
		$muted  = get_option( 'woocommerce_email_footer_text_color', '#767676' );
		$bg     = get_option( 'woocommerce_email_background_color', '#f7f7f7' );
		$body_bg = get_option( 'woocommerce_email_body_background_color', '#ffffff' );
		$logo   = get_option( 'woocommerce_email_header_image', '' );

		$footer_text = (string) ( $args['footer_text'] ?? get_option( 'woocommerce_email_footer_text', "&copy; " . gmdate( 'Y' ) . ' ' . $site_name ) );
		$footer_text = str_replace( '{site_name}', $site_name, $footer_text );
		// WooCommerce's own footer placeholders ({site_title}, {store_address},
		// {site_url}, {store_email}) — WC_Emails replaces them via this filter,
		// registered once its mailer is loaded. Without this, every customer
		// notice showed the raw placeholders in its footer.
		if ( function_exists( 'WC' ) ) {
			WC()->mailer();
			$footer_text = (string) apply_filters( 'woocommerce_email_footer_text', $footer_text );
		}

		$logo_html = $logo !== ''
			? '<tr><td style="padding:24px 32px 0;text-align:center;"><img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $site_name ) . '" style="max-height:60px;max-width:220px;"></td></tr>'
			: '';

		// A light wash of the store's accent, with the accent as its edge.
		$box_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:20px;background:' . esc_attr( self::tint( $accent, 0.93 ) ) . ';border-left:4px solid ' . esc_attr( $accent ) . ';border-radius:6px;">'
			. '<tr><td style="padding:18px 20px;">'
			. '<p style="margin:0 0 4px;font-size:17px;font-weight:600;line-height:1.35;color:' . esc_attr( $dark ) . ';">' . esc_html( $box_heading ) . '</p>'
			. ( $box_subtext !== '' ? '<p style="margin:0;font-size:13px;color:' . esc_attr( $muted ) . ';">' . wp_kses_post( $box_subtext ) . '</p>' : '' )
			. '</td></tr></table>';

		$cta_html = ( $cta_url !== '' && $cta_label !== '' )
			? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:20px 0 4px;"><tr><td style="border-radius:6px;background:' . esc_attr( $accent ) . ';">'
				. '<a href="' . esc_url( $cta_url ) . '" style="display:inline-block;padding:11px 22px;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;border-radius:6px;">' . wp_kses_post( $cta_label ) . '</a>'
				. '</td></tr></table>'
			: '';

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"></head>'
			. '<body style="margin:0;padding:0;background:' . esc_attr( $bg ) . ';font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . esc_attr( $bg ) . ';padding:24px 12px;">'
			. '<tr><td align="center">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:' . esc_attr( $body_bg ) . ';border-radius:8px;overflow:hidden;">'
			. $logo_html
			. '<tr><td style="padding:28px 32px;">'
			. $box_html
			. '<div style="font-size:14px;line-height:1.6;color:' . esc_attr( $dark ) . ';">' . wp_kses_post( $body_html ) . '</div>'
			. $cta_html
			. '</td></tr>'
			. '<tr><td style="padding:16px 32px 24px;">'
			. '<p style="margin:0;font-size:12px;line-height:1.5;color:' . esc_attr( $muted ) . ';">' . wp_kses_post( $footer_text ) . '</p>'
			. '</td></tr>'
			. '</table>'
			. '</td></tr>'
			. '</table>'
			. '</body></html>';
	}

	/* ── render_store_email() — a customer email in WooCommerce's own frame ──── */

	/**
	 * $body_html inside the store's WooCommerce email header and footer (its
	 * logo, heading, fonts, colors and footer text, whichever email design the
	 * store uses), with WooCommerce's stylesheet inlined, so the email looks
	 * like the store's own order emails. The body may use WooCommerce's email
	 * classes (email-introduction, email-order-details, order-item-data,
	 * email-order-detail-heading) to take their styles. Without WooCommerce,
	 * falls back to render_customer_notice().
	 */
	public static function render_store_email( string $heading, string $body_html ): string {
		$emails = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();
		$styler = $emails ? reset( $emails ) : null;
		if ( ! $styler instanceof \WC_Email ) {
			return self::render_customer_notice( array( 'box_heading' => $heading, 'body_html' => $body_html ) );
		}

		ob_start();
		/** WooCommerce's own email header (WC_Emails::email_header()). */
		do_action( 'woocommerce_email_header', $heading, null );
		echo wp_kses_post( $body_html );
		/** WooCommerce's own email footer (WC_Emails::email_footer()). */
		do_action( 'woocommerce_email_footer', null );
		return $styler->style_inline( (string) ob_get_clean() );
	}
}
