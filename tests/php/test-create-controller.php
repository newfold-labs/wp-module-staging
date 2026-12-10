<?php
/**
 * Standalone unit tests for CreateStagingController (includes/Copy/CreateStagingController.php).
 *
 * Exercises the real CreateStagingController, CopyEngine, and StagingCommandLock against real
 * temp directories using a lightweight Staging test double, so the full stepped-create state
 * machine runs directly via `php` without needing MySQL or wp-env.
 *
 * Run: php tests/php/test-create-controller.php   (or: composer test:php)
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
	 * Minimal Staging test double matching the public surface CreateStagingController calls.
	 */
	class Staging { // phpcs:ignore
		public $production_dir        = '';
		public $staging_dir           = '';
		public $production_url        = 'https://example.test';
		public $staging_url           = 'https://example.test/staging/4242';
		public $creation_date         = 'Dec 1, 2026';
		public $environment           = 'production';
		public $is_production         = true;
		public $bootstrap_result      = true;
		public $withdrawn_tokens      = array();

		public function getProductionDir() {
			return $this->production_dir;
		}
		public function getStagingDir() {
			return $this->staging_dir;
		}
		public function getProductionUrl() {
			return $this->production_url;
		}
		public function getStagingUrl() {
			return $this->staging_url;
		}
		public function getCreationDate() {
			return $this->creation_date;
		}
		public function getEnvironment() {
			return $this->environment;
		}
		public function getProductionScreenshotUrl() {
			return '';
		}
		public function getStagingScreenshotUrl() {
			return '';
		}
		public function isProduction() {
			return $this->is_production;
		}
		public function getConfig( $cache = true ) {
			return array(
				'production_dir' => $this->production_dir,
				'staging_dir'    => $this->staging_dir,
				'production_url' => $this->production_url,
				'staging_url'    => $this->staging_url,
				'creation_date'  => $this->creation_date,
			);
		}
		public function stagingExists() {
			return ! empty( $this->staging_dir ) && file_exists( $this->staging_dir );
		}
		public function checkProductionBootstrap() {
			return $this->bootstrap_result;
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
	require $inc . 'Copy/CreateStagingController.php';

	use NewfoldLabs\WP\Module\Staging\Staging;
	use NewfoldLabs\WP\Module\Staging\StagingCommandLock;
	use NewfoldLabs\WP\Module\Staging\Copy\CreateStagingController;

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
		$root = sys_get_temp_dir() . '/create-ctrl-test-' . getmypid() . '-' . $name . '-' . wp_rand_simple();
		$prod = $root . '/prod';
		mkdir( $prod . '/wp-content/uploads', 0755, true ); // phpcs:ignore
		mkdir( $prod . '/wp-content/themes/my-theme', 0755, true ); // phpcs:ignore
		mkdir( $prod . '/wp-content/plugins/my-plugin', 0755, true ); // phpcs:ignore
		file_put_contents( $prod . '/wp-content/uploads/photo.txt', 'hello-upload' ); // phpcs:ignore
		file_put_contents( $prod . '/wp-content/themes/my-theme/style.css', '/* theme */' ); // phpcs:ignore
		file_put_contents( $prod . '/wp-content/plugins/my-plugin/plugin.php', '<?php // plugin' ); // phpcs:ignore
		return array( $root, $prod );
	}
	function wp_rand_simple() { // phpcs:ignore
		return mt_rand( 10000, 99999 ); // phpcs:ignore
	}
	function write_bash_lock( $prod, $token, $pid = 99999999 ) { // phpcs:ignore
		$dir = $prod . '/nfd-private';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true ); // phpcs:ignore
		}
		file_put_contents( $dir . '/nfd-staging-command.lock', 'active:' . time() . ':' . $token . ':' . $pid ); // phpcs:ignore
	}

	// =========================================================================
	echo "== happy path: setup -> copy -> db -> finalize -> done ==\n";
	list( $root, $prod ) = make_fixture( 'happy' );
	$staging_dir         = $prod . '/staging/4242';
	$staging             = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = '';

	$verbs_called = array();
	$db_saw_files = false;
	$controller   = new CreateStagingController(
		$staging,
		function ( $verb, $token ) use ( &$verbs_called, &$db_saw_files, $staging, $prod, $staging_dir ) {
			$verbs_called[] = $verb;
			if ( 'create_staging_setup' === $verb ) {
				mkdir( $staging_dir . '/wp-content/uploads', 0755, true ); // phpcs:ignore
				mkdir( $staging_dir . '/wp-content/themes', 0755, true ); // phpcs:ignore
				mkdir( $staging_dir . '/wp-content/plugins', 0755, true ); // phpcs:ignore
				$staging->staging_dir = $staging_dir;
				write_bash_lock( $prod, $token );
				return array( 'status' => 'success', 'message' => 'Setup done.' );
			}
			if ( 'create_staging_db' === $verb ) {
				$db_saw_files = is_file( $staging_dir . '/wp-content/uploads/photo.txt' )
					&& is_file( $staging_dir . '/wp-content/themes/my-theme/style.css' )
					&& is_file( $staging_dir . '/wp-content/plugins/my-plugin/plugin.php' );
				write_bash_lock( $prod, $token );
				return array( 'status' => 'success', 'message' => 'DB done.' );
			}
			if ( 'create_staging_finalize' === $verb ) {
				file_put_contents( $prod . '/nfd-private/copy-create/finalized', $token ); // phpcs:ignore
				@unlink( $prod . '/nfd-private/nfd-staging-command.lock' ); // phpcs:ignore
				return array( 'status' => 'success', 'message' => 'Created.' );
			}
			return array( 'status' => 'error', 'message' => 'Unexpected verb ' . $verb );
		}
	);

	eq( 'idle before start', $controller->isInProgress(), false );
	$r1 = $controller->advance( true );
	eq( 'after setup: running', $r1['status'], 'running' );
	eq( 'after setup: phase is copy', $r1['phase'], CreateStagingController::PHASE_COPY );
	eq( 'inProgress during copy', $controller->isInProgress(), true );

	$guard = 0;
	$res   = $r1;
	while ( 'running' === $res['status'] && $guard < 20 ) {
		$res = $controller->advance( false );
		++$guard;
	}

	eq( 'completed with success', $res['status'], 'success' );
	eq( 'final phase is done', $res['phase'], CreateStagingController::PHASE_DONE );
	eq( 'stagingExists true in completion envelope', $res['stagingExists'], true );
	eq( 'createInProgress false in completion envelope', $res['createInProgress'], false );
	eq( 'stagingUrl populated in completion envelope', $res['stagingUrl'], $staging->staging_url );
	eq( 'not inProgress after done', $controller->isInProgress(), false );
	eq( 'verbs ran in exact order', $verbs_called, array( 'create_staging_setup', 'create_staging_db', 'create_staging_finalize' ) );
	eq( 'copy completed before db verb ran', $db_saw_files, true );
	eq( 'uploaded file matches source', file_get_contents( $staging_dir . '/wp-content/uploads/photo.txt' ), 'hello-upload' ); // phpcs:ignore
	eq( 'finalized marker cleaned up', file_exists( $prod . '/nfd-private/copy-create/finalized' ), false );
	$happy_log = is_file( $prod . '/nfd-private/nfd-staging.log' ) ? file_get_contents( $prod . '/nfd-private/nfd-staging.log' ) : ''; // phpcs:ignore
	eq( 'happy path writes copy progress to nfd-staging.log', false !== strpos( $happy_log, '[INFO] [create_staging_copy]' ), true );
	rrmdir( $root );

	// =========================================================================
	echo "== pre-flight checks block invalid start before invoking bash ==\n";
	list( $root, $prod ) = make_fixture( 'preflight' );
	$staging             = new Staging();
	$staging->production_dir = $prod;
	$staging->is_production  = false;
	$called                  = 0;
	$controller              = new CreateStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'success' );
		}
	);
	$res = $controller->advance( true );
	eq( 'non-production returns error', $res['status'], 'error' );
	eq( 'bash verb not called on non-production', $called, 0 );

	$staging->is_production    = true;
	$staging->bootstrap_result = new WP_Error( 'bootstrap_fatal', 'Plugin fatal detected.' );
	$res                       = $controller->advance( true );
	eq( 'bootstrap failure returns error', $res['status'], 'error' );
	eq( 'bootstrap failure message preserved', $res['message'], 'Plugin fatal detected.' );
	eq( 'bash verb not called on bootstrap failure', $called, 0 );

	$staging->bootstrap_result = true;
	mkdir( $prod . '/staging/9999', 0755, true ); // phpcs:ignore
	$staging->staging_dir = $prod . '/staging/9999';
	$res                  = $controller->advance( true );
	eq( 'existing staging dir returns error', $res['status'], 'error' );
	eq( 'bash verb not called when staging exists', $called, 0 );
	rrmdir( $root );

	// =========================================================================
	echo "== orphan finalize recovery: marker proves completion after FPM timeout ==\n";
	list( $root, $prod ) = make_fixture( 'orphan_fin' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;

	$token   = Staging::randomToken();
	$job_dir = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'              => CreateStagingController::PHASE_FINALIZE,
				'started_at'         => time(),
				'progress'           => array( 'percent' => 100 ),
				'message'            => '',
				'lock_token'         => $token,
				'staging_dir'        => $staging_dir,
				'finalize_attempted' => true,
			)
		)
	);
	// Verb wrote marker and released the lock before PHP request died.
	file_put_contents( $job_dir . '/finalized', $token ); // phpcs:ignore

	$called     = 0;
	$controller = new CreateStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'error', 'message' => 'Should not run again' );
		}
	);
	$res = $controller->advance( false );
	eq( 'orphan finalize recovers as success', $res['status'], 'success' );
	eq( 'orphan finalize marks PHASE_DONE', $res['phase'], CreateStagingController::PHASE_DONE );
	eq( 'orphan finalize does not re-run bash verb', $called, 0 );
	rrmdir( $root );

	// =========================================================================
	echo "== live own verb stays running even when restart=true retries after gateway timeout ==\n";
	list( $root, $prod ) = make_fixture( 'live_step' );
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$token                   = Staging::randomToken();
	$job_dir                 = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		)
	);
	// Current PHP pid is alive, simulating an active bash child holding our token.
	write_bash_lock( $prod, $token, getmypid() );

	$called     = 0;
	$controller = new CreateStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'error', 'message' => 'Staging action is locked by another command.' );
		}
	);
	$res = $controller->advance( true );
	eq( 'restart while own verb alive reports running', $res['status'], 'running' );
	eq( 'restart while own verb alive does not invoke cleanup/setup', $called, 0 );
	rrmdir( $root );

	// =========================================================================
	echo "== lock loss during copy fails closed without calling cleanup ==\n";
	list( $root, $prod ) = make_fixture( 'lock_lost' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;

	$token   = Staging::randomToken();
	$job_dir = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_COPY,
				'started_at'      => time(),
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
			)
		)
	);
	// Foreign token owns the lock now.
	write_bash_lock( $prod, Staging::randomToken(), getmypid() );

	$cleanup_called = false;
	$controller     = new CreateStagingController(
		$staging,
		function ( $verb ) use ( &$cleanup_called ) {
			if ( 'create_staging_cleanup' === $verb ) {
				$cleanup_called = true;
			}
			return array( 'status' => 'success' );
		}
	);
	$res = $controller->advance( false );
	eq( 'lock loss returns error', $res['status'], 'error' );
	eq( 'lock loss does not run cleanup over foreign lock', $cleanup_called, false );
	rrmdir( $root );

	// =========================================================================
	echo "== PHP copy failure invokes create_staging_cleanup and releases lock ==\n";
	list( $root, $prod ) = make_fixture( 'copy_fail' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	// Make a corrupt manifest line so CopyEngine fails closed immediately on advance().
	$token   = Staging::randomToken();
	$job_dir = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( $job_dir . '/manifest.list', "NOT_A_VALID_LINE\n" ); // phpcs:ignore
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
				'phase'           => CreateStagingController::PHASE_COPY,
				'started_at'      => time(),
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
			)
		)
	);
	write_bash_lock( $prod, $token );

	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;

	$cleanup_verbs = array();
	$controller    = new CreateStagingController(
		$staging,
		function ( $verb ) use ( &$cleanup_verbs ) {
			$cleanup_verbs[] = $verb;
			return array( 'status' => 'success', 'message' => 'Cleaned up.' );
		}
	);
	$res = $controller->advance( false );
	eq( 'copy error returns error', $res['status'], 'error' );
	eq( 'copy error calls create_staging_cleanup', $cleanup_verbs, array( 'create_staging_cleanup' ) );
	eq( 'compat channel withdrawn on failure', in_array( $token, $staging->withdrawn_tokens, true ), true );
	$err_log = is_file( $prod . '/nfd-private/nfd-staging.log' ) ? file_get_contents( $prod . '/nfd-private/nfd-staging.log' ) : ''; // phpcs:ignore
	eq( 'copy error writes ERROR line to nfd-staging.log', false !== strpos( $err_log, '[ERROR] [create_staging_copy]' ), true );
	rrmdir( $root );

	// =========================================================================
	echo "== stale abandoned job stops reporting inProgress and cleans up on restart ==\n";
	list( $root, $prod ) = make_fixture( 'stale' );
	$staging_dir         = $prod . '/staging/4242';
	$staging             = new Staging();
	$staging->production_dir = $prod;
	$token                   = Staging::randomToken();
	$job_dir                 = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_COPY,
				'started_at'      => time() - 7200,
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
			)
		)
	);
	touch( $job_dir . '/phase-state.json', time() - CreateStagingController::STALE_AFTER_SECONDS - 60 ); // phpcs:ignore

	$verbs_called = array();
	$controller   = new CreateStagingController(
		$staging,
		function ( $verb, $t ) use ( &$verbs_called, $staging, $prod, $staging_dir ) {
			$verbs_called[] = $verb;
			if ( 'create_staging_setup' === $verb ) {
				mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
				$staging->staging_dir = $staging_dir;
				write_bash_lock( $prod, $t );
			}
			return array( 'status' => 'success', 'message' => 'OK' );
		}
	);
	eq( 'stale job is not inProgress', $controller->isInProgress(), false );
	eq( 'stale uncleaned create still reports hasIncompleteStaging', $controller->hasIncompleteStaging(), true );
	$res = $controller->advance( true );
	eq( 'restart after stale job runs cleanup then setup', $verbs_called, array( 'create_staging_cleanup', 'create_staging_setup' ) );
	eq( 'restart after stale job enters copy phase', $res['phase'], CreateStagingController::PHASE_COPY );
	rrmdir( $root );

	// =========================================================================
	echo "== stale PHASE_DONE job is never overwritten as PHASE_ERROR ==\n";
	list( $root, $prod ) = make_fixture( 'stale_done' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;
	$job_dir                 = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'      => CreateStagingController::PHASE_DONE,
				'started_at' => time() - 7200,
				'progress'   => array( 'percent' => 100 ),
				'message'    => 'Staging website created successfully.',
				'lock_token' => Staging::randomToken(),
			)
		)
	);
	touch( $job_dir . '/phase-state.json', time() - CreateStagingController::STALE_AFTER_SECONDS - 60 ); // phpcs:ignore

	$controller = new CreateStagingController(
		$staging,
		function () {
			return array( 'status' => 'error', 'message' => 'Should not run' );
		}
	);
	$res = $controller->advance( false );
	eq( 'stale PHASE_DONE stays success', $res['status'], 'success' );
	eq( 'stale PHASE_DONE stays PHASE_DONE', $res['phase'], CreateStagingController::PHASE_DONE );
	eq( 'completed create does not report hasIncompleteStaging', $controller->hasIncompleteStaging(), false );
	rrmdir( $root );

	// =========================================================================
	echo "== stale non-restart advance runs cleanup and tracks needs_cleanup if cleanup fails ==\n";
	list( $root, $prod ) = make_fixture( 'stale_poll' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;
	$token                   = Staging::randomToken();
	$job_dir                 = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_COPY,
				'started_at'      => time() - 7200,
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
			)
		)
	);
	touch( $job_dir . '/phase-state.json', time() - CreateStagingController::STALE_AFTER_SECONDS - 60 ); // phpcs:ignore

	$verbs_called = array();
	$fail_cleanup = true;
	$controller   = new CreateStagingController(
		$staging,
		function ( $verb, $t ) use ( &$verbs_called, &$fail_cleanup, $staging, $prod, $staging_dir ) {
			$verbs_called[] = $verb;
			if ( 'create_staging_cleanup' === $verb ) {
				if ( $fail_cleanup ) {
					return array( 'status' => 'error', 'message' => 'Temp cleanup failure' );
				}
				rrmdir( $staging_dir );
				$staging->staging_dir = '';
				return array( 'status' => 'success', 'message' => 'Cleaned' );
			}
			if ( 'create_staging_setup' === $verb ) {
				mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
				$staging->staging_dir = $staging_dir;
				write_bash_lock( $prod, $t );
				return array( 'status' => 'success', 'message' => 'OK' );
			}
			return array( 'status' => 'success' );
		}
	);
	$res = $controller->advance( false );
	eq( 'stale poll transitions to error', $res['status'], 'error' );
	eq( 'stale poll attempts cleanup', $verbs_called, array( 'create_staging_cleanup' ) );
	eq( 'failed cleanup keeps hasIncompleteStaging true', $controller->hasIncompleteStaging(), true );

	$fail_cleanup = false;
	$verbs_called = array();
	$res2         = $controller->advance( true );
	eq( 'subsequent restart retries cleanup before setup', $verbs_called, array( 'create_staging_cleanup', 'create_staging_setup' ) );
	eq( 'subsequent restart enters copy phase', $res2['phase'], CreateStagingController::PHASE_COPY );
	rrmdir( $root );

	// =========================================================================
	echo "== PHASE_SETUP and PHASE_DB timeout recovery via completion markers and live-verb pre-check ==\n";
	list( $root, $prod ) = make_fixture( 'markers' );
	$staging_dir         = $prod . '/staging/4242';
	mkdir( $staging_dir . '/wp-content', 0755, true ); // phpcs:ignore
	$staging                 = new Staging();
	$staging->production_dir = $prod;
	$staging->staging_dir    = $staging_dir;
	$token                   = Staging::randomToken();
	$job_dir                 = $prod . '/nfd-private/copy-create';
	mkdir( $job_dir, 0755, true ); // phpcs:ignore

	// Case A: live own verb in PHASE_SETUP on restart=false does NOT invoke create_staging_setup.
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'progress'        => array(),
				'message'         => '',
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		)
	);
	write_bash_lock( $prod, $token, getmypid() );
	$called     = 0;
	$controller = new CreateStagingController(
		$staging,
		function () use ( &$called ) {
			++$called;
			return array( 'status' => 'error', 'message' => 'Should not run' );
		}
	);
	$res = $controller->advance( false );
	eq( 'PHASE_SETUP poll while own verb live reports running', $res['status'], 'running' );
	eq( 'PHASE_SETUP poll while own verb live skips callVerb', $called, 0 );

	// Case B: setup-done marker advances PHASE_SETUP straight to PHASE_COPY without re-running setup.
	write_bash_lock( $prod, $token );
	file_put_contents( $job_dir . '/setup-done', $token ); // phpcs:ignore
	$res = $controller->advance( false );
	eq( 'setup-done marker advances straight to copy', $res['phase'], CreateStagingController::PHASE_COPY );
	eq( 'setup-done marker does not re-run setup verb', $called, 0 );
	eq( 'setup-done marker deleted after transition', file_exists( $job_dir . '/setup-done' ), false );

	// Case C: db-done marker advances PHASE_DB straight to PHASE_FINALIZE without re-running db.
	file_put_contents( // phpcs:ignore
		$job_dir . '/phase-state.json',
		wp_json_encode(
			array(
				'phase'           => CreateStagingController::PHASE_DB,
				'started_at'      => time(),
				'progress'        => array( 'percent' => 100 ),
				'message'         => '',
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
				'db_attempted'    => true,
			)
		)
	);
	file_put_contents( $job_dir . '/db-done', $token ); // phpcs:ignore
	$res = $controller->advance( false );
	eq( 'db-done marker advances straight to finalize', $res['phase'], CreateStagingController::PHASE_FINALIZE );
	eq( 'db-done marker does not re-run db verb', $called, 0 );
	eq( 'db-done marker deleted after transition', file_exists( $job_dir . '/db-done' ), false );
	rrmdir( $root );

	echo "\n-----------------------------------------\n";
	printf( "create-controller tests: %d passed, %d failed\n", $PASS, $FAIL );
	exit( $FAIL > 0 ? 1 : 0 );
}
