<?php

namespace NewfoldLabs\WP\Module\Staging;

use NewfoldLabs\WP\Module\Staging\Copy\CloneStagingController;
use function NewfoldLabs\WP\ModuleLoader\container;

require_once __DIR__ . '/StagingWPUnitTest.php';
require_once __DIR__ . '/StagingExecMock.php';
require_once __DIR__ . '/StagingCommandLockProbeStub.php';

/**
 * Tests the stepped, chunked clone flow (CloneStagingController + Staging + StagingApi).
 *
 * @covers \NewfoldLabs\WP\Module\Staging\Copy\AbstractSteppedCopyController
 * @covers \NewfoldLabs\WP\Module\Staging\Copy\CloneStagingController
 * @covers \NewfoldLabs\WP\Module\Staging\Staging
 * @covers \NewfoldLabs\WP\Module\Staging\StagingApi
 */
class StagingCloneControllerWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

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
	 * Temporary staging directory.
	 *
	 * @var string|null
	 */
	private $temp_staging_dir;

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
	 * Stepped clone drives setup -> delta copy -> db -> finalize -> done, blocks conflicting
	 * commands, surfaces cloneInProgress in GET /staging, and cleans up after completion.
	 *
	 * @return void
	 */
	public function test_stepped_clone_lifecycle_guards_and_completion() {
		$this->set_up_fixture_tree();

		// Pre-flight checks both production and staging bootstrap (2 checks x 2 exec() calls each).
		$this->queue_bootstrap_ok( 2 );

		$controller = new CloneStagingController(
			$this->staging,
			function ( $verb, $token ) {
				if ( 'clone_staging_setup' === $verb ) {
					$this->simulate_bash_lock( $token );
					return array(
						'status'  => 'success',
						'message' => 'Clone setup complete.',
					);
				}

				if ( 'clone_staging_db' === $verb ) {
					$this->simulate_bash_lock( $token );
					return array(
						'status'  => 'success',
						'message' => 'Clone database setup complete.',
					);
				}

				if ( 'clone_staging_finalize' === $verb ) {
					$this->write_finalized_marker( $token );
					$this->release_simulated_bash_lock();
					return array(
						'status'  => 'success',
						'message' => 'Website cloned successfully.',
					);
				}

				return array(
					'status'  => 'error',
					'message' => 'Unexpected verb: ' . $verb,
				);
			}
		);

		$r1 = $controller->advance( true );
		$this->assertSame( 'running', $r1['status'] );
		$this->assertSame( CloneStagingController::PHASE_COPY, $r1['phase'] );
		$this->assertTrue( $this->staging->isCloneInProgress() );

		// GET /staging exposes cloneInProgress=true while running.
		$api     = new StagingApi( container() );
		$details = $api->getStagingDetails()->get_data();
		$this->assertTrue( $details['cloneInProgress'] );

		// Conflicting staging operations are blocked while clone is running.
		$blocked = $this->staging->destroyStaging();
		$this->assertInstanceOf( \WP_Error::class, $blocked );
		$this->assertSame( 'content_copy_in_progress', $blocked->get_error_code() );

		$guard = 0;
		$res   = $r1;
		while ( 'running' === $res['status'] && $guard < 20 ) {
			$res = $controller->advance( false );
			++$guard;
		}

		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DONE, $res['phase'] );
		$this->assertFalse( $res['cloneInProgress'] );
		$this->assertFalse( $this->staging->isCloneInProgress() );
		$this->assertFileExists( $this->temp_staging_dir . '/wp-content/uploads-new/a.txt' );
	}

	/**
	 * Staging::getContentCopyStatus('clone') accepts type=clone.
	 *
	 * @return void
	 */
	public function test_staging_copy_status_accepts_clone_type() {
		$this->set_up_fixture_tree();

		$status = $this->staging->getContentCopyStatus( 'clone' );
		$this->assertIsArray( $status );
		$this->assertSame( 'idle', $status['status'] );
	}

	/**
	 * WP-Cron advances an in-progress clone job and reschedules while still running.
	 *
	 * @return void
	 */
	public function test_cron_advances_in_progress_clone_job() {
		$this->set_up_fixture_tree();

		$token   = Staging::randomToken();
		$job_dir = $this->temp_production_dir . '/nfd-private/copy-clone';
		wp_mkdir_p( $job_dir );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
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
		$this->simulate_bash_lock( $token );

		// Tick 1 completes CopyEngine enumeration and stays in PHASE_COPY.
		$this->staging->runContentCopyCron();
		$status = $this->staging->getContentCopyStatus( 'clone' );
		$this->assertSame( 'running', $status['status'] );
		$this->assertSame( CloneStagingController::PHASE_COPY, $status['phase'] );
		$this->assertNotFalse( wp_next_scheduled( Staging::CONTENT_COPY_CRON_HOOK ) );

		// Tick 2 copies the fixture files and advances to PHASE_DB.
		$this->staging->runContentCopyCron();
		$status = $this->staging->getContentCopyStatus( 'clone' );
		$this->assertSame( 'running', $status['status'] );
		$this->assertSame( CloneStagingController::PHASE_DB, $status['phase'] );
		$this->assertNotFalse( wp_next_scheduled( Staging::CONTENT_COPY_CRON_HOOK ) );
	}

	/**
	 * Real Staging::runCloneStagingVerb() -> Staging::runCommand() integration:
	 * drives all 3 bash verbs without a custom runner, preserves nfd-staging.log across every verb,
	 * and shares one job lock token.
	 *
	 * @return void
	 */
	public function test_stepped_clone_runs_through_staging_run_command_and_preserves_log() {
		$this->set_up_fixture_tree();

		$log_dir  = ABSPATH . '/nfd-private';
		$log_file = $log_dir . '/nfd-staging.log';
		wp_mkdir_p( $log_dir );
		file_put_contents( $log_file, "SENTINEL_CLONE_LOG\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->queue_bootstrap_ok( 2 );

		$db_saw_new_file = false;
		$tokens_seen     = array();

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Clone setup complete."}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$tokens_seen ) {
				$tok           = $this->token_from_command( $command );
				$tokens_seen[] = $tok;
				$this->simulate_bash_lock( $tok );
				$this->write_marker( 'setup-done', $tok );
			},
		);

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Clone database setup complete."}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$db_saw_new_file, &$tokens_seen ) {
				$db_saw_new_file = file_exists( $this->temp_staging_dir . '/wp-content/uploads-new/a.txt' );
				$tok             = $this->token_from_command( $command );
				$tokens_seen[]   = $tok;
				$this->simulate_bash_lock( $tok );
				$this->write_marker( 'db-done', $tok );
			},
		);

		StagingWPUnitTest::$exec_responses[] = array(
			'output'   => array( '{"status":"success","message":"Website cloned successfully."}' ),
			'status'   => 0,
			'callback' => function ( $command ) use ( &$tokens_seen ) {
				$tok           = $this->token_from_command( $command );
				$tokens_seen[] = $tok;
				$this->write_finalized_marker( $tok );
				$this->release_simulated_bash_lock();
			},
		);

		$controller = new CloneStagingController( $this->staging );
		$res        = $controller->advance( true );
		$guard      = 0;
		while ( 'running' === $res['status'] && $guard < 20 ) {
			$res = $controller->advance( false );
			++$guard;
		}

		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DONE, $res['phase'] );
		$this->assertTrue( $db_saw_new_file );
		$this->assertCount( 3, $tokens_seen );
		$this->assertSame( $tokens_seen[0], $tokens_seen[1] );
		$this->assertSame( $tokens_seen[0], $tokens_seen[2] );

		// nfd-staging.log must NOT be wiped by stepped clone verbs.
		$this->assertFileExists( $log_file );
		$this->assertStringContainsString( 'SENTINEL_CLONE_LOG', (string) file_get_contents( $log_file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Pre-flight checks fail cleanly when not on production, when staging does not exist,
	 * or when production/staging bootstrap probes fail; advancing an errored job stays in error.
	 *
	 * @return void
	 */
	public function test_preflight_failures_and_error_phase_handling() {
		$this->set_up_fixture_tree();

		$calls      = array();
		$controller = new CloneStagingController(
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
		$this->assertSame( CloneStagingController::PHASE_ERROR, $res['phase'] );
		$this->assertEmpty( $calls );

		// Advancing an already-errored job returns error without re-running verbs.
		$again = $controller->advance( false );
		$this->assertSame( 'error', $again['status'] );
		$this->assertEmpty( $calls );

		// 2. Staging does not exist.
		update_option( 'staging_environment', 'production' );
		update_option(
			'staging_config',
			array(
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $this->temp_production_dir . '/staging/does-not-exist',
				'staging_url'    => 'https://test.local/staging/does-not-exist',
			)
		);
		$this->staging->getConfig( false );
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
		$this->assertStringContainsString( 'does not exist', $res['message'] );
		$this->assertEmpty( $calls );

		// Restore valid staging_config for bootstrap failure checks.
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $this->temp_staging_dir,
				'staging_url'    => 'https://test.local/staging/4242',
			)
		);
		$this->staging->getConfig( false );

		// 3. Production bootstrap check failure.
		$this->queue_bootstrap_fail();
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
		$this->assertEmpty( $calls );

		// 4. Production bootstrap OK, staging bootstrap check failure.
		$this->queue_bootstrap_ok( 1 );
		$this->queue_bootstrap_fail();
		$res = $controller->advance( true );
		$this->assertSame( 'error', $res['status'] );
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

		$token      = Staging::randomToken();
		$calls      = array();
		$controller = new CloneStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls ) {
				$calls[] = $verb;
				return array(
					'status'  => 'error',
					'message' => 'Simulated timeout in ' . $verb,
				);
			}
		);

		// Setup: own live pid stays running without calling clone_staging_setup.
		$this->write_phase_state(
			array(
				'phase'           => CloneStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_SETUP, $res['phase'] );
		$this->assertEmpty( $calls );

		// Setup: setup-done marker advances directly to PHASE_COPY without re-running verb.
		$this->simulate_bash_lock( $token );
		$this->write_marker( 'setup-done', $token );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_COPY, $res['phase'] );
		$this->assertEmpty( $calls );

		// DB: own live pid stays running without re-running clone_staging_db.
		$this->write_phase_state(
			array(
				'phase'           => CloneStagingController::PHASE_DB,
				'started_at'      => time(),
				'lock_token'      => $token,
				'setup_attempted' => true,
				'db_attempted'    => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DB, $res['phase'] );
		$this->assertEmpty( $calls );

		// DB: db-done marker advances directly to PHASE_FINALIZE without re-running verb.
		$this->simulate_bash_lock( $token );
		$this->write_marker( 'db-done', $token );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_FINALIZE, $res['phase'] );
		$this->assertEmpty( $calls );

		// Finalize: own live pid stays running without re-running clone_staging_finalize.
		$this->write_phase_state(
			array(
				'phase'              => CloneStagingController::PHASE_FINALIZE,
				'started_at'         => time(),
				'lock_token'         => $token,
				'setup_attempted'    => true,
				'db_attempted'       => true,
				'finalize_attempted' => true,
			)
		);
		$this->simulate_bash_lock( $token, getmypid() );
		$res = $controller->advance( false );
		$this->assertSame( 'running', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_FINALIZE, $res['phase'] );
		$this->assertEmpty( $calls );

		// Finalize: finalized marker completes PHASE_DONE even after lock is gone.
		$this->release_simulated_bash_lock();
		$this->write_finalized_marker( $token );
		$res = $controller->advance( false );
		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DONE, $res['phase'] );
		$this->assertEmpty( $calls );
	}

	/**
	 * Stale active clone jobs honor finalized markers, clean up stale copies, retry failed cleanup
	 * on restart, and never clobber PHASE_DONE.
	 *
	 * @return void
	 */
	public function test_stale_job_handling_and_restart_cleanup() {
		$this->set_up_fixture_tree();

		$token        = Staging::randomToken();
		$cleanup_fail = true;
		$calls        = array();
		$controller   = new CloneStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls, &$cleanup_fail ) {
				$calls[] = $verb;
				if ( 'clone_staging_cleanup' === $verb && $cleanup_fail ) {
					return array(
						'status'  => 'error',
						'message' => 'Cleanup failed temporarily.',
					);
				}
				return array( 'status' => 'success' );
			}
		);

		// 1. Stale PHASE_COPY fails and invokes clone_staging_cleanup.
		$this->write_phase_state(
			array(
				'phase'           => CloneStagingController::PHASE_COPY,
				'started_at'      => time() - 7200,
				'lock_token'      => $token,
				'setup_attempted' => true,
			),
			time() - 7200
		);
		$res = $controller->advance( false );
		$this->assertSame( 'error', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_ERROR, $res['phase'] );
		$this->assertSame( array( 'clone_staging_cleanup' ), $calls );

		// Restart retries cleanup in beforeResetLocked() because previous cleanup failed.
		$cleanup_fail = false;
		$calls        = array();
		$this->queue_bootstrap_ok( 2 );
		$controller->advance( true );
		$this->assertSame( 'clone_staging_cleanup', $calls[0] );

		// 2. Stale PHASE_FINALIZE with finalized marker completes cleanly instead of failing.
		$token2 = Staging::randomToken();
		$this->write_phase_state(
			array(
				'phase'              => CloneStagingController::PHASE_FINALIZE,
				'started_at'         => time() - 7200,
				'lock_token'         => $token2,
				'setup_attempted'    => true,
				'finalize_attempted' => true,
			),
			time() - 7200
		);
		$this->write_finalized_marker( $token2 );
		$calls = array();
		$res   = $controller->advance( false );
		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DONE, $res['phase'] );
		$this->assertEmpty( $calls );

		// 3. Stale PHASE_DONE is preserved on advance(false) and status().
		touch( $this->temp_production_dir . '/nfd-private/copy-clone/phase-state.json', time() - 7200 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		$done_res = $controller->advance( false );
		$this->assertSame( 'success', $done_res['status'] );
		$this->assertSame( CloneStagingController::PHASE_DONE, $done_res['phase'] );
		$status = $controller->status();
		$this->assertSame( 'success', $status['status'] );
	}

	/**
	 * Lock loss during copy/db/finalize fails cleanly, and verb failures clean up temp clone
	 * artifacts (.export-sql or <dir>-new) when present.
	 *
	 * @return void
	 */
	public function test_lock_loss_and_verb_failures_clean_up_temp_artifacts() {
		$this->set_up_fixture_tree();

		$token      = Staging::randomToken();
		$calls      = array();
		$controller = new CloneStagingController(
			$this->staging,
			function ( $verb ) use ( &$calls ) {
				$calls[] = $verb;
				if ( 'clone_staging_cleanup' === $verb ) {
					return array( 'status' => 'success' );
				}
				return array(
					'status'  => 'error',
					'message' => 'Verb failed: ' . $verb,
				);
			}
		);

		// Lock lost during PHASE_COPY, PHASE_DB, and PHASE_FINALIZE fails cleanly.
		foreach ( array( CloneStagingController::PHASE_COPY, CloneStagingController::PHASE_DB, CloneStagingController::PHASE_FINALIZE ) as $phase ) {
			$calls = array();
			$this->write_phase_state(
				array(
					'phase'           => $phase,
					'started_at'      => time(),
					'lock_token'      => $token,
					'setup_attempted' => true,
				)
			);
			$this->simulate_bash_lock( Staging::randomToken() );
			$res = $controller->advance( false );
			$this->assertSame( 'error', $res['status'] );
			$this->assertStringContainsString( 'lost its lock', $res['message'] );
			$this->assertEmpty( $calls );
		}

		// Verb failures with no temp artifacts skip clone_staging_cleanup.
		$calls = array();
		$this->write_phase_state(
			array(
				'phase'           => CloneStagingController::PHASE_SETUP,
				'started_at'      => time(),
				'lock_token'      => $token,
				'setup_attempted' => true,
			)
		);
		$this->simulate_bash_lock( $token );
		$res = $controller->advance( false );
		$this->assertSame( 'error', $res['status'] );
		$this->assertSame( array( 'clone_staging_setup' ), $calls );

		// Verb failures with private .export-sql or -new trees invoke clone_staging_cleanup.
		$artifact_cases = array(
			array(
				'phase' => CloneStagingController::PHASE_SETUP,
				'verb'  => 'clone_staging_setup',
				'setup' => function () {
					file_put_contents( $this->temp_production_dir . '/nfd-private/copy-clone/.export-sql', '-- sql' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				},
			),
			array(
				'phase' => CloneStagingController::PHASE_DB,
				'verb'  => 'clone_staging_db',
				'setup' => function () {
					wp_delete_file( $this->temp_production_dir . '/nfd-private/copy-clone/.export-sql' );
					wp_mkdir_p( $this->temp_staging_dir . '/wp-content/uploads-new' );
				},
			),
			array(
				'phase' => CloneStagingController::PHASE_FINALIZE,
				'verb'  => 'clone_staging_finalize',
				'setup' => function () {
					wp_mkdir_p( $this->temp_staging_dir . '/wp-content/uploads-new' );
				},
			),
		);
		foreach ( $artifact_cases as $case ) {
			$calls = array();
			$this->write_phase_state(
				array(
					'phase'           => $case['phase'],
					'started_at'      => time(),
					'lock_token'      => $token,
					'setup_attempted' => true,
				)
			);
			$case['setup']();
			$this->simulate_bash_lock( $token );
			$res = $controller->advance( false );
			$this->assertSame( 'error', $res['status'] );
			$this->assertSame( array( $case['verb'], 'clone_staging_cleanup' ), $calls );
		}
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
	 * Persist a phase-state.json file inside copy-clone, optionally backdating its mtime.
	 *
	 * @param array    $state State payload.
	 * @param int|null $mtime Optional mtime override.
	 *
	 * @return void
	 */
	private function write_phase_state( array $state, $mtime = null ) {
		$dir = $this->temp_production_dir . '/nfd-private/copy-clone';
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
	 * Write a named completion marker inside copy-clone.
	 *
	 * @param string $name  Marker filename.
	 * @param string $token Lock token.
	 *
	 * @return void
	 */
	private function write_marker( $name, $token ) {
		$dir = $this->temp_production_dir . '/nfd-private/copy-clone';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $name, $token ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Build a temporary production + staging fixture tree and configure staging_config.
	 *
	 * @return void
	 */
	private function set_up_fixture_tree() {
		$this->temp_production_dir = sys_get_temp_dir() . '/nfd-clone-test-' . uniqid( '', true );
		$this->temp_staging_dir    = $this->temp_production_dir . '/staging/4242';
		foreach ( array( $this->temp_production_dir, $this->temp_staging_dir ) as $base ) {
			wp_mkdir_p( $base . '/wp-content/uploads' );
			wp_mkdir_p( $base . '/wp-content/themes/t' );
			wp_mkdir_p( $base . '/wp-content/plugins/p' );
		}
		file_put_contents( $this->temp_production_dir . '/wp-content/uploads/a.txt', 'hello' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->temp_production_dir . '/wp-content/themes/t/style.css', '/* t */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->temp_production_dir . '/wp-content/plugins/p/p.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		update_option( 'staging_environment', 'production' );
		update_option(
			'staging_config',
			array(
				'creation_date'  => 'Dec 1, 2026',
				'production_dir' => $this->temp_production_dir,
				'production_url' => 'https://test.local',
				'staging_dir'    => $this->temp_staging_dir,
				'staging_url'    => 'https://test.local/staging/4242',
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
		$dir = $this->temp_production_dir . '/nfd-private/copy-clone';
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
		$this->temp_staging_dir    = null;
	}
}
