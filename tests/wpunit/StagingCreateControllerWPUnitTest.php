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
 * @covers \NewfoldLabs\WP\Module\Staging\Copy\AbstractSteppedCopyController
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
	 * Pre-flight checks fail cleanly when not on production, when staging already exists,
	 * or when the production bootstrap probe fails; advancing an errored job stays in error.
	 *
	 * @return void
	 */
	public function test_preflight_failures_and_error_phase_handling() {
		$this->set_up_fixture_tree();

		$calls      = array();
		$controller = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls ) {
				$calls[] = $verb;
				return array( 'status' => 'success' );
			}
		);

		// 1. Not on production environment.
		update_option( 'staging_environment', 'staging' );
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_ERROR, $res['phase'] );
		$this->assertEmpty( $calls );

		// Advancing an already-errored job returns the error envelope without running verbs.
		$again = $controller->advance( false );
		$this->assertSame( 'error', $again['status'] );
		$this->assertSame( CreateStagingController::PHASE_ERROR, $again['phase'] );
		$this->assertEmpty( $calls );

		// 2. Staging directory already exists on disk.
		update_option( 'staging_environment', 'production' );
		$existing_dir = $this->temp_production_dir . '/staging/already-here';
		wp_mkdir_p( $existing_dir );
		update_option(
			'staging_config',
			array(
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $existing_dir,
				'staging_url'    => 'https://test.local/staging/already-here',
			)
		);
		$this->staging->getConfig( false );
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
		$this->assertStringContainsString( 'already exists', $res['message'] );
		$this->assertEmpty( $calls );

		// 3. Production bootstrap check failure.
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
		$this->queue_bootstrap_fail();
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_ERROR, $res['phase'] );
		$this->assertEmpty( $calls );
	}

	/**
	 * Step markers (setup-done, db-done, finalized) and live own-PID checks recover safely
	 * without re-running completed verbs or clobbering a live bash worker.
	 *
	 * @return void
	 */
	public function test_step_markers_and_live_pid_recovery() {
		$this->set_up_fixture_tree();

		$staging_dir = $this->temp_production_dir . '/staging/6161';
		wp_mkdir_p( $staging_dir . '/wp-content/uploads' );
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $staging_dir,
				'staging_url'    => 'https://test.local/staging/6161',
			)
		);
		$this->staging->getConfig( false );

		$token      = Staging::randomToken();
		$calls      = array();
		$controller = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls ) {
				$calls[] = $verb;
				return array(
					'status'  => 'error',
					'message' => 'Simulated timeout in ' . $verb,
				);
			}
		);

		// Setup: own live pid stays running without calling create_staging_setup.
		$this->write_phase_state(
			array(
				'phase'           => CreateStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_SETUP, $res['phase'] );
		$this->assertEmpty( $calls );

		// Setup: setup-done marker advances directly to PHASE_COPY without re-running verb.
		$this->simulate_bash_lock( $token );
		$this->write_marker( 'setup-done', $token );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_COPY, $res['phase'] );
		$this->assertEmpty( $calls );

		// DB: own live pid stays running without re-running create_staging_db.
		$this->write_phase_state(
			array(
				'phase'           => CreateStagingController::PHASE_DB,
				'started_at'      => time(),
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
				'db_attempted'    => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DB, $res['phase'] );
		$this->assertEmpty( $calls );

		// DB: db-done marker advances directly to PHASE_FINALIZE without re-running verb.
		$this->simulate_bash_lock( $token );
		$this->write_marker( 'db-done', $token );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_FINALIZE, $res['phase'] );
		$this->assertEmpty( $calls );

		// Finalize: own live pid stays running without re-running create_staging_finalize.
		$this->write_phase_state(
			array(
				'phase'              => CreateStagingController::PHASE_FINALIZE,
				'started_at'         => time(),
				'lock_token'         => $token,
				'staging_dir'        => $staging_dir,
				'setup_attempted'    => true,
				'db_attempted'       => true,
				'finalize_attempted' => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_FINALIZE, $res['phase'] );
		$this->assertEmpty( $calls );

		// Finalize: finalized marker completes PHASE_DONE even after lock is gone.
		$this->release_simulated_bash_lock();
		$this->write_finalized_marker( $token );
		$this->assertFalse( $controller->hasIncompleteStaging() );
		$res = $controller->advance( false );
		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DONE, $res['phase'] );
		$this->assertEmpty( $calls );
	}

	/**
	 * Stale active create jobs honor finalized markers, clean up stale copies, keep failed-cleanup
	 * creates hidden via hasIncompleteStaging(), retry cleanup on restart, and never clobber PHASE_DONE.
	 *
	 * @return void
	 */
	public function test_stale_job_handling_and_has_incomplete_staging_gating() {
		$this->set_up_fixture_tree();

		$staging_dir = $this->temp_production_dir . '/staging/7171';
		wp_mkdir_p( $staging_dir . '/wp-content/uploads' );
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $staging_dir,
				'staging_url'    => 'https://test.local/staging/7171',
			)
		);
		$this->staging->getConfig( false );

		$token        = Staging::randomToken();
		$cleanup_fail = true;
		$calls        = array();
		$controller   = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls, &$cleanup_fail ) {
				$calls[] = $verb;
				if ( 'create_staging_cleanup' === $verb && $cleanup_fail ) {
					return array(
						'status'  => 'error',
						'message' => 'Cleanup failed temporarily.',
					);
				}
				return array(
					'status'  => 'success',
					'message' => 'ok',
				);
			}
		);

		// 1. Stale PHASE_COPY keeps hasIncompleteStaging() true and runs cleanup on advance().
		$this->write_phase_state(
			array(
				'phase'           => CreateStagingController::PHASE_COPY,
				'started_at'      => time() - 7200,
				'lock_token'      => $token,
				'staging_dir'     => $staging_dir,
				'setup_attempted' => true,
			),
			time() - 7200
		);
		$this->assertTrue( $controller->hasIncompleteStaging() );
		$this->assertFalse( $this->staging->stagingExists() );

		$res = $controller->advance( false );
		$this->assertSame( 'error', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_ERROR, $res['phase'] );
		$this->assertSame( array( 'create_staging_cleanup' ), $calls );
		// Because cleanup failed, needs_cleanup remains true and staging stays hidden.
		$this->assertTrue( $controller->hasIncompleteStaging() );
		$this->assertFalse( $this->staging->stagingExists() );

		// Restart retries cleanup in beforeResetLocked() before starting the new job.
		$cleanup_fail = false;
		$calls        = array();
		$this->queue_bootstrap_ok( 1 );
		// Remove existing staging dir only when cleanup succeeds on restart.
		$restart_controller = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls, $staging_dir ) {
				$calls[] = $verb;
				if ( 'create_staging_cleanup' === $verb && is_dir( $staging_dir ) ) {
					rmdir( $staging_dir . '/wp-content/uploads' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
					rmdir( $staging_dir . '/wp-content' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
					rmdir( $staging_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
				return array(
					'status'  => 'error',
					'message' => 'stop after cleanup',
				);
			}
		);
		$restart_controller->advance( true );
		$this->assertSame( 'create_staging_cleanup', $calls[0] );

		// 2. Stale PHASE_FINALIZE with finalized marker finishes cleanly instead of failing.
		wp_mkdir_p( $staging_dir );
		$token2 = Staging::randomToken();
		$this->write_phase_state(
			array(
				'phase'              => CreateStagingController::PHASE_FINALIZE,
				'started_at'         => time() - 7200,
				'lock_token'         => $token2,
				'staging_dir'        => $staging_dir,
				'setup_attempted'    => true,
				'finalize_attempted' => true,
			),
			time() - 7200
		);
		$this->write_finalized_marker( $token2 );
		$calls = array();
		$res   = $controller->advance( false );
		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DONE, $res['phase'] );
		$this->assertEmpty( $calls );
		$this->assertFalse( $controller->hasIncompleteStaging() );

		// 3. Stale PHASE_DONE is never expired into PHASE_ERROR on advance(false).
		touch( $this->temp_production_dir . '/nfd-private/copy-create/phase-state.json', time() - 7200 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		$done_res = $controller->advance( false );
		$this->assertSame( 'success', $done_res['status'] );
		$this->assertSame( CreateStagingController::PHASE_DONE, $done_res['phase'] );
		$status = $controller->status();
		$this->assertSame( 'success', $status['status'] );
	}

	/**
	 * Lock loss during copy/db/finalize and verb failures during setup/db/finalize fail safely
	 * and trigger cleanup when a staging directory exists on disk.
	 *
	 * @return void
	 */
	public function test_lock_loss_and_verb_failures_trigger_cleanup() {
		$this->set_up_fixture_tree();

		$staging_dir = $this->temp_production_dir . '/staging/8181';
		wp_mkdir_p( $staging_dir . '/wp-content/uploads' );
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $staging_dir,
				'staging_url'    => 'https://test.local/staging/8181',
			)
		);
		$this->staging->getConfig( false );

		$token = Staging::randomToken();
		$calls = array();

		$controller = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls ) {
				$calls[] = $verb;
				if ( 'create_staging_cleanup' === $verb ) {
					return array( 'status' => 'success' );
				}
				return array(
					'status'  => 'error',
					'message' => 'Verb failed: ' . $verb,
				);
			}
		);

		// Lock lost during PHASE_COPY, PHASE_DB, and PHASE_FINALIZE fails cleanly.
		foreach ( array( CreateStagingController::PHASE_COPY, CreateStagingController::PHASE_DB, CreateStagingController::PHASE_FINALIZE ) as $phase ) {
			$calls = array();
			$this->write_phase_state(
				array(
					'phase'           => $phase,
					'started_at'      => time(),
					'lock_token'      => $token,
					'staging_dir'     => $staging_dir,
					'setup_attempted' => true,
				)
			);
			$this->simulate_bash_lock( Staging::randomToken() );
			$res = $controller->advance( false );
			$this->assertSame( 'error', $res['status'] );
			$this->assertStringContainsString( 'lost its lock', $res['message'] );
			$this->assertEmpty( $calls );
		}

		// Verb failures in setup, db, and finalize invoke create_staging_cleanup when staging_dir exists.
		$phase_verbs = array(
			CreateStagingController::PHASE_SETUP    => 'create_staging_setup',
			CreateStagingController::PHASE_DB       => 'create_staging_db',
			CreateStagingController::PHASE_FINALIZE => 'create_staging_finalize',
		);
		foreach ( $phase_verbs as $phase => $expected_verb ) {
			$calls = array();
			$this->write_phase_state(
				array(
					'phase'           => $phase,
					'started_at'      => time(),
					'lock_token'      => $token,
					'staging_dir'     => $staging_dir,
					'setup_attempted' => true,
				)
			);
			$this->simulate_bash_lock( $token );
			$res = $controller->advance( false );
			$this->assertSame( 'error', $res['status'] );
			$this->assertSame( array( $expected_verb, 'create_staging_cleanup' ), $calls );
		}

		// Setup succeeding without actually creating staging_dir fails and triggers cleanup.
		$calls            = array();
		$missing_dir      = $this->temp_production_dir . '/staging/missing-dir';
		$empty_controller = new CreateStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls, $missing_dir ) {
				$calls[] = $verb;
				if ( 'create_staging_setup' === $verb ) {
					update_option(
						'staging_config',
						array(
							'production_dir' => $this->temp_production_dir,
							'production_url' => 'https://test.local',
							'staging_dir'    => $missing_dir,
							'staging_url'    => 'https://test.local/staging/missing-dir',
						)
					);
				}
				return array( 'status' => 'success' );
			}
		);
		$this->write_phase_state(
			array(
				'phase'           => CreateStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		);
		$res = $empty_controller->advance( false );
		$this->assertSame( 'error', $res['status'] );
		$this->assertStringContainsString( 'not created during setup', $res['message'] );
		$this->assertSame( array( 'create_staging_setup', 'create_staging_cleanup' ), $calls );
	}

	/**
	 * Queue a failing exec() response for one bootstrap check (probe fatal + cache eviction).
	 *
	 * @return void
	 */
	private function queue_bootstrap_fail() {
		StagingWPUnitTest::$exec_responses[] = array(
			'output' => array( 'PHP Fatal error: broken plugin' ),
			'status' => 255,
		);
		StagingWPUnitTest::$exec_responses[] = array(
			'output' => array( '' ),
			'status' => 0,
		);
	}

	/**
	 * Persist a phase-state.json file inside copy-create, optionally backdating its mtime.
	 *
	 * @param array    $state State payload.
	 * @param int|null $mtime Optional mtime override.
	 *
	 * @return void
	 */
	private function write_phase_state( array $state, $mtime = null ) {
		$dir = $this->temp_production_dir . '/nfd-private/copy-create';
		wp_mkdir_p( $dir );
		$path = $dir . '/phase-state.json';
		file_put_contents( $path, wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( null !== $mtime ) {
			touch( $path, $mtime ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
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
	 * @param int    $pid   Recorded worker PID (defaults to a departed PID).
	 *
	 * @return void
	 */
	private function simulate_bash_lock( $token, $pid = self::DEPARTED_VERB_PID ) {
		$dir = $this->temp_production_dir . '/nfd-private';
		wp_mkdir_p( $dir );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/nfd-staging-command.lock',
			'active:' . time() . ':' . $token . ':' . (int) $pid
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
