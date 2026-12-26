<?php
/**
 * MMI_AI_Process — starts a provider's own command-line program (Claude Code, or OpenAI's Codex) for one answer. Used in
 * two places: by MMI_AI_Local inside WordPress, where the host lets web PHP start programs, and by ai-helper.php, a
 * command-line job outside WordPress, where it doesn't. So it uses no WordPress function.
 *
 * A request names the program and what to do ('version', 'auth', 'models' or 'run'), never a command: the command is
 * built here, always with every tool off, so a site can ask the helper for text and nothing else.
 *
 * Codex has no single switch for its tools. command_codex() turns each off by name and keeps the rest from doing anything:
 * read-only, nobody to approve, no user or project settings. Proven 2026-12-26 on 0.180.0 against a stand-in for OpenAI
 * that asked for shell commands, scripts, patches and pictures (lib/tests/test-ai-codex.sh). A name a later Codex doesn't
 * know makes it refuse to start, so a change there stops writing rather than turning a tool on.
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source in mmi-admin/lib/mmi-shared/ and run
 * lib/sync-to-plugins.sh.
 *
 * @package MMI_Shared
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_AI_HELPER' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_AI_Process' ) ) :

	class MMI_AI_Process {

		/** PHP functions a call can't do without. Hosts that block one usually block all three (RunCloud's default list does). */
		const NEEDS = array( 'proc_open', 'proc_close', 'proc_terminate' );

		/** The programs this class starts: slug => file name. */
		const TOOLS = array( 'claude' => 'claude', 'codex' => 'codex' );

		/** Longest a call may take, whatever a request asks. */
		const MAX_TIMEOUT = 600;

		/** Codex features that give the model something to act with; every one is off. */
		const CODEX_OFF = array(
			'shell_tool', 'unified_exec', 'code_mode_host', 'view_image', 'image_generation', 'apps', 'plugins', 'remote_plugin',
			'browser_use', 'browser_use_external', 'computer_use', 'in_app_browser', 'in_app_local_automation', 'multi_agent',
			'hooks', 'goals', 'sleep_tool', 'tool_suggest', 'workspace_dependencies', 'skill_mcp_dependency_install',
			'model_catalog_lookup', 'shell_snapshot',
		);

		/** Picture types a request may carry => file ending. */
		const PICTURES = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif' );

		/** The functions in NEEDS this PHP blocks (function_exists() is false for a disabled one). */
		public static function blocked(): array {
			return array_values( array_filter( self::NEEDS, static fn( $fn ) => ! function_exists( $fn ) ) );
		}

		/** Where a program is usually installed. */
		public static function places( string $tool, string $home ): array {
			$file = self::TOOLS[ $tool ] ?? '';
			return $file === '' ? array() : array( $home . '/.local/bin/' . $file, $home . '/.npm-global/bin/' . $file, '/usr/local/bin/' . $file, '/usr/bin/' . $file );
		}

		/** The command for a request, or [] when it isn't one this class knows. $dir: the run's own folder. */
		public static function command( string $tool, string $bin, array $req, string $dir = '' ): array {
			$model = (string) ( $req['model'] ?? '' );
			if ( ! isset( self::TOOLS[ $tool ] ) || ( $model !== '' && ! preg_match( '/^[a-z0-9][a-z0-9.\-\[\]]{0,80}$/i', $model ) ) ) {
				return array();
			}
			switch ( $tool . ' ' . (string) ( $req['do'] ?? '' ) ) {
				case 'claude version':
				case 'codex version':
					return array( $bin, '--version' );
				case 'claude auth':
					return array( $bin, 'auth', 'status', '--json' );
				case 'claude run':
					return $model === '' ? array() : array(
						$bin, '-p',
						'--system-prompt', (string) ( $req['system'] ?? '' ),
						'--model', $model,
						'--tools', '',
						'--strict-mcp-config',
						'--no-session-persistence',
						'--json-schema', (string) ( $req['schema'] ?? '{}' ),
						'--input-format', 'stream-json',
						'--output-format', 'stream-json',
						'--verbose',
					);
				case 'codex auth':
					return array( $bin, 'login', 'status' );
				case 'codex models':
					return array( $bin, 'debug', 'models' );
				case 'codex run':
					return self::command_codex( $bin, $model, $req, $dir );
			}
			return array();
		}

		/** `codex exec` for one answer, able to write text only (see the file header). */
		private static function command_codex( string $bin, string $model, array $req, string $dir ): array {
			$cmd = array( $bin, 'exec', '--skip-git-repo-check', '--ephemeral', '--ignore-user-config', '--ignore-rules', '--json', '--color', 'never', '--sandbox', 'read-only', '--web-search', 'disabled', '--no-subagents', '--no-read-memories', '--effort', empty( $req['thinking'] ) ? 'low' : 'medium', '--output-schema', $dir . '/schema.json' );
			foreach ( self::CODEX_OFF as $feature ) {
				array_push( $cmd, '--disable', $feature );
			}
			$settings = array(
				'approval_policy="never"',
				'project_doc_max_bytes=0',
				'include_environment_context=false',
				'include_permissions_instructions=false',
				'skills.include_instructions=false',
				'analytics.enabled=false',
				'model_instructions_file=' . json_encode( $dir . '/system.md', JSON_UNESCAPED_SLASHES ), // in place of Codex's own 18 KB on writing code
			);
			foreach ( $settings as $setting ) {
				array_push( $cmd, '-c', $setting );
			}
			if ( $model !== '' ) {
				array_push( $cmd, '--model', $model );
			}
			foreach ( self::pictures( $req ) as $file => $data ) {
				$cmd[] = '--image=' . $dir . '/' . $file;
			}
			$cmd[] = '-'; // the question comes on stdin
			return $cmd;
		}

		/** A Codex request's pictures: file name => bytes. Claude's go in its stdin. */
		private static function pictures( array $req ): array {
			$files = array();
			foreach ( array_values( (array) ( $req['images'] ?? array() ) ) as $i => $image ) {
				$end  = self::PICTURES[ (string) ( $image['mime'] ?? '' ) ] ?? '';
				$data = base64_decode( (string) ( $image['data'] ?? '' ), true );
				if ( $end !== '' && $data !== false && $data !== '' ) {
					$files[ 'picture-' . $i . '.' . $end ] = $data;
				}
			}
			return $files;
		}

		/**
		 * Runs a request with a clean env: no provider key or other provider variable can reach the program, so it can only
		 * use its own sign-in. A 'run' gets a working folder of its own, removed afterwards. Stopped after its timeout; both
		 * pipes are read as they fill.
		 *
		 * @param callable|null $tick Called about once a second while it runs (the helper's sign of life).
		 * @return array{stdout:string, stderr:string, rc:int, killed:bool}
		 */
		public static function run( string $tool, string $bin, array $req, string $home, ?callable $tick = null ): array {
			$fail = static fn( string $why ) => array( 'stdout' => '', 'stderr' => $why, 'rc' => -1, 'killed' => false );
			$tmp  = rtrim( sys_get_temp_dir(), '/' );
			$dir  = ( $req['do'] ?? '' ) === 'run' ? $tmp . '/mmi-ai-' . bin2hex( random_bytes( 8 ) ) : '';
			$cmd  = self::command( $tool, $bin, $req, $dir );
			if ( ! $cmd ) {
				return $fail( 'unknown request' );
			}
			$files = array();
			if ( $dir !== '' ) {
				if ( ! mkdir( $dir, 0700 ) ) {
					return $fail( 'no temporary folder could be made' );
				}
				if ( $tool === 'codex' ) {
					$files = array( 'schema.json' => (string) ( $req['schema'] ?? '{}' ), 'system.md' => (string) ( $req['system'] ?? '' ) ) + self::pictures( $req );
				}
			}
			$ready = true;
			foreach ( $files as $file => $data ) {
				$ready = $ready && file_put_contents( $dir . '/' . $file, $data ) !== false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a short-lived file for the program, also outside WordPress
			}
			$env = array( 'HOME' => $home, 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8' );
			if ( $tool === 'claude' && empty( $req['thinking'] ) ) {
				$env['MAX_THINKING_TOKENS'] = '0';
			}
			$result = $ready ? self::pipe( $cmd, (string) ( $req['stdin'] ?? '' ), $dir !== '' ? $dir : $tmp, $env, max( 1, min( self::MAX_TIMEOUT, (int) ( $req['timeout'] ?? 20 ) ) ), $tick ) : $fail( 'the temporary folder can\'t be written' );
			foreach ( array_keys( $files ) as $file ) {
				@unlink( $dir . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- best-effort removal of the run's own files
			}
			if ( $dir !== '' ) {
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- best-effort removal of the empty per-call folder; a leftover is harmless
			}
			return $result ?? $fail( 'proc_open failed' );
		}

		/** One process, start to end. Null when it couldn't be started. */
		private static function pipe( array $cmd, string $stdin, string $cwd, array $env, int $timeout, ?callable $tick ): ?array {
			$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $cwd, $env );
			if ( ! is_resource( $proc ) ) {
				return null;
			}
			fwrite( $pipes[0], $stdin ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a proc_open() pipe, not a file
			fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stdin pipe so the CLI sees end of input
			stream_set_blocking( $pipes[1], false );
			stream_set_blocking( $pipes[2], false );
			$out      = array( 1 => '', 2 => '' );
			$deadline = microtime( true ) + $timeout;
			$killed   = false;
			while ( ! feof( $pipes[1] ) || ! feof( $pipes[2] ) ) {
				if ( microtime( true ) > $deadline ) {
					proc_terminate( $proc, 9 );
					$killed = true;
					break;
				}
				if ( $tick ) {
					$tick();
				}
				$read   = array_filter( array( 1 => $pipes[1], 2 => $pipes[2] ), static fn( $p ) => ! feof( $p ) );
				$write  = null;
				$except = null;
				if ( ! $read || stream_select( $read, $write, $except, 1 ) === false ) {
					break;
				}
				foreach ( $read as $pipe ) {
					$out[ $pipe === $pipes[1] ? 1 : 2 ] .= (string) fread( $pipe, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads a proc_open() pipe, not a file
				}
			}
			fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- proc_open() stdout pipe, not a file
			fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- proc_open() stderr pipe, not a file
			return array( 'stdout' => $out[1], 'stderr' => $out[2], 'rc' => proc_close( $proc ), 'killed' => $killed );
		}
	}

endif;
