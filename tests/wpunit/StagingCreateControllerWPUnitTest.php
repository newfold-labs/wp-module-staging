<?php

namespace NewfoldLabs\WP\Module\Staging;

use NewfoldLabs\WP\Module\Staging\Copy\CreateStagingController;
use function NewfoldLabs\WP\ModuleLoader\container;

require_once __DIR__ . '/StagingWPUnitTest.php';
require_once __DIR__ . '/StagingExecMock.php';
require_once __DIR__ . '/StagingCommandLockProbeStub.php';

/**
 * Tests the stepped, chunked staging create flow (CreateStagingController + Staging + StagingHealthCheck + StagingApi).
 *
 * @covers \NewfoldLabs\WP\Module\Staging\Copy\CreateStagingController
 * @covers \NewfoldLabs\WP\Module\Staging\Staging
 * @covers \NewfoldLabs\WP\Module\Staging\StagingHealthCheck
 * @covers \NewfoldLabs\WP\Module\Staging\StagingApi
 */
class StagingCreateControllerWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	/**
	 * A departed pid above pid_max on Linux and macOS, matching a bash verb that has exited.
	 */
	const DEPARTED_VERB_PID = 99999999;

	/**
	 * Staging instance under test.
	 *
	 * @var Staging
	 */
	private $staging;

	/**
	 * Temporary production directory.
	 *
	 * @var string|null
	 */
	private $temp_production_dir;

	/**
	 * Configure container and reset options/exec mocks.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$module_root = dirname( dirname( dirname( __DIR__ ) ) );
		$plugin      = (object) array(
			'url'      => 'https://test.local/',
			'dir'      => $module_root . '/',
			'basename' => 'bluehost/bluehost-wordpress-plugin.php',
			'id'       => 'bluehost',
			'name'     => 'Bluehost',
		);
		$container   = container();
		$container->set( 'plugin', $plugin );

		StagingWPUnitTest::$exec_responses    = array();
		StagingWPUnitTest::$executed_commands = array();
		wp_using_ext_object_cache( false );
		delete_option( 'staging_auth_token' );
		delete_option( 'staging_config' );
		delete_option( 'staging_environment' );

		$this->staging = new Staging( $container );
	}

	/**
	 * Clean up temp files, options, and cron hooks.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->tear_down_fixture_tree();

		StagingWPUnitTest::$exec_responses    = array();
		StagingWPUnitTest::$executed_commands = array();
		wp_clear_scheduled_hook( Staging::CONTENT_COPY_CRON_HOOK );
		delete_option( 'staging_auth_token' );
		delete_option( 'staging_config' );
		delete_option( 'staging_environment' );
		if ( file_exists( ABSPATH . '/nfd-private/nfd-staging.log' ) ) {
			wp_delete_file( ABSPATH . '/nfd-private/nfd-staging.log' );
		}
		parent::tearDown();
	}

	/**
	 * Stepped create hides half-built staging from stagingExists(), StagingHealthCheck, and getStagingDetails(),
	 * blocks conflicting commands, copies files in PHP, and exposes staging once finalize completes.
	 *
	 * @return void
	 */
	public function test_stepped_create_lifecycle_guards_and_completion() {
		$this->set_up_fixture_tree();

		// Pre-flight checkProductionBootstrap() runs one probe + one object-cache eviction via exec().
		$this->queue_bootstrap_ok( 1 );

		$controller = new CreateStagingController(
			$this->staging,
			function ( $verb, $token ) {
				if ( 'create_staging_setup' === $verb ) {
					$staging_dir = $this->temp_production_dir . '/staging/4242';
					wp_mkdir_p( $staging_dir . '/wp-content/uploads' );
					wp_mkdir_p( $staging_dir . '/wp-content/themes' );
					wp_mkdir_p( $staging_dir . '/wp-content/plugins' );
					update_option(
						'staging_config',
						array(
							'creation_date'  => 'Dec 1, 2026',
							'production_dir' => $this->temp_production_dir,
							'production_url' => 'https://test.local',
							'staging_dir'    => $staging_dir,
							'staging_url'    => 'https://test.local/staging/4242',
						)
					);
					$this->staging->getConfig( false );
					$this->simulate_bash_lock( $token );
					return array(
						'status'  => 'success',
						'message' => 'Staging setup complete.',
					);
				}

				if ( 'create_staging_db' === $verb ) {
					$this->simulate_bash_lock( $token );
					return array(
						'status'  => 'success',
						'message' => 'Staging database setup complete.',
					);
				}

				if ( 'create_staging_finalize' === $verb ) {
					$this->write_finalized_marker( $token );
					$this->release_simulated_bash_lock();
					return array(
						'status'  => 'success',
						'message' => 'Staging website created successfully.',
					);
				}

				return array(
					'status'  => 'error',
					'message' => 'Unexpected verb: ' . $verb,
				);
			}
		);

		// Step 1: setup runs and transitions into copy phase.
		$r1 = $controller->advance( true );
		$this->assertSame( 'running', $r1['status'] );
		$this->assertSame( CreateStagingController::PHASE_COPY, $r1['phase'] );

		// While in progress, stagingExists() stays false even though staging_dir exists on disk.
		$this->assertTrue( $this->staging->isCreateInProgress() );
		$this->assertFalse( $this->staging->stagingExists() );

		// StagingHealthCheck must not touch staging_config while create is in progress.
		$health = new StagingHealthCheck( $this->staging );
		$this->assertFalse( $health->maybe_repair() );
		$this->assertNotEmpty( get_option( 'staging_config' ) );

		// GET /staging reports createInProgress=true and stagingExists=false.
		$api     = new StagingApi( container() );
		$details = $api->getStagingDetails()->get_data();
		$this->assertTrue( $details['createInProgress'] );
		$this->assertFalse( $details['stagingExists'] );

		// Conflicting staging operations are refused while create is running.
		$blocked = $this->staging->destroyStaging();
		$this->assertInstanceOf( \WP_Error::class, $blocked );
		$this->assertSame( 'content_copy_in_progress', $blocked->get_error_code() );

		// Drive remaining phases (copy -> db -> finalize -> done).
		$guard = 0;
		$res   = $r1;
		while ( 'running' === $res['status'] && $guard < 20 ) {
			$res = $controller->advance( false );
			++$guard;
		}

		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DONE, $res['phase'] );
		$this->assertTrue( $res['stagingExists'] );
		$this->assertFalse( $res['createInProgress'] );
		$this->assertFalse( $this->staging->isCreateInProgress() );
		$this->assertTrue( $this->staging->stagingExists() );
		$this->assertFileExists( $this->temp_production_dir . '/staging/4242/wp-content/uploads/a.txt' );
	}

	/**
	 * Staging::getContentCopyStatus('create') and advanceContentCopy('create') accept type=create.
	 *
	 * @return void
	 */
	public function test_staging_copy_status_accepts_create_type() {
		$this->set_up_fixture_tree();

		$status = $this->staging->getContentCopyStatus( 'create' );
		$this->assertIsArray( $status );
		$this->assertSame( 'idle', $status['status'] );

		$invalid = $this->staging->getContentCopyStatus( 'not_a_type' );
		$this->assertInstanceOf( \WP_Error::class, $invalid );
		$this->assertSame( 'invalid_copy_type', $invalid->get_error_code() );
	}

	/**
	 * WP-Cron advances an in-progress create job and reschedules while still running.
	 *
	 * @return void
	 */
	public function test_cron_advances_in_progress_create_job() {
		$this->set_up_fixture_tree();

		$staging_dir = $this->temp_production_dir . '/staging/5151';
		wp_mkdir_p( $staging_dir . '/wp-content/uploads' );
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $staging_dir,
				'staging_url'    => 'https://test.local/staging/5151',
			)
		);
		$this->staging->getConfig( false );

		$token   = Staging::randomToken();
		$job_dir = $this->temp_production_dir . '/nfd-private/copy-create';
		wp_mkdir_p( $job_dir );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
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
		$this->simulate_bash_lock( $token );

		// Tick 1 completes CopyEngine enumeration and stays in PHASE_COPY.
		$this->staging->runContentCopyCron();
		$status = $this->staging->getContentCopyStatus( 'create' );
		$this->assertSame( 'running', $status['status'] );
		$this->assertSame( CreateStagingController::PHASE_COPY, $status['phase'] );
		$this->assertNotFalse( wp_next_scheduled( Staging::CONTENT_COPY_CRON_HOOK ) );

		// Tick 2 copies the fixture files and advances to PHASE_DB.
		$this->staging->runContentCopyCron();
		$status = $this->staging->getContentCopyStatus( 'create' );
		$this->assertSame( 'running', $status['status'] );
		$this->assertSame( CreateStagingController::PHASE_DB, $status['phase'] );
		$this->assertNotFalse( wp_next_scheduled( Staging::CONTENT_COPY_CRON_HOOK ) );
	}

	/**
	 * Real Staging::runCreateStagingVerb() -> Staging::runCommand() integration:
	 * drives all 3 bash verbs without a custom runner, preserves nfd-staging.log across every verb,
	 * shares one job lock token, and reuses staging_config on a retried create_staging_setup.
	 *
	 * @return void
	 */
	public function test_stepped_create_runs_through_staging_run_command_and_preserves_log() {
		$this->set_up_fixture_tree();

		$log_dir  = ABSPATH . '/nfd-private';
		$log_file = $log_dir . '/nfd-staging.log';
		wp_mkdir_p( $log_dir );
		file_put_contents( $log_file, "SENTINEL_CREATE_LOG\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->queue_bootstrap_ok( 1 );

		$created_staging_dir = '';
		$db_saw_copied_file  = false;
		$tokens_seen         = array();

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Staging setup complete."}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$created_staging_dir, &$tokens_seen ) {
				$cfg                 = get_option( 'staging_config' );
				$created_staging_dir = is_array( $cfg ) && ! empty( $cfg['staging_dir'] ) ? $cfg['staging_dir'] : '';
				wp_mkdir_p( $created_staging_dir . '/wp-content/uploads' );
				wp_mkdir_p( $created_staging_dir . '/wp-content/themes' );
				wp_mkdir_p( $created_staging_dir . '/wp-content/plugins' );
				$tok           = $this->token_from_command( $command );
				$tokens_seen[] = $tok;
				$this->simulate_bash_lock( $tok );
				$this->write_marker( 'setup-done', $tok );
			},
		);

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Staging database setup complete."}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$created_staging_dir, &$db_saw_copied_file, &$tokens_seen ) {
				$db_saw_copied_file = file_exists( $created_staging_dir . '/wp-content/uploads/a.txt' );
				$tok                = $this->token_from_command( $command );
				$tokens_seen[]      = $tok;
				$this->simulate_bash_lock( $tok );
				$this->write_marker( 'db-done', $tok );
			},
		);

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Staging website created successfully.","reload":"true"}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$tokens_seen ) {
				$tok           = $this->token_from_command( $command );
				$tokens_seen[] = $tok;
				$this->write_finalized_marker( $tok );
				$this->release_simulated_bash_lock();
			},
		);

		$controller = new CreateStagingController( $this->staging );
		$res        = $controller->advance( true );
		$guard      = 0;
		while ( 'running' === $res['status'] && $guard < 20 ) {
			$res = $controller->advance( false );
			++$guard;
		}

		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DONE, $res['phase'] );
		$this->assertTrue( $db_saw_copied_file );
		$this->assertCount( 3, $tokens_seen );
		$this->assertSame( $tokens_seen[0], $tokens_seen[1] );
		$this->assertSame( $tokens_seen[0], $tokens_seen[2] );

		// nfd-staging.log must NOT be wiped by stepped create verbs.
		$this->assertFileExists( $log_file );
		$this->assertStringContainsString( 'SENTINEL_CREATE_LOG', (string) file_get_contents( $log_file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// Retrying create_staging_setup must reuse existing staging_config for this production_dir
		// instead of generating a new random staging/<id>.
		$original_dir                        = get_option( 'staging_config' )['staging_dir'];
		StagingWPUnitTest::$exec_responses[] = array(
			'output' => array( '{"status":"success","message":"Staging setup complete."}' ),
			'status' => 0,
		);
		$retry_res                           = $this->staging->runCreateStagingVerb( 'create_staging_setup', Staging::randomToken() );
		$this->assertIsArray( $retry_res );
		$this->assertSame( $original_dir, get_option( 'staging_config' )['staging_dir'] );
	}

	/**
	 * Queue successful exec() responses for N bootstrap checks (each runs probe + cache eviction).
	 *
	 * @param int $checks Number of bootstrap checks expected.
	 *
	 * @return void
	 */
	private function queue_bootstrap_ok( $checks ) {
		for ( $i = 0; $i < $checks * 2; $i++ ) {
			StagingWPUnitTest::$exec_responses[] = array(
				'output' => array( '' ),
				'status' => 0,
			);
		}
	}

	/**
	 * Extract the trailing single-quoted lock token argument from a mocked shell command.
	 *
	 * @param string $command Shell command captured by exec() mock.
	 *
	 * @return string
	 */
	private function token_from_command( $command ) {
		preg_match_all( "/'([^']*)'/", $command, $matches );
		return ! empty( $matches[1] ) ? (string) end( $matches[1] ) : '';
	}

	/**
	 * Write a named completion marker inside copy-create.
	 *
	 * @param string $name  Marker filename.
	 * @param string $token Lock token.
	 *
	 * @return void
	 */
	private function write_marker( $name, $token ) {
		$dir = $this->temp_production_dir . '/nfd-private/copy-create';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $name, $token ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Build a temporary production fixture directory and point staging_config's production_dir at it.
	 *
	 * @return void
	 */
	private function set_up_fixture_tree() {
		$this->temp_production_dir = sys_get_temp_dir() . '/nfd-create-test-' . uniqid( '', true );
		wp_mkdir_p( $this->temp_production_dir . '/wp-content/uploads' );
		wp_mkdir_p( $this->temp_production_dir . '/wp-content/themes/t' );
		wp_mkdir_p( $this->temp_production_dir . '/wp-content/plugins/p' );
		file_put_contents( $this->temp_production_dir . '/wp-content/uploads/a.txt', 'hello' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->temp_production_dir . '/wp-content/themes/t/style.css', '/* t */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->temp_production_dir . '/wp-content/plugins/p/p.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		update_option( 'staging_environment', 'production' );
		update_option(
			'staging_config',
			array(
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => '',
				'staging_url'    => '',
			)
		);
		$this->staging->getConfig( false );
	}

	/**
	 * Write a simulated staging command lock file held by this job's token.
	 *
	 * @param string $token Lock token.
	 *
	 * @return void
	 */
	private function simulate_bash_lock( $token ) {
		$dir = $this->temp_production_dir . '/nfd-private';
		wp_mkdir_p( $dir );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/nfd-staging-command.lock',
			'active:' . time() . ':' . $token . ':' . self::DEPARTED_VERB_PID
		);
	}

	/**
	 * Write the finalize completion marker.
	 *
	 * @param string $token Lock token.
	 *
	 * @return void
	 */
	private function write_finalized_marker( $token ) {
		$dir = $this->temp_production_dir . '/nfd-private/copy-create';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/finalized', $token ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Remove the simulated lock file.
	 *
	 * @return void
	 */
	private function release_simulated_bash_lock() {
		$path = $this->temp_production_dir . '/nfd-private/nfd-staging-command.lock';
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Recursively remove the temp fixture directory.
	 *
	 * @return void
	 */
	private function tear_down_fixture_tree() {
		if ( empty( $this->temp_production_dir ) || ! is_dir( $this->temp_production_dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_production_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		rmdir( $this->temp_production_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		$this->temp_production_dir = null;
	}
}
