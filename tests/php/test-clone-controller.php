<?php
/**
 * Standalone unit tests for CloneStagingController (includes/Copy/CloneStagingController.php).
 *
 * Exercises CloneStagingController, CopyEngine (including hardlink-delta against existing staging
 * files!), and StagingCommandLock against real temp directories without needing MySQL or wp-env.
 *
 * Run: php tests/php/test-clone-controller.php   (or: composer test:php)
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace {
	error_reporting( E_ALL );

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error { // phpcs:ignore
			private $code;
			private $message;
			public function __construct( $code = '', $message = '' ) {
				$this->code    = $code;
				$this->message = $message;
			}
			public function get_error_code() {
				return $this->code;
			}
			public function get_error_message() {
				return $this->message;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) { // phpcs:ignore
			return $thing instanceof WP_Error;
		}
	}
	if ( ! function_exists( '__' ) ) {
		function __( $s, $d = null ) { // phpcs:ignore
			return $s;
		}
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $d ) { // phpcs:ignore
			return json_encode( $d ); // phpcs:ignore
		}
	}
	if ( ! function_exists( 'trailingslashit' ) ) {
		function trailingslashit( $s ) { // phpcs:ignore
			return rtrim( $s, '/\\' ) . '/';
		}
	}
	if ( ! function_exists( 'untrailingslashit' ) ) {
		function untrailingslashit( $s ) { // phpcs:ignore
			return rtrim( $s, '/\\' );
		}
	}
	if ( ! function_exists( 'wp_mkdir_p' ) ) {
		function wp_mkdir_p( $dir ) { // phpcs:ignore
			return is_dir( $dir ) || mkdir( $dir, 0755, true ); // phpcs:ignore
		}
	}
	if ( ! function_exists( 'wp_delete_file' ) ) {
		function wp_delete_file( $file ) { // phpcs:ignore
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore
			}
		}
	}
}

namespace NewfoldLabs\WP\Module\Staging {
	/**
	 * Minimal Staging test double matching the public surface CloneStagingController calls.
	 */
	class Staging { // phpcs:ignore
		public $production_dir        = '';
		public $staging_dir           = '';
		public $is_production         = true;
		public $prod_bootstrap_result = true;
		public $stg_bootstrap_result  = true;
		public $withdrawn_tokens      = array();

		public function getProductionDir() {
			return $this->production_dir;
		}
		public function getStagingDir() {
			return $this->staging_dir;
		}
		public function isProduction() {
			return $this->is_production;
		}
		public function stagingExists() {
			return ! empty( $this->staging_dir ) && file_exists( $this->staging_dir );
		}
		public function checkProductionBootstrap() {
			return $this->prod_bootstrap_result;
		}
		public function checkStagingBootstrap() {
			return $this->stg_bootstrap_result;
		}
		public function withdrawCompatLockPublication( $token ) {
			if ( '' !== $token ) {
				$this->withdrawn_tokens[] = $token;
			}
		}
		public static function randomToken() {
			return bin2hex( random_bytes( 16 ) );
		}
	}
}

namespace {
	$inc = dirname( __DIR__, 2 ) . '/includes/';
	require $inc . 'StagingCommandLock.php';
	require $inc . 'Copy/CopyCheckpoint.php';
	require $inc . 'Copy/CopyManifest.php';
	require $inc . 'Copy/FileCopier.php';
	require $inc . 'Copy/CopyEngine.php';
	require $inc . 'Copy/AbstractSteppedCopyController.php';
	require $inc . 'Copy/CloneStagingController.php';

	use NewfoldLabs\WP\Module\Staging\Staging;
	use NewfoldLabs\WP\Module\Staging\Copy\CloneStagingController;

	$PASS = 0;
	$FAIL = 0;

