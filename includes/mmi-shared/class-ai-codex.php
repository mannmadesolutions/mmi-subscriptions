<?php
/**
 * MMI_AI_Codex — AI writing on a ChatGPT plan instead of an API key: OpenAI's Codex CLI, installed and signed in on the
 * site's own server with the person's own ChatGPT account, run for one answer at a time. Used by MMI_AI when the OpenAI
 * provider is set to connect by plan. OpenAI documents running it this way on a private server
 * (learn.chatgpt.com/docs/non-interactive-mode, "Use ChatGPT-managed auth").
 *
 * The plugin never signs anyone in and never sees a token: the person runs `codex login --device-auth` themselves, and this
 * class only asks the CLI how it is signed in. Only a ChatGPT sign-in is used; one with an API key bills each request, and
 * the API key choice is there for that.
 *
 * Every call is text only (MMI_AI_Process turns each Codex tool off). As a second check, an answer that came with any sign
 * of a tool is thrown away.
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source in mmi-admin/lib/mmi-shared/ and run
 * lib/sync-to-plugins.sh.
 *
 * @package MMI_Shared
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_AI_Codex' ) ) :

	class MMI_AI_Codex {

		const STATUS_KEY = 'mmi_ai_codex_status';
		const STATUS_TTL = 600;
		const OPT_MODEL  = 'codex_model';

		/** Suggested models, first match wins: the small ones, which write short text well and use the plan up slowest. */
		const PREFER = array( '/luna/', '/mini/', '/terra/' );

		/** What an answer may be made of. Anything else in it means Codex used a tool. */
		const TEXT_ITEMS = array( 'agent_message', 'reasoning', 'error' );

		/** Path to the CLI ('' when it isn't installed where it can be run). */
		public static function bin(): string {
			return self::status()['bin'];
		}

		/**
		 * How the CLI is set up here, asked of the CLI itself (no request to a model) and kept STATUS_TTL.
		 *
		 * @return array{exec:bool, bin:string, version:string, logged_in:bool, plan:bool, models:array<string,string>}
		 */
		public static function status( bool $fresh = false ): array {
			static $status = null;
			if ( $status !== null && ! $fresh ) {
				return $status;
			}
			$cached = $fresh ? false : get_transient( self::STATUS_KEY );
			// WP-CLI and the web server share this copy but often not the same PHP limits: one that found the other way is asked again.
			if ( is_array( $cached ) && ! empty( $cached['exec'] ) === MMI_AI_Local::can_start() ) {
				$status = $cached;
				return $status;
			}
			$status = array( 'exec' => MMI_AI_Local::can_start(), 'bin' => '', 'version' => '', 'logged_in' => false, 'plan' => false, 'models' => array() );
			if ( $status['exec'] ) {
				$status['bin'] = MMI_AI_Local::find( 'codex', 'codex-cli', (array) apply_filters( 'mmi_ai_codex_bin', MMI_AI_Process::places( 'codex', MMI_AI_Local::home() ) ) );
			}
			if ( $status['bin'] !== '' ) {
				$status['version']   = trim( str_replace( 'codex-cli', '', self::ask( 'version', $status['bin'] )['stdout'] ) );
				$auth                = self::ask( 'auth', $status['bin'] );
				$said                = $auth['stdout'] . "\n" . $auth['stderr']; // it answers on stderr
				$status['logged_in'] = $auth['rc'] === 0 && stripos( $said, 'Logged in' ) !== false;
				$status['plan']      = $status['logged_in'] && (bool) preg_match( '/^Logged in using ChatGPT\b/mi', $said );
			}
			if ( $status['plan'] ) {
				$list = json_decode( self::ask( 'models', $status['bin'] )['stdout'], true );
				foreach ( (array) ( $list['models'] ?? array() ) as $m ) {
					if ( ( $m['visibility'] ?? '' ) === 'list' && ! empty( $m['slug'] ) ) {
						$status['models'][ (string) $m['slug'] ] = (string) ( $m['display_name'] ?? $m['slug'] );
					}
				}
			}
			set_transient( self::STATUS_KEY, $status, self::STATUS_TTL );
			return $status;
		}

		/** A short question to the CLI: 'version', 'auth' or 'models'. */
		private static function ask( string $do, string $bin ): array {
			return MMI_AI_Local::ask( 'codex', $bin, array( 'do' => $do ) );
		}

		/** Signed in with a ChatGPT account, so a call can run. */
		public static function ready(): bool {
			$s = self::status();
			return $s['bin'] !== '' && $s['plan'];
		}

		/** Why no call can run, for people. */
		public static function not_ready(): string {
			$s = self::status();
			if ( ! $s['exec'] ) {
				return MMI_AI_Local::blocked_note();
			}
			if ( $s['logged_in'] ) {
				return __( 'Codex on this server is signed in with an API key, which bills each request. Sign it in with ChatGPT, or choose API key instead of the plan.', 'mmi-shared' );
			}
			/* translators: %s: where AI is set up */
			return sprintf( __( 'Codex on this server isn\'t signed in to ChatGPT. Open %s for the steps.', 'mmi-shared' ), MMI_AI::where() );
		}

		/** Never billed per request: only a ChatGPT sign-in is used. */
		public static function billed(): bool {
			return false;
		}

		/** Unix time plan calls were paused (0: Codex reports no paid extra usage to pause for). */
		public static function paused_at(): int {
			return 0;
		}

		/** The models this ChatGPT account can pick: id => name. */
		public static function models(): array {
			return self::status()['models'];
		}

		/** The model suggested for this kind of writing ('' leaves the choice to Codex). */
		public static function suggested_model(): string {
			foreach ( self::PREFER as $pattern ) {
				$found = preg_grep( $pattern, array_keys( self::models() ) );
				if ( $found ) {
					return (string) reset( $found );
				}
			}
			return (string) ( array_key_first( self::models() ) ?? '' );
		}

		/** The chosen model, or the suggested one when the saved one isn't offered to this account. */
		public static function model(): string {
			$model = (string) MMI_AI::get( self::OPT_MODEL, '' );
			return isset( self::models()[ $model ] ) ? $model : self::suggested_model();
		}

		/** Keep the model a settings form sent, when this account has it. @return bool Whether the setting changed. */
		public static function save_model( string $model ): bool {
			if ( ! isset( self::models()[ $model ] ) || $model === self::model() ) {
				return false;
			}
			return MMI_AI::set( self::OPT_MODEL, $model );
		}

		/**
		 * One answer matching $schema, from Messages API content blocks (text and base64 pictures).
		 *
		 * @param string $model   A model this account has; any other (a Claude name from a caller) = the AI settings' own.
		 * @param int    $timeout Seconds; 0 = what a web request allows (MMI_AI_Claude_Code::TIMEOUT).
		 * @return array|WP_Error { answer, input, output, model, usd }
		 */
		public static function complete_content( string $system, array $content, array $schema, string $model = '', int $timeout = 0, bool $thinking = false, string $purpose = '' ) {
			if ( ! self::ready() ) {
				return new WP_Error( 'mmi_ai_off', self::not_ready(), array( 'stop' => true ) );
			}
			$model   = isset( self::models()[ $model ] ) ? $model : self::model();
			$timeout = MMI_AI_Claude_Code::allowed_timeout( $timeout );
			$text    = array();
			$images  = array();
			foreach ( $content as $block ) {
				if ( ( $block['type'] ?? '' ) === 'image' ) {
					$images[] = array( 'mime' => (string) ( $block['source']['media_type'] ?? '' ), 'data' => (string) ( $block['source']['data'] ?? '' ) );
				} else {
					$text[] = (string) ( $block['text'] ?? '' );
				}
			}
			$r = MMI_AI_Local::ask(
				'codex',
				self::bin(),
				array(
					'do'       => 'run',
					'system'   => $system,
					'schema'   => (string) wp_json_encode( self::strict( $schema ) ),
					'model'    => $model,
					'stdin'    => implode( "\n\n", $text ),
					'images'   => $images,
					'timeout'  => $timeout,
					'thinking' => $thinking,
				)
			);
			if ( ! empty( $r['killed'] ) ) {
				/* translators: %d: seconds */
				return new WP_Error( 'mmi_ai_timeout', sprintf( __( 'ChatGPT didn\'t answer within %d seconds, so the call was stopped. Nothing was changed. Try again.', 'mmi-shared' ), $timeout ) );
			}
			$read = self::read( $r['stdout'] );
			if ( $read['tool'] !== '' ) {
				MMI_AI::log( 'error', sprintf( '[AI] Codex answer thrown away (%s): it reported using "%s", and every tool should be off.', $purpose, $read['tool'] ) );
				return new WP_Error( 'mmi_ai_tool', __( 'Codex tried to do more than write text, so its answer was thrown away. Nothing was changed. Use an API key until the plugin is updated.', 'mmi-shared' ), array( 'stop' => true ) );
			}
			if ( ! $read['done'] ) {
				delete_transient( self::STATUS_KEY ); // a sign-in problem shows on the AI settings at once
				$why = $read['error'] !== '' ? $read['error'] : trim( $r['stderr'] );
				/* translators: %s: what the CLI said */
				return new WP_Error( 'mmi_ai_cli', sprintf( __( 'Codex: %s', 'mmi-shared' ), wp_strip_all_tags( mb_substr( $why !== '' ? $why : __( 'no answer', 'mmi-shared' ), 0, 300 ) ) ), array( 'stop' => stripos( $why, 'usage limit' ) !== false ) );
			}
			$answer = json_decode( $read['text'], true );
			if ( ! is_array( $answer ) ) {
				return new WP_Error( 'mmi_ai_format', __( 'ChatGPT\'s answer couldn\'t be read. Try again.', 'mmi-shared' ) );
			}
			return array( 'usd' => null, 'model' => $model, 'answer' => $answer, 'input' => $read['input'], 'output' => $read['output'] );
		}

		/** What a run's events (`--json`) say: the last message, tokens, an error, and the first sign of a tool. */
		public static function read( string $stdout ): array {
			$out = array( 'done' => false, 'text' => '', 'error' => '', 'tool' => '', 'input' => 0, 'output' => 0 );
			foreach ( explode( "\n", $stdout ) as $line ) {
				$d    = json_decode( $line, true );
				$type = is_array( $d ) ? (string) ( $d['type'] ?? '' ) : '';
				if ( strpos( $type, 'item.' ) === 0 ) {
					$item = (string) ( $d['item']['type'] ?? '' );
					if ( $item === 'agent_message' ) {
						$out['text'] = (string) ( $d['item']['text'] ?? '' );
					} elseif ( ! in_array( $item, self::TEXT_ITEMS, true ) && $out['tool'] === '' ) {
						$out['tool'] = $item !== '' ? $item : 'unknown';
					}
				} elseif ( $type === 'turn.completed' ) {
					$out['done']   = true;
					$out['input']  = (int) ( $d['usage']['input_tokens'] ?? 0 );
					$out['output'] = (int) ( $d['usage']['output_tokens'] ?? 0 );
				} elseif ( $type === 'turn.failed' || $type === 'error' ) {
					$out['error'] = (string) ( $d['error']['message'] ?? $d['message'] ?? '' );
				}
			}
			return $out;
		}

		/** OpenAI's strict schemas: every object names all its fields as required and allows no others. */
		public static function strict( array $schema ): array {
			if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
				$needed = array_flip( (array) ( $schema['required'] ?? array() ) );
				foreach ( $schema['properties'] as $name => $field ) {
					$field = is_array( $field ) ? self::strict( $field ) : $field;
					if ( ! isset( $needed[ $name ] ) && is_array( $field ) ) {
						$field = array( 'anyOf' => array( $field, array( 'type' => 'null' ) ) ); // optional: may be answered with null
					}
					$schema['properties'][ $name ] = $field;
				}
				$schema['required']             = array_keys( $schema['properties'] );
				$schema['additionalProperties'] = false;
			}
			if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
				$schema['items'] = self::strict( $schema['items'] );
			}
			return $schema;
		}
	}

endif;
