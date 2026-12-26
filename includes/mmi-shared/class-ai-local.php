<?php
/**
 * MMI_AI_Local — how a site reaches a provider's own program on its server (Claude Code, Codex): started here where the
 * host lets web PHP start programs, or by the AI helper (ai-helper.php) where it doesn't. Many hosts don't. The helper is a
 * scheduled command-line job that takes the site's requests from its private folder, one at a time, and can only ask for
 * text (MMI_AI_Process).
 *
 * Used by MMI_AI_Claude_Code and MMI_AI_Codex.
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source in mmi-admin/lib/mmi-shared/ and run
 * lib/sync-to-plugins.sh.
 *
 * @package MMI_Shared
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_AI_Local' ) ) :

	class MMI_AI_Local {

		/** Seconds since the helper's last sign of life (it gives one every 5) before it counts as stopped. */
		const HELPER_FRESH = 30;

		/** Home directory of the user PHP runs as (where the programs keep their sign-in). */
		public static function home(): string {
			$home = (string) getenv( 'HOME' );
			if ( $home === '' && function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
				$user = posix_getpwuid( posix_geteuid() );
				$home = is_array( $user ) ? (string) ( $user['dir'] ?? '' ) : '';
			}
			return untrailingslashit( $home );
		}

		/** The user PHP runs as, to name in the sign-in steps. */
		public static function os_user(): string {
			if ( function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
				$user = posix_getpwuid( posix_geteuid() );
				if ( is_array( $user ) && ! empty( $user['name'] ) ) {
					return (string) $user['name'];
				}
			}
			return (string) get_current_user();
		}

		/** Whether a program can be started at all: here, or by the helper where the host blocks it. */
		public static function can_start(): bool {
			return ! MMI_AI_Process::blocked() || self::helper() !== array();
		}

		/** What the person can do when neither can start one; helper_command() is the line it speaks of. */
		public static function blocked_note(): string {
			return sprintf(
				/* translators: %s: server user name */
				__( 'This site\'s host doesn\'t let websites start other programs, and a plan is used through the provider\'s own program on the server. A small helper starts it instead: add this scheduled job (cron) at your host once, as %s, to run every minute. The plan can be picked here about a minute later.', 'mmi-shared' ),
				self::os_user()
			);
		}

		/** The scheduled job that keeps the helper running, for the person to add at the host. */
		public static function helper_command(): string {
			$dir   = self::helper_dir();
			$quote = static fn( string $path ) => preg_match( '~^[\w./-]+$~', $path ) ? $path : "'" . str_replace( "'", "'\\''", $path ) . "'"; // escapeshellarg() can be blocked too
			return $dir === '' ? '' : '* * * * * php ' . $quote( __DIR__ . '/ai-helper.php' ) . ' ' . $quote( untrailingslashit( $dir ) );
		}

		/**
		 * The first install of a program that answers ('' when none does). open_basedir often hides the home folder from
		 * PHP's file checks while still letting it start programs, so a path PHP can't see is asked for its version instead.
		 *
		 * @param string $says  Text the program's --version always holds.
		 * @param array  $paths Where to look.
		 */
		public static function find( string $tool, string $says, array $paths ): string {
			if ( MMI_AI_Process::blocked() ) {
				return (string) ( self::helper()['bins'][ $tool ] ?? '' );
			}
			foreach ( $paths as $path ) {
				if ( ! is_string( $path ) || $path === '' ) {
					continue;
				}
				if ( @is_executable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir warns for paths outside it
					return $path;
				}
				if ( ini_get( 'open_basedir' ) && strpos( self::ask( $tool, $path, array( 'do' => 'version' ) )['stdout'], $says ) !== false ) {
					return $path;
				}
			}
			return '';
		}

		/** Runs a request (MMI_AI_Process::command()) here, or through the helper where the host blocks it. */
		public static function ask( string $tool, string $bin, array $req ): array {
			$req += array( 'timeout' => 20 );
			$r    = MMI_AI_Process::blocked() ? self::ask_helper( array( 'tool' => $tool ) + $req ) : MMI_AI_Process::run( $tool, $bin, $req, self::home() );
			if ( ! empty( $r['killed'] ) ) {
				/* translators: %d: seconds */
				$r['stderr'] = sprintf( __( 'no answer within %d seconds', 'mmi-shared' ), (int) $req['timeout'] );
			}
			return $r;
		}

		/** The private folder the site and its helper meet in ('' when there is none). */
		private static function helper_dir(): string {
			$dir = function_exists( 'mmi_shared_lib_private_subdir' ) ? mmi_shared_lib_private_subdir( 'ai-helper' ) : '';
			return $dir !== '' && is_dir( $dir ) ? $dir : '';
		}

		/** What the running helper says of itself: { at, bins: { claude, codex } }, or [] when it gave no sign of life for HELPER_FRESH seconds. */
		private static function helper(): array {
			$file = self::helper_dir() . 'alive';
			$said = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local file
			return is_array( $said ) && time() - (int) ( $said['at'] ?? 0 ) < self::HELPER_FRESH ? $said : array();
		}

		/** Leaves a request for the helper and waits for its answer. */
		private static function ask_helper( array $req ): array {
			$dir  = self::helper_dir();
			$file = $dir . bin2hex( random_bytes( 16 ) );
			$end  = microtime( true ) + (int) $req['timeout'];
			$fail = array( 'stdout' => '', 'stderr' => self::blocked_note(), 'rc' => -1, 'killed' => false );
			// phpcs:disable WordPress.WP.AlternativeFunctions -- short-lived files in the site's private folder, swapped with a job outside WordPress
			if ( ! self::helper() || file_put_contents( $file . '.tmp', (string) wp_json_encode( array( 'until' => $end ) + $req ) ) === false ) {
				return $fail;
			}
			chmod( $file . '.tmp', 0600 );
			rename( $file . '.tmp', $file . '.req' );
			do {
				usleep( 150000 );
				clearstatcache( true, $file . '.res' );
				if ( is_file( $file . '.res' ) ) {
					$r = json_decode( (string) file_get_contents( $file . '.res' ), true );
					unlink( $file . '.res' );
					return is_array( $r ) ? $r + $fail : $fail;
				}
			} while ( microtime( true ) < $end + 1 );
			if ( is_file( $file . '.req' ) ) {
				unlink( $file . '.req' ); // never taken: nobody waits for it now
			}
			// phpcs:enable
			return array( 'killed' => true ) + $fail;
		}
	}

endif;
