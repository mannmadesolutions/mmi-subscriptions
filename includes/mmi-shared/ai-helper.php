<?php
/**
 * The AI helper: runs Claude Code or Codex for a site whose host doesn't let web PHP start programs (disable_functions).
 * A scheduled job starts it every minute, as the user the site runs as; it stays for a day, and a second start ends at
 * once while one is running:
 *
 *     * * * * * php <plugin>/includes/mmi-shared/ai-helper.php <the site's private ai-helper folder>
 *
 * The site leaves a request file in that folder and waits for the answer file (MMI_AI_Local::ask_helper()). A
 * request can only ask for a program's version, its sign-in status, its models, or one answer with every tool off
 * (MMI_AI_Process::command()). Requests are taken one at a time. No WordPress is loaded, so it stays small.
 *
 * @package MMI_Shared
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}
define( 'MMI_AI_HELPER', 1 );
require __DIR__ . '/class-ai-process.php';

const MMI_AI_HELPER_LIFE = 86400;

$dir  = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$home = rtrim( (string) getenv( 'HOME' ), '/' );
if ( $dir === '' || basename( $dir ) !== 'ai-helper' || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
	fwrite( STDERR, "Give the site's ai-helper folder, writable by this user.\n" );
	exit( 1 );
}
if ( MMI_AI_Process::blocked() ) {
	fwrite( STDERR, 'This PHP blocks ' . implode( ', ', MMI_AI_Process::blocked() ) . " too.\n" );
	exit( 1 );
}
$lock = fopen( $dir . '/lock', 'c' );
if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
	exit( 0 ); // one is running
}
umask( 0077 );

/** Written whole, then renamed, so the other side never reads half a file. */
$put = static function ( string $file, string $data ) use ( $dir ): void {
	$tmp = $dir . '/' . bin2hex( random_bytes( 8 ) ) . '.tmp';
	if ( file_put_contents( $tmp, $data ) !== false ) {
		rename( $tmp, $dir . '/' . $file );
	}
};
/** Where each program is installed now, so one installed later is found without a restart. */
$bins = static function () use ( $home ): array {
	clearstatcache();
	$found = array();
	foreach ( array_keys( MMI_AI_Process::TOOLS ) as $tool ) {
		$found[ $tool ] = (string) ( array_values( array_filter( MMI_AI_Process::places( $tool, $home ), 'is_executable' ) )[0] ?? '' );
	}
	return $found;
};
$last  = 0;
$alive = static function () use ( $put, $bins, &$last ): void {
	if ( time() - $last >= 5 ) {
		$last = time();
		$put( 'alive', (string) json_encode( array( 'at' => $last, 'bins' => $bins() ) ) );
	}
};

$code = static function (): string {
	clearstatcache();
	return @filemtime( __FILE__ ) . '|' . @filemtime( __DIR__ . '/class-ai-process.php' );
};
$born    = time();
$started = $code();
$swept   = 0;
// Ends when the plugin is updated or removed; the schedule starts the next one.
while ( time() - $born < MMI_AI_HELPER_LIFE && is_dir( $dir ) && $code() === $started ) {
	$alive();
	if ( time() - $swept > 300 ) {
		$swept = time();
		foreach ( array_merge( glob( $dir . '/*.req' ) ?: array(), glob( $dir . '/*.res' ) ?: array(), glob( $dir . '/*.tmp' ) ?: array() ) as $old ) {
			if ( time() - (int) @filemtime( $old ) > 900 ) {
				@unlink( $old ); // left by a request that gave up
			}
		}
	}
	$requests = glob( $dir . '/*.req' ) ?: array();
	usort( $requests, static fn( $a, $b ) => (int) @filemtime( $a ) <=> (int) @filemtime( $b ) );
	$file = $requests[0] ?? '';
	if ( $file === '' ) {
		usleep( 300000 );
		continue;
	}
	$id  = basename( $file, '.req' );
	$req = json_decode( (string) @file_get_contents( $file ), true );
	@unlink( $file );
	// One nobody waits for any more is dropped, not run: it would use the plan for nothing.
	if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) || ! is_array( $req ) || (float) ( $req['until'] ?? 0 ) < microtime( true ) + 1 ) {
		continue;
	}
	$req['timeout'] = min( (int) ( $req['timeout'] ?? 20 ), (int) ceil( (float) $req['until'] - microtime( true ) ) );
	$tool = (string) ( $req['tool'] ?? '' );
	$bin  = $bins()[ $tool ] ?? '';
	$put( $id . '.res', (string) json_encode( $bin !== '' ? MMI_AI_Process::run( $tool, $bin, $req, $home, $alive ) : array( 'stdout' => '', 'stderr' => 'the program is not installed', 'rc' => -1, 'killed' => false ), JSON_INVALID_UTF8_SUBSTITUTE ) );
}
@unlink( $dir . '/alive' );
