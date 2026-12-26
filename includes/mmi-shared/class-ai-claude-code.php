<?php
/**
 * MMI_AI_Claude_Code — AI writing on a Claude subscription (Pro or Max)
 * instead of an API key: the Claude Code CLI, installed and signed in on the
 * site's own server, run headless for one answer at a time. Used by MMI_AI
 * when the Anthropic provider is set to connect by plan.
 *
 * The plugin never signs anyone in and never sees a token: the person signs
 * the CLI in themselves (`claude auth login`, as the user the site runs as),
 * and this class only asks the CLI how it is signed in. Any sign-in the CLI
 * offers can be used: Anthropic's terms don't let a product restrict them. One
 * that isn't a plan (a Console account, an API key, a cloud provider) bills each
 * request, so it is used only after an administrator agrees to that on the AI
 * settings (OPT_BILLED). A site that must never be billed says no with the
 * `mmi_ai_claude_code_billed_allowed` filter.
 *
 * Each call: prompt on stdin as stream-json (so pictures can go along), no
 * tools, no MCP, no session files, a clean env with no provider key and an
 * empty working directory, thinking off (MAX_THINKING_TOKENS=0), and an
 * answer that must match a JSON schema. With thinking on, Haiku spent up to
 * 12,000 tokens and 79 s on one title, past the web server's 60 s limit.
 * Calls count against the plan's usage limits. If the CLI reports that a call
 * used the account's paid extra usage, plan calls stop for a day
 * (claude_code_paused) and the AI settings say why.
 *
 * A site can hand the call to its own runner through the
 * `mmi_ai_claude_code_run` filter (return the CLI's result object, or
 * ['error' => …]). Arguments: null, $system, $schema, $content, $model,
 * $timeout, $thinking (false: turn thinking off; true from 1.49.0 when a
 * caller asks for it through MMI_AI::ask()), $purpose (1.49.0: who asked, for
 * the site's own call log). The filter's name before shared library 1.48.0,
 * `mmi_seo_claude_code_run`, is still applied.
 *
 * How the program is started, here or by the AI helper where the host blocks that: MMI_AI_Local.
 *
 * Always one item at a time and only with a person there.
 *
 * Lifted from mmi-seo's MMI_SEO\Claude_Code (shared library 1.48.0).
 * Do not hand-edit this file in a single plugin; edit the canonical source in
 * mmi-admin/lib/mmi-shared/ and run lib/sync-to-plugins.sh.
 *
 * @package MMI_Shared
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_AI_Claude_Code' ) ) :

	class MMI_AI_Claude_Code {

		/**
		 * Seconds a call may take. A call runs inside a web request, and web servers
		 * commonly give up at 60 s, after which the page shows only a generic error
		 * and the answer is lost. Stopping at 45 s leaves room to say what happened.
		 * With thinking off a call takes 2-5 s.
		 */
		const TIMEOUT    = 45;
		const STATUS_KEY = 'mmi_ai_claude_code_status_2'; // _2 since 1.60.5: the status gained 'key'
		const STATUS_TTL = 600;
		const OPT_PAUSED = 'claude_code_paused'; // MMI_AI setting: unix time a call used extra usage
		const OPT_MODEL  = 'claude_code_model';
		const OPT_BILLED = 'claude_code_billed'; // MMI_AI setting: '1' = an administrator agreed to a sign-in that bills each request
		const PAUSE_S    = DAY_IN_SECONDS;
		const RUN_FILTER        = 'mmi_ai_claude_code_run';
		const LEGACY_RUN_FILTER = 'mmi_seo_claude_code_run';

		/** Model aliases the CLI takes; the CLI maps each to the newest model of that size. */
		const MODELS = array(
			'haiku'  => 'Haiku',
			'sonnet' => 'Sonnet',
			'opus'   => 'Opus',
		);
		const DEFAULT_MODEL = 'haiku';

		/** Seconds no call may run past in this request (cap_timeout()); 0 = none. */
		private static $cap = 0;

		/**
		 * Keep every call in this request under $seconds (a background job inside the cron runner's limit). The
		 * caller's own longer timeout is cut to it; 0 lifts the cap.
		 */
		public static function cap_timeout( int $seconds ): void {
			self::$cap = max( 0, $seconds );
		}

		/** The seconds a call gets: the caller's, or TIMEOUT when it gave none, under cap_timeout()'s cap. */
		public static function allowed_timeout( int $timeout ): int {
			$timeout = $timeout > 0 ? $timeout : self::TIMEOUT;
			return self::$cap > 0 ? min( $timeout, self::$cap ) : $timeout;
		}

		/** The user PHP runs as, to name in the sign-in steps. */
		public static function os_user(): string {
			return MMI_AI_Local::os_user();
		}

		/** Path to the CLI ('' when it isn't installed where PHP can run it). */
		public static function bin(): string {
			return self::status()['bin'];
		}

		/** Where the CLI is installed, or ''. */
		private static function find_bin(): string {
			$places = apply_filters( 'mmi_seo_claude_code_bin', MMI_AI_Process::places( 'claude', MMI_AI_Local::home() ) ); // name before 1.48.0
			return MMI_AI_Local::find( 'claude', 'Claude Code', (array) apply_filters( 'mmi_ai_claude_code_bin', $places ) );
		}

		/** Whether a call can be started at all: here, or by the AI helper where the host blocks it. */
		public static function can_exec(): bool {
			return MMI_AI_Local::can_start();
		}

		/** Kept for MMI SEO 2.4.2 and Reverb 3.7.6, which ask this class: what to do when no program can be started. */
		public static function blocked_note(): string { // audit-ok(dead-function): called by released plugin versions running beside a newer copy of this library
			return MMI_AI_Local::blocked_note();
		}

		/**
		 * How the CLI is set up here, asked of `claude auth status` (no model call,
		 * well under a second) and kept STATUS_TTL.
		 *
		 * @return array{exec:bool, bin:string, version:string, logged_in:bool, method:string, plan:string, email:string, key:string}
		 */
		public static function status( bool $fresh = false ): array {
			static $status = null;
			if ( $status !== null && ! $fresh ) {
				return $status;
			}
			$cached = $fresh ? false : get_transient( self::STATUS_KEY );
			// WP-CLI and the web server share this copy but often not the same PHP limits: one that found the other way is asked again.
			if ( is_array( $cached ) && ! empty( $cached['exec'] ) === self::can_exec() ) {
				$status = $cached;
				return $status;
			}
			$status = array( 'exec' => self::can_exec(), 'bin' => '', 'version' => '', 'logged_in' => false, 'method' => '', 'plan' => '', 'email' => '', 'key' => '' );
			if ( $status['exec'] ) {
				$status['bin'] = self::find_bin();
			}
			if ( $status['bin'] !== '' ) {
				$status['version'] = trim( (string) preg_replace( '/\s*\(.*$/', '', self::quick( 'version', $status['bin'] ) ) );
				$auth              = json_decode( self::quick( 'auth', $status['bin'] ), true );
				if ( is_array( $auth ) ) {
					$status['logged_in'] = ! empty( $auth['loggedIn'] );
					$status['method']    = (string) ( $auth['authMethod'] ?? '' );
					$status['plan']      = (string) ( $auth['subscriptionType'] ?? '' );
					$status['email']     = sanitize_email( (string) ( $auth['email'] ?? '' ) );
					$status['key']       = (string) ( $auth['apiKeySource'] ?? '' );
				}
			}
			set_transient( self::STATUS_KEY, $status, self::STATUS_TTL );
			return $status;
		}

		/** Forget the cached sign-in status (after a sign-in problem, or a Check button). */
		public static function forget_status(): void {
			delete_transient( self::STATUS_KEY );
		}

		/**
		 * Signed in with a Claude plan, so nothing is billed per request. The CLI also reports authMethod claude.ai for
		 * a Console sign-in that made an API key; only apiKeySource tells that one apart.
		 */
		public static function on_plan(): bool {
			$s = self::status();
			return $s['bin'] !== '' && $s['logged_in'] && $s['method'] === 'claude.ai' && ( $s['key'] ?? '' ) === '';
		}

		/** Signed in some other way (Console, API key, cloud provider): each request is billed to that account. */
		public static function billed(): bool {
			$s = self::status();
			return $s['bin'] !== '' && $s['logged_in'] && ! self::on_plan();
		}

		/** Whether this site may use a billed sign-in at all (mannmade.us never does). */
		public static function billed_allowed(): bool {
			return (bool) apply_filters( 'mmi_ai_claude_code_billed_allowed', true );
		}

		/** Whether an administrator agreed to be billed per request. */
		public static function billed_agreed(): bool {
			return self::billed_allowed() && (string) MMI_AI::get( self::OPT_BILLED, '' ) === '1';
		}

		/**
		 * Keep the administrator's answer about a billed sign-in, from a settings form that showed the question
		 * ($agreed null: it didn't). A plan sign-in clears it, so a later change of account asks again.
		 *
		 * @return bool Whether the setting changed.
		 */
		public static function save_billed( ?bool $agreed ): bool {
			$was = (string) MMI_AI::get( self::OPT_BILLED, '' );
			$now = self::on_plan() || ! self::billed_allowed() ? '' : ( $agreed === null ? $was : ( $agreed ? '1' : '' ) );
			if ( $now === $was ) {
				return false;
			}
			MMI_AI::set( self::OPT_BILLED, $now );
			return true;
		}

		/** Signed in with a plan, or with a billed account an administrator agreed to, so a call can run. */
		public static function ready(): bool {
			return self::on_plan() || ( self::billed() && self::billed_agreed() );
		}

		/** Why no call can run, for people. */
		public static function not_ready(): string {
			if ( ! self::can_exec() ) {
				return MMI_AI_Local::blocked_note();
			}
			if ( self::billed() ) {
				return self::billed_allowed()
					/* translators: %s: where AI is set up */
					? sprintf( __( 'Claude Code on this server is signed in with an account that bills each request. Agree to that on %s, or sign it in with a Claude Pro or Max plan.', 'mmi-shared' ), MMI_AI::where() )
					: __( 'Claude Code on this server is signed in with an account that bills each request, which this site never uses. Sign it in with a Claude Pro or Max plan.', 'mmi-shared' );
			}
			/* translators: %s: where AI is set up */
			return sprintf( __( 'Claude Code on this server isn\'t signed in. Open %s for the steps.', 'mmi-shared' ), MMI_AI::where() );
		}

		/** Whether a site runner (the filter) takes the calls instead of the CLI run here. */
		public static function site_runner(): bool {
			return has_filter( self::RUN_FILTER ) || has_filter( self::LEGACY_RUN_FILTER );
		}

		/** Unix time plan calls were paused for using extra usage (0 when not paused). */
		public static function paused_at(): int {
			$at = (int) MMI_AI::get( self::OPT_PAUSED, 0 );
			return $at && ! self::billed() && time() - $at < self::PAUSE_S ? $at : 0;
		}

		/** The models to pick from: alias => name. */
		public static function models(): array {
			return self::MODELS;
		}

		/** The chosen Claude model, or DEFAULT_MODEL when the saved one isn't in MODELS. */
		public static function model(): string {
			$model = (string) MMI_AI::get( self::OPT_MODEL, '' );
			return isset( self::MODELS[ $model ] ) ? $model : self::DEFAULT_MODEL;
		}

		/**
		 * One answer matching $schema, from Messages API content blocks (text, and
		 * base64 images), with the caller's model, time and thinking (1.49.0).
		 *
		 * @param string $model    A model the CLI takes (alias or id); '' = the AI settings' plan model.
		 * @param int    $timeout  Seconds; 0 = TIMEOUT (web requests). Longer only where nothing waits on it (WP-CLI).
		 * @param bool   $thinking Leave the model's thinking on (it costs time and plan usage).
		 * @return array|WP_Error { answer: array, input: int, output: int }
		 */
		public static function complete_content( string $system, array $content, array $schema, string $model = '', int $timeout = 0, bool $thinking = false, string $purpose = '' ) {
			$model   = $model !== '' ? $model : self::model();
			$timeout = self::allowed_timeout( $timeout );
			if ( self::paused_at() ) {
				return new WP_Error(
					'mmi_ai_paused',
					sprintf(
						/* translators: %s: date and time */
						__( 'A Claude call on %s was billed as extra usage, so writing on the plan is paused for a day. Turn extra usage off for the Claude account, or use an API key until then.', 'mmi-shared' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), self::paused_at() )
					),
					array( 'stop' => true )
				);
			}
			$start = microtime( true );
			$out   = apply_filters( self::RUN_FILTER, null, $system, $schema, $content, $model, $timeout, $thinking, $purpose );
			if ( ! is_array( $out ) ) {
				$out = apply_filters( self::LEGACY_RUN_FILTER, null, $system, $schema, $content, $model, $timeout, $thinking );
			}
			if ( ! is_array( $out ) ) {
				if ( ! self::ready() ) {
					return new WP_Error( 'mmi_ai_off', self::not_ready(), array( 'stop' => true ) );
				}
				$out = self::run( $system, $schema, $content, $model, $timeout, $thinking );
			}
			if ( isset( $out['error'] ) && microtime( true ) - $start >= $timeout - 2 ) {
				return new WP_Error(
					'mmi_ai_timeout',
					sprintf(
						/* translators: %d: seconds */
						__( 'Claude didn\'t answer within %d seconds, so the call was stopped. Nothing was changed. Try again.', 'mmi-shared' ),
						$timeout
					)
				);
			}
			if ( isset( $out['error'] ) ) {
				return new WP_Error( 'mmi_ai_cli', wp_strip_all_tags( (string) $out['error'] ) );
			}
			$answer = $out['structured_output'] ?? null;
			if ( ! is_array( $answer ) ) {
				return new WP_Error( 'mmi_ai_format', __( 'Claude\'s answer couldn\'t be read. Try again.', 'mmi-shared' ) );
			}
			$usage = (array) ( $out['usage'] ?? array() );
			return array(
				'usd'    => isset( $out['total_cost_usd'] ) ? (float) $out['total_cost_usd'] : null, // what the same tokens would bill on the API
				'model'  => implode( ',', array_keys( (array) ( $out['modelUsage'] ?? array() ) ) ),
				'answer' => $answer,
				'input'  => (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 ),
				'output' => (int) ( $usage['output_tokens'] ?? 0 ),
			);
		}

		/** One headless CLI run. @return array the CLI's result object, or ['error' => …] */
		private static function run( string $system, array $schema, array $content, string $model, int $timeout, bool $thinking ): array {
			$r = MMI_AI_Local::ask(
				'claude',
				self::bin(),
				array(
					'do'       => 'run',
					'system'   => $system,
					'schema'   => (string) wp_json_encode( $schema ),
					'model'    => $model,
					'stdin'    => wp_json_encode( array( 'type' => 'user', 'message' => array( 'role' => 'user', 'content' => $content ) ) ) . "\n",
					'timeout'  => $timeout,
					'thinking' => $thinking,
				)
			);

			$out = null;
			foreach ( explode( "\n", $r['stdout'] ) as $line ) {
				$d = json_decode( $line, true );
				if ( ! is_array( $d ) ) {
					continue;
				}
				if ( ( $d['type'] ?? '' ) === 'rate_limit_event' && ! empty( $d['rate_limit_info']['isUsingOverage'] ) ) {
					MMI_AI::set( self::OPT_PAUSED, time() );
					MMI_AI::log( 'warn', '[AI] A Claude subscription call used extra usage; subscription calls paused for a day.' );
				}
				if ( ( $d['subtype'] ?? '' ) === 'init' && ! in_array( (string) ( $d['apiKeySource'] ?? 'none' ), array( '', 'none' ), true ) && ! self::billed() ) {
					self::forget_status(); // the sign-in was changed to a billed one since it was last asked: the next call asks again
				}
				if ( ( $d['type'] ?? '' ) === 'result' ) {
					$out = $d;
				}
			}
			if ( ! is_array( $out ) ) {
				$why = trim( $r['stderr'] !== '' ? $r['stderr'] : $r['stdout'] );
				/* translators: 1: exit code, 2: what the CLI said */
				return array( 'error' => sprintf( __( 'Claude Code stopped (exit %1$d): %2$s', 'mmi-shared' ), $r['rc'], mb_substr( $why !== '' ? $why : __( 'no answer', 'mmi-shared' ), 0, 300 ) ) );
			}
			if ( ! empty( $out['is_error'] ) ) {
				self::forget_status(); // a sign-in problem shows on the AI settings at once
				/* translators: %s: what the CLI said */
				return array( 'error' => sprintf( __( 'Claude Code: %s', 'mmi-shared' ), mb_substr( (string) ( $out['result'] ?? __( 'no answer', 'mmi-shared' ) ), 0, 300 ) ) );
			}
			return $out;
		}

		/** stdout of a short request ('version' or 'auth'). */
		private static function quick( string $do, string $bin ): string {
			return MMI_AI_Local::ask( 'claude', $bin, array( 'do' => $do ) )['stdout'];
		}

	}

endif;