	function ok( $m ) { // phpcs:ignore
		global $PASS;
		++$PASS;
		printf( "  ok   - %s\n", $m );
	}
	function no( $m, $d = '' ) { // phpcs:ignore
		global $FAIL;
		++$FAIL;
		printf( "  FAIL - %s\n", $m );
		if ( '' !== $d ) {
			printf( "         %s\n", $d );
		}
	}
	function eq( $m, $a, $b ) { // phpcs:ignore
		if ( $a === $b ) {
			ok( $m );
		} else {
			no( $m, 'expected [' . var_export( $b, true ) . '], got [' . var_export( $a, true ) . ']' );
		}
	}
	function rrmdir( $dir ) { // phpcs:ignore
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() ); // phpcs:ignore
		}
		rmdir( $dir ); // phpcs:ignore
	}
	function make_fixture( $name ) { // phpcs:ignore
		$root = sys_get_temp_dir() . '/clone-ctrl-test-' . getmypid() . '-' . $name . '-' . mt_rand( 10000, 99999 ); // phpcs:ignore
		$prod = $root . '/prod';
		$stg  = $prod . '/staging/4242';
		foreach ( array( $prod, $stg ) as $base ) {
			mkdir( $base . '/wp-content/uploads', 0755, true ); // phpcs:ignore
			mkdir( $base . '/wp-content/themes/t', 0755, true ); // phpcs:ignore
			mkdir( $base . '/wp-content/plugins/p', 0755, true ); // phpcs:ignore
		}
		// Unchanged file (identical size + mtime on prod and staging) -> should hardlink!
		$mtime = time() - 600;
		file_put_contents( $prod . '/wp-content/uploads/same.txt', 'identical-bytes' ); // phpcs:ignore
		file_put_contents( $stg . '/wp-content/uploads/same.txt', 'identical-bytes' ); // phpcs:ignore
		touch( $prod . '/wp-content/uploads/same.txt', $mtime ); // phpcs:ignore
		touch( $stg . '/wp-content/uploads/same.txt', $mtime ); // phpcs:ignore

		// Changed file on prod -> should byte-copy new content into uploads-new!
		file_put_contents( $prod . '/wp-content/uploads/changed.txt', 'prod-v2-content' ); // phpcs:ignore
		file_put_contents( $stg . '/wp-content/uploads/changed.txt', 'old-v1' ); // phpcs:ignore

		// Stale file only on staging -> should NOT appear in uploads-new!
		file_put_contents( $stg . '/wp-content/uploads/stale-only-in-staging.txt', 'remove-me' ); // phpcs:ignore

		return array( $root, $prod, $stg );
	}
	function write_bash_lock( $prod, $token, $pid = 99999999 ) { // phpcs:ignore
		$dir = $prod . '/nfd-private';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true ); // phpcs:ignore
		}
		file_put_contents( $dir . '/nfd-staging-command.lock', 'active:' . time() . ':' . $token . ':' . $pid ); // phpcs:ignore
	}

	// =========================================================================
	echo "== happy path: setup -> delta copy (hardlinks unchanged) -> db -> finalize -> done ==\n";
	list( $root, $prod, $stg ) = make_fixture( 'happy' );
	$staging                   = new Staging();
	$staging->production_dir   = $prod;
	$staging->staging_dir      = $stg;

	$verbs_called      = array();
	$hardlinked_in_new = false;
	$changed_in_new    = '';
	$stale_in_new      = true;

	$controller = new CloneStagingController(
		$staging,
		function ( $verb, $token ) use ( &$verbs_called, &$hardlinked_in_new, &$changed_in_new, &$stale_in_new, $prod, $stg ) {
			$verbs_called[] = $verb;
			if ( 'clone_staging_setup' === $verb ) {
				write_bash_lock( $prod, $token );
				return array( 'status' => 'success', 'message' => 'Clone setup complete.' );
			}
			if ( 'clone_staging_db' === $verb ) {
				$orig_stat         = stat( $stg . '/wp-content/uploads/same.txt' );
				$new_stat          = stat( $stg . '/wp-content/uploads-new/same.txt' );
				$hardlinked_in_new = $orig_stat && $new_stat && $orig_stat['ino'] === $new_stat['ino'];
				$changed_in_new    = (string) file_get_contents( $stg . '/wp-content/uploads-new/changed.txt' ); // phpcs:ignore
				$stale_in_new      = file_exists( $stg . '/wp-content/uploads-new/stale-only-in-staging.txt' );
				write_bash_lock( $prod, $token );
				return array( 'status' => 'success', 'message' => 'Clone DB complete.' );
			}
			if ( 'clone_staging_finalize' === $verb ) {
				file_put_contents( $prod . '/nfd-private/copy-clone/finalized', $token ); // phpcs:ignore
				@unlink( $prod . '/nfd-private/nfd-staging-command.lock' ); // phpcs:ignore
				return array( 'status' => 'success', 'message' => 'Website cloned successfully.' );
			}
			return array( 'status' => 'error', 'message' => 'Unexpected verb ' . $verb );
		}
	);

	eq( 'idle before start', $controller->isInProgress(), false );
	$r1 = $controller->advance( true );
	eq( 'after setup: running', $r1['status'], 'running' );
	eq( 'after setup: phase is copy', $r1['phase'], CloneStagingController::PHASE_COPY );
	eq( 'inProgress during copy', $controller->isInProgress(), true );

	$guard = 0;
	$res   = $r1;
	while ( 'running' === $res['status'] && $guard < 20 ) {
		$res = $controller->advance( false );
		++$guard;
	}

	eq( 'completed with success', $res['status'], 'success' );
	eq( 'final phase is done', $res['phase'], CloneStagingController::PHASE_DONE );
	eq( 'cloneInProgress false in completion envelope', $res['cloneInProgress'], false );
	eq( 'not inProgress after done', $controller->isInProgress(), false );
	eq( 'verbs ran in exact order', $verbs_called, array( 'clone_staging_setup', 'clone_staging_db', 'clone_staging_finalize' ) );
	eq( 'unchanged staging file hardlinked into uploads-new', $hardlinked_in_new, true );
	eq( 'changed file copied fresh into uploads-new', $changed_in_new, 'prod-v2-content' );
	eq( 'stale staging-only file omitted from uploads-new', $stale_in_new, false );
	eq( 'finalized marker cleaned up', file_exists( $prod . '/nfd-private/copy-clone/finalized' ), false );
	$clone_log = is_file( $prod . '/nfd-private/nfd-staging.log' ) ? file_get_contents( $prod . '/nfd-private/nfd-staging.log' ) : ''; // phpcs:ignore
	eq( 'clone happy path writes copy progress to nfd-staging.log', false !== strpos( $clone_log, '[INFO] [clone_staging_copy]' ), true );
	rrmdir( $root );

	// =========================================================================
	echo "== pre-flight checks block invalid clone start before bash ==\n";
	list( $root, $prod, $stg ) = make_fixture( 'preflight' );
	$staging                   = new Staging();
	$staging->production_dir   = $prod;
	$staging->staging_dir      = $stg;
	$called                    = 0;
	$controller                = new CloneStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'success' );
		}
	);

	$staging->is_production = false;
	$res                    = $controller->advance( true );
	eq( 'non-production returns error', $res['status'], 'error' );

	$staging->is_production = true;
	$staging->staging_dir   = '';
	$res                    = $controller->advance( true );
	eq( 'missing staging returns error', $res['status'], 'error' );

	$staging->staging_dir          = $stg;
	$staging->stg_bootstrap_result = new WP_Error( 'staging_fatal', 'Staging mu-plugin fatal.' );
	$res                           = $controller->advance( true );
	eq( 'staging bootstrap failure returns error', $res['status'], 'error' );
	eq( 'staging bootstrap message preserved', $res['message'], 'Staging mu-plugin fatal.' );
	eq( 'bash never called on pre-flight failures', $called, 0 );
	rrmdir( $root );

	// =========================================================================
	echo "== orphan finalize recovery after timeout during aside discard ==\n";
	list( $root, $prod, $stg ) = make_fixture( 'orphan_fin' );
	$staging                   = new Staging();
	$staging->production_dir   = $prod;
	$staging->staging_dir      = $stg;

	$token   = Staging::randomToken();
	$job_dir = $prod . '/nfd-private/copy-clone';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'              => CloneStagingController::PHASE_FINALIZE,
				'started_at'         => time(),
				'progress'           => array( 'percent' => 100 ),
				'message'            => '',
				'lock_token'         => $token,
				'finalize_attempted' => true,
			)
		)
	);
	file_put_contents( $job_dir . '/finalized', $token ); // phpcs:ignore

	$called     = 0;
	$controller = new CloneStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'error' );
		}
	);
	$res = $controller->advance( false );
	eq( 'orphan finalize recovers as success', $res['status'], 'success' );
	eq( 'orphan finalize marks PHASE_DONE', $res['phase'], CloneStagingController::PHASE_DONE );
	eq( 'orphan finalize does not re-run bash verb', $called, 0 );
	rrmdir( $root );

	// =========================================================================
	echo "== PHP copy failure calls clone_staging_cleanup and releases lock ==\n";
	list( $root, $prod, $stg ) = make_fixture( 'copy_fail' );
	$staging                   = new Staging();
	$staging->production_dir   = $prod;
	$staging->staging_dir      = $stg;

	$token   = Staging::randomToken();
	$job_dir = $prod . '/nfd-private/copy-clone';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( $job_dir . '/manifest.list', "CORRUPT\n" ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/cursor.json',
		wp_json_encode(
			array(
				'job_id'        => 'copy_1',
				'phase'         => 'copy',
				'walk_complete' => true,
				'manifest_line' => 0,
			)
		)
	);
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CloneStagingController::PHASE_COPY,
				'started_at'      => time(),
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		)
	);
	write_bash_lock( $prod, $token );

	$verbs_called = array();
	$controller   = new CloneStagingController(
		$staging,
		function ( $verb ) use ( &$verbs_called ) {
			$verbs_called[] = $verb;
			return array( 'status' => 'success' );
		}
	);
	$res = $controller->advance( false );
	eq( 'copy failure returns error', $res['status'], 'error' );
	eq( 'copy failure calls clone_staging_cleanup', $verbs_called, array( 'clone_staging_cleanup' ) );
	eq( 'compat channel withdrawn on failure', in_array( $token, $staging->withdrawn_tokens, true ), true );
	rrmdir( $root );

	// =========================================================================
	echo "== db-done marker recovery and stale PHASE_DONE preservation on clone ==\n";
	list( $root, $prod, $stg ) = make_fixture( 'db_marker' );
	$staging                   = new Staging();
	$staging->production_dir   = $prod;
	$staging->staging_dir      = $stg;
	$token                     = Staging::randomToken();
	$job_dir                   = $prod . '/nfd-private/copy-clone';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CloneStagingController::PHASE_DB,
				'started_at'      => time(),
				'progress'        => array( 'percent' => 100 ),
				'message'         => '',
				'lock_token'      => $token,
				'setup_attempted' => true,
				'db_attempted'    => true,
			)
		)
	);
	file_put_contents( $job_dir . '/db-done', $token ); // phpcs:ignore

	$called     = 0;
	$controller = new CloneStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'error', 'message' => 'Should not re-run clone_staging_db' );
		}
	);
	$res = $controller->advance( false );
	eq( 'clone db-done marker advances straight to finalize', $res['phase'], CloneStagingController::PHASE_FINALIZE );
	eq( 'clone db-done marker skips clone_staging_db', $called, 0 );
	eq( 'clone db-done marker deleted after transition', file_exists( $job_dir . '/db-done' ), false );

	// Stale PHASE_DONE must not be overwritten with PHASE_ERROR.
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'      => CloneStagingController::PHASE_DONE,
				'started_at' => time() - 7200,
				'progress'   => array( 'percent' => 100 ),
				'message'    => 'Website cloned successfully.',
				'lock_token' => $token,
			)
		)
	);
	touch( $job_dir . '/phase-state.json', time() - CloneStagingController::STALE_AFTER_SECONDS - 60 ); // phpcs:ignore
	$res = $controller->advance( false );
	eq( 'stale clone PHASE_DONE stays success', $res['status'], 'success' );
	eq( 'stale clone PHASE_DONE stays PHASE_DONE', $res['phase'], CloneStagingController::PHASE_DONE );
	rrmdir( $root );

	echo "\n-----------------------------------------\n";
	printf( "clone-controller tests: %d passed, %d failed\n", $PASS, $FAIL );
	exit( $FAIL > 0 ? 1 : 0 );
}
