<?php
/**
 * Orchestrates the stepped, chunked staging creation (production -> new staging) over many short requests.
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace NewfoldLabs\WP\Module\Staging\Copy;

use NewfoldLabs\WP\Module\Staging\Staging;
use NewfoldLabs\WP\Module\Staging\StagingCommandLock;

/**
 * Drives one staging create job through six phases -- setup -> copy -> db -> finalize -> done (or error)
 * -- doing at most one bounded unit of work per advance() call, so a poll loop (the REST advance route
 * or the WP-cron fallback) can build an arbitrarily large staging site without any single request
 * hitting shared-host timeouts or process limits.
 *
 * The bash bookends run through Staging's existing command path (token handshake, env, escaping):
 *   - setup    -> `create_staging_setup`    (prefix, staging dir, schema-only dump, WP core, wp-config.php)
 *   - db       -> `create_staging_db`       (prefix rewrite, FK normalize, schema import, server-side copy, triggers)
 *   - finalize -> `create_staging_finalize` (staging env, search-replace, config import, coming soon, rewrite, .htaccess)
 *   - cleanup  -> `create_staging_cleanup`  (best-effort partial staging teardown on PHP-side failure)
 *
 * Between `setup` and `db`, CopyEngine copies `wp-content/{uploads,themes,plugins}` in short bursts.
 * While the job is in progress, Staging::stagingExists() reports false and StagingHealthCheck skips
 * repair so a half-built staging directory is never mistaken for a live staging site.
 */
class CreateStagingController {

	/**
	 * Running the bash `create_staging_setup` bookend.
	 */
	const PHASE_SETUP = 'setup';

	/**
	 * Driving CopyEngine to copy production wp-content into staging in bursts.
	 */
	const PHASE_COPY = 'copy';

	/**
	 * Running the bash `create_staging_db` bookend (schema import + server-side table copy).
	 */
	const PHASE_DB = 'db';

	/**
	 * Running the bash `create_staging_finalize` bookend (URL search-replace, config, .htaccess).
	 */
	const PHASE_FINALIZE = 'finalize';

	/**
	 * Create finished successfully.
	 */
	const PHASE_DONE = 'done';

	/**
	 * Create failed; state records why.
	 */
	const PHASE_ERROR = 'error';

	/**
	 * Advance() calls without a successful advance for this many seconds mark a job abandoned so a
	 * crashed/closed create stops blocking later staging operations forever.
	 */
	const STALE_AFTER_SECONDS = 3600;

	/**
	 * Staging instance used to resolve paths, run bash verbs, and query staging details.
	 *
	 * @var Staging
	 */
	private $staging;

	/**
	 * Callable that runs a bash verb and returns its array|WP_Error response.
	 *
	 * @var callable
	 */
	private $verb_runner;

	/**
	 * Lazily constructed copy engine.
	 *
	 * @var CopyEngine|null
	 */
	private $engine;

	/**
	 * Lazily constructed staging-lock accessor.
	 *
	 * @var StagingCommandLock|null
	 */
	private $lock;

	/**
	 * Construct a controller bound to a Staging instance.
	 *
	 * @param Staging       $staging     Staging instance.
	 * @param callable|null $verb_runner Optional override for running a bash verb; defaults to
	 *                                   Staging::runCreateStagingVerb (used by tests to inject).
	 */
	public function __construct( Staging $staging, $verb_runner = null ) {
		$this->staging     = $staging;
		$this->verb_runner = is_callable( $verb_runner )
			? $verb_runner
			: array( $staging, 'runCreateStagingVerb' );
	}

	/**
	 * Absolute job directory for the engine's manifest/cursor/lock and this controller's phase file.
	 *
	 * @return string
	 */
	private function jobDir() {
		return trailingslashit( $this->staging->getProductionDir() ) . 'nfd-private/copy-create';
	}

	/**
	 * Absolute path to the persisted phase-state file.
	 *
	 * @return string
	 */
	private function statePath() {
		return $this->jobDir() . '/phase-state.json';
	}

	/**
	 * Absolute path to the finalize completion marker written by create_staging_finalize.
	 *
	 * @return string
	 */
	private function finalizedMarkerPath() {
		return $this->jobDir() . '/finalized';
	}

	/**
	 * Absolute path to the controller's advisory lock file.
	 *
	 * @return string
	 */
	private function controllerLockPath() {
		return $this->jobDir() . '/controller.lock';
	}

	/**
	 * Resolve the CopyEngine config for a stepped staging create (production -> new staging).
	 *
	 * @param string $staging_dir Optional staging directory override from persisted phase state.
	 *
	 * @return array
	 */
	public function engineConfig( $staging_dir = '' ) {
		$production = untrailingslashit( $this->staging->getProductionDir() );
		if ( '' === $staging_dir ) {
			$staging_dir = $this->staging->getStagingDir();
			if ( '' === $staging_dir ) {
				$this->staging->getConfig( false );
				$staging_dir = $this->staging->getStagingDir();
			}
		}
		$staging = untrailingslashit( (string) $staging_dir );

		return array(
			'source_root'    => $production . '/wp-content',
			'dest_root'      => $staging . '/wp-content',
			'dest_suffix'    => '',
			'link_dest_root' => null,
			'job_dir'        => $this->jobDir(),
		);
	}

	/**
	 * Lazily build (and reuse) the copy engine.
	 *
	 * @param string $staging_dir Optional staging directory override.
	 *
	 * @return CopyEngine
	 */
	private function engine( $staging_dir = '' ) {
		if ( null === $this->engine ) {
			$this->engine = new CopyEngine( $this->engineConfig( $staging_dir ) );
		}

		return $this->engine;
	}

	/**
	 * Lazily build (and reuse) a handle on the site-wide staging command mutex.
	 *
	 * @return StagingCommandLock
	 */
	private function lock() {
		if ( null === $this->lock ) {
			$this->lock = new StagingCommandLock( $this->staging->getProductionDir() );
		}

		return $this->lock;
	}

	/**
	 * Read this job's staging-lock token from state (string-checked to avoid notices on corrupt state).
	 *
	 * @param array $state Current state.
	 *
	 * @return string
	 */
	private function jobToken( array $state ) {
		return isset( $state['lock_token'] ) && is_string( $state['lock_token'] ) ? $state['lock_token'] : '';
	}

	/**
	 * Do at most one bounded unit of work (one bash verb OR one CopyEngine burst) and return progress.
	 *
	 * Serialized under a non-blocking advisory flock so duplicate REST polls, WP-cron, or a second
	 * browser tab can never run phase transitions concurrently.
	 *
	 * @param bool $restart When true, discard any prior job and start a fresh create.
	 *
	 * @return array { status: running|success|error, progress: array, phase: string, message?: string }
	 */
	public function advance( $restart = false ) {
		$dir = $this->jobDir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return array(
				'status'   => 'error',
				'phase'    => self::PHASE_ERROR,
				'progress' => array(),
				'message'  => __( 'Could not create the staging copy job directory.', 'wp-module-staging' ),
			);
		}

		$lock = fopen( $this->controllerLockPath(), 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $lock ) {
			return array(
				'status'   => 'error',
				'phase'    => self::PHASE_ERROR,
				'progress' => array(),
				'message'  => __( 'Could not open the staging copy lock.', 'wp-module-staging' ),
			);
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $this->status();
		}

		try {
			if ( $restart ) {
				// If a retry with restart=true arrives while an earlier verb of an active create is
				// still running (e.g., first poll hit a gateway timeout while setup kept running),
				// do not tear down the live job; report running so polling resumes cleanly.
				if ( $this->jobExists() ) {
					$existing = $this->loadState( false );
					if ( $this->isActivePhase( $existing['phase'] ) && ! $this->isStale() ) {
						$running = $this->ownStepStillRunning( $existing );
						if ( null !== $running ) {
							return $running;
						}
					}
				}
				$this->resetLocked();
			} elseif ( $this->jobExists() && $this->isStale() ) {
				$stale            = $this->loadState( false );
				$stale['phase']   = self::PHASE_ERROR;
				$stale['message'] = __( 'Creating the staging site timed out. Start it again.', 'wp-module-staging' );
				$this->saveState( $stale );
				return $this->envelope( 'error', $stale );
			}

			$state = $this->loadState( true );

			switch ( $state['phase'] ) {
				case self::PHASE_SETUP:
					return $this->runSetup( $state );
				case self::PHASE_COPY:
					return $this->runCopyBurst( $state );
				case self::PHASE_DB:
					return $this->runDb( $state );
				case self::PHASE_FINALIZE:
					return $this->runFinalize( $state );
				case self::PHASE_ERROR:
					return $this->envelope( 'error', $state );
				case self::PHASE_DONE:
				default:
					return $this->successEnvelope( $state );
			}
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Report current phase/progress without advancing.
	 *
	 * @return array
	 */
	public function status() {
		if ( ! $this->jobExists() ) {
			return array(
				'status'   => 'idle',
				'phase'    => 'idle',
				'progress' => array(),
			);
		}

		$state = $this->loadState( false );
		if ( self::PHASE_DONE === $state['phase'] ) {
			return $this->successEnvelope( $state );
		}

		return $this->envelope( $this->phaseStatus( $state['phase'] ), $state );
	}

	/**
	 * Whether a stepped create job exists and has not yet reached a terminal phase or gone stale.
	 *
	 * @return bool
	 */
	public function isInProgress() {
		if ( ! $this->jobExists() ) {
			return false;
		}

		$state = $this->loadState( false );
		if ( ! $this->isActivePhase( $state['phase'] ) ) {
			return false;
		}

		return ! $this->isStale();
	}

	/**
	 * Whether a phase name represents an active (non-terminal) create phase.
	 *
	 * @param string $phase Phase name.
	 *
	 * @return bool
	 */
	private function isActivePhase( $phase ) {
		return in_array(
			$phase,
			array( self::PHASE_SETUP, self::PHASE_COPY, self::PHASE_DB, self::PHASE_FINALIZE ),
			true
		);
	}

	/**
	 * Whether the persisted phase-state file has not been touched within the stale window.
	 *
	 * @return bool
	 */
	private function isStale() {
		if ( ! is_file( $this->statePath() ) ) {
			return false;
		}
		$mtime = filemtime( $this->statePath() );
		return false !== $mtime && $mtime < ( time() - self::STALE_AFTER_SECONDS );
	}

	/**
	 * Discard any prior job so a fresh create starts clean. Call only under controller.lock.
	 *
	 * If the previous job was abandoned in an active phase, run create_staging_cleanup first so
	 * partial directories/tables from the abandoned attempt are not orphaned on disk. Never cleans
	 * up a PHASE_DONE job (which represents a real completed staging site).
	 *
	 * @return void
	 */
	private function resetLocked() {
		if ( is_file( $this->statePath() ) ) {
			$old       = $this->loadState( false );
			$old_token = $this->jobToken( $old );

			if ( $this->isActivePhase( $old['phase'] ) && '' !== $old_token && ! empty( $old['setup_attempted'] ) ) {
				$this->callVerb( 'create_staging_cleanup', $old );
			}

			$this->lock()->releaseIfOurs( $old_token );
			$this->staging->withdrawCompatLockPublication( $old_token );
		}

		$this->engine()->cleanup();
		$this->engine = null;

		if ( is_file( $this->finalizedMarkerPath() ) ) {
			wp_delete_file( $this->finalizedMarkerPath() );
		}
		if ( is_file( $this->statePath() ) ) {
			wp_delete_file( $this->statePath() );
		}
	}

	/**
	 * Phase 1: pre-flight checks + bash setup bookend (`create_staging_setup`), then move to copy.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runSetup( array $state ) {
		// Run pre-flight checks only before setup has been attempted for this job.
		if ( empty( $state['setup_attempted'] ) ) {
			if ( ! $this->staging->isProduction() ) {
				return $this->fail(
					$state,
					__( 'Staging can only be created from the production environment.', 'wp-module-staging' )
				);
			}

			// Check for a real existing staging site (bypassing our own in-progress gate, since this
			// state file was just seeded for a brand-new job).
			$existing_dir = $this->staging->getStagingDir();
			if ( ! empty( $existing_dir ) && file_exists( $existing_dir ) ) {
				return $this->fail(
					$state,
					__( 'Staging environment already exists!', 'wp-module-staging' )
				);
			}

			$bootstrap = $this->staging->checkProductionBootstrap();
			if ( is_wp_error( $bootstrap ) ) {
				return $this->fail( $state, $bootstrap->get_error_message() );
			}

			$state['setup_attempted'] = true;
			$this->saveState( $state );
		}

		$this->engine()->cleanup();
		$this->engine = null;

		$response = $this->callVerb( 'create_staging_setup', $state );
		if ( $this->verbFailed( $response ) ) {
			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail(
				$state,
				$this->verbMessage( $response, __( 'Staging setup failed.', 'wp-module-staging' ) )
			);
		}

		// Reload staging_config written by runCommand('create_staging_setup') so CopyEngine targets
		// the newly created staging directory.
		$this->staging->getConfig( false );
		$staging_dir = $this->staging->getStagingDir();
		if ( '' === $staging_dir || ! is_dir( $staging_dir ) ) {
			return $this->fail(
				$state,
				__( 'Staging directory was not created during setup.', 'wp-module-staging' ),
				true
			);
		}

		$state['staging_dir'] = $staging_dir;
		$state['phase']       = self::PHASE_COPY;
		$this->engine         = null;
		$this->saveState( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 2: run one CopyEngine burst (production wp-content -> staging wp-content).
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runCopyBurst( array $state ) {
		if ( ! $this->holdsLockOrFail( $state, $failure, true ) ) {
			return $failure;
		}

		$staging_dir       = isset( $state['staging_dir'] ) && is_string( $state['staging_dir'] ) ? $state['staging_dir'] : '';
		$result            = $this->engine( $staging_dir )->advance();
		$state['progress'] = isset( $result['progress'] ) ? $result['progress'] : array();

		if ( 'error' === $result['status'] ) {
			return $this->fail(
				$state,
				isset( $result['message'] ) ? $result['message'] : __( 'Copying staging content files failed.', 'wp-module-staging' ),
				true
			);
		}

		$this->logCopyProgress( $state, $result );

		if ( 'success' === $result['status'] ) {
			$state['phase'] = self::PHASE_DB;
		}

		$this->saveState( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 3: run the bash database bookend (`create_staging_db`), then move to finalize.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runDb( array $state ) {
		// Read-only lock check: never overwrite the pid of a possibly still-running bash verb.
		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		$response = $this->callVerb( 'create_staging_db', $state );
		if ( $this->verbFailed( $response ) ) {
			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail(
				$state,
				$this->verbMessage( $response, __( 'Copying the staging database failed.', 'wp-module-staging' ) )
			);
		}

		$state['phase'] = self::PHASE_FINALIZE;
		$this->saveState( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 4: run the bash finalize bookend (`create_staging_finalize`), mark done, return details.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runFinalize( array $state ) {
		if ( $this->finalizeAlreadyCompleted( $state ) ) {
			return $this->finishLocked( $state );
		}

		// Read-only lock check: never overwrite the pid of a possibly still-running bash verb.
		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		if ( empty( $state['finalize_attempted'] ) ) {
			$state['finalize_attempted'] = true;
			$this->saveState( $state );
		}

		$response = $this->callVerb( 'create_staging_finalize', $state );
		if ( $this->verbFailed( $response ) ) {
			if ( $this->finalizeAlreadyCompleted( $state ) ) {
				return $this->finishLocked( $state );
			}

			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail(
				$state,
				$this->verbMessage( $response, __( 'Finalizing the staging site failed.', 'wp-module-staging' ) )
			);
		}

		return $this->finishLocked( $state );
	}

	/**
	 * Confirm this job still holds the site-wide staging mutex, or fail the job if it was lost.
	 *
	 * @param array $state   Current state.
	 * @param array $failure Populated with the failure envelope when this returns false.
	 * @param bool  $refresh Whether to push the lock's timestamp forward (copy phase only).
	 *
	 * @return bool
	 */
	private function holdsLockOrFail( array $state, &$failure, $refresh ) {
		$token = $this->jobToken( $state );
		$held  = $refresh ? $this->lock()->refresh( $token ) : $this->lock()->holds( $token );

		if ( $held ) {
			return true;
		}

		$failure = $this->fail(
			$state,
			__( 'Staging creation lost its lock to another staging operation and was stopped. Start it again.', 'wp-module-staging' )
		);

		return false;
	}

	/**
	 * Return a running envelope when a verb refusal is due to our own previous bash step still running.
	 *
	 * @param array $state Current state.
	 *
	 * @return array|null
	 */
	private function ownStepStillRunning( array $state ) {
		if ( ! $this->lock()->heldByOwnLiveProcess( $this->jobToken( $state ) ) ) {
			return null;
		}

		return $this->envelope( 'running', $state );
	}

	/**
	 * Whether `create_staging_finalize` already wrote this job's completion marker and released the lock.
	 *
	 * @param array $state Current state.
	 *
	 * @return bool
	 */
	private function finalizeAlreadyCompleted( array $state ) {
		if ( empty( $state['finalize_attempted'] ) ) {
			return false;
		}

		$marker = $this->finalizedMarkerPath();
		if ( ! is_file( $marker ) ) {
			return false;
		}

		$recorded = trim( (string) file_get_contents( $marker ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$token    = $this->jobToken( $state );

		return '' !== $token && hash_equals( $token, $recorded );
	}

	/**
	 * Record a completed staging create and return the success envelope + staging details.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function finishLocked( array $state ) {
		$this->engine()->cleanup();
		$this->engine = null;

		if ( is_file( $this->finalizedMarkerPath() ) ) {
			wp_delete_file( $this->finalizedMarkerPath() );
		}

		$this->lock()->releaseIfOurs( $this->jobToken( $state ) );

		$state['phase']   = self::PHASE_DONE;
		$state['message'] = __( 'Staging website created successfully.', 'wp-module-staging' );
		$this->saveState( $state );

		return $this->successEnvelope( $state );
	}

	/**
	 * Record a failure, optionally clean up partial staging artifacts, and release the mutex.
	 *
	 * @param array  $state         Current state.
	 * @param string $message       Human-readable failure message.
	 * @param bool   $needs_cleanup Whether to run `create_staging_cleanup` (for PHP-side failures).
	 *
	 * @return array
	 */
	private function fail( array $state, $message, $needs_cleanup = false ) {
		$token = $this->jobToken( $state );

		$failed_phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'unknown';
		$progress     = isset( $state['progress'] ) && is_array( $state['progress'] ) ? $state['progress'] : array();

		if ( $needs_cleanup && '' !== $token ) {
			$this->callVerb( 'create_staging_cleanup', $state );
		}

		$this->engine()->cleanup();
		$this->engine = null;

		if ( is_file( $this->finalizedMarkerPath() ) ) {
			wp_delete_file( $this->finalizedMarkerPath() );
		}

		$state['phase']   = self::PHASE_ERROR;
		$state['message'] = $message;
		$this->saveState( $state );

		$this->lock()->releaseIfOurs( $token );
		$this->staging->withdrawCompatLockPublication( $token );

		$this->log(
			'ERROR',
			'create_staging_copy',
			sprintf(
				'Failed during phase=%s (%d/%d files, %d%%): %s',
				$failed_phase,
				isset( $progress['files_done'] ) ? (int) $progress['files_done'] : 0,
				isset( $progress['files_total'] ) ? (int) $progress['files_total'] : 0,
				isset( $progress['percent'] ) ? (int) $progress['percent'] : 0,
				$message
			)
		);

		return $this->envelope( 'error', $state, $message );
	}

	/**
	 * Invoke a bash verb through the configured runner, handing it this job's lock token.
	 *
	 * @param string $verb  Verb name.
	 * @param array  $state Current state.
	 *
	 * @return array|\WP_Error
	 */
	private function callVerb( $verb, array $state ) {
		return call_user_func( $this->verb_runner, $verb, $this->jobToken( $state ) );
	}

	/**
	 * Whether a verb response indicates failure.
	 *
	 * @param mixed $response Verb response.
	 *
	 * @return bool
	 */
	private function verbFailed( $response ) {
		if ( is_wp_error( $response ) ) {
			return true;
		}

		return is_array( $response ) && isset( $response['status'] ) && 'error' === $response['status'];
	}

	/**
	 * Extract a human message from a failed verb response.
	 *
	 * @param mixed  $response Verb response.
	 * @param string $fallback Fallback message.
	 *
	 * @return string
	 */
	private function verbMessage( $response, $fallback ) {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		if ( is_array( $response ) && ! empty( $response['message'] ) ) {
			return (string) $response['message'];
		}

		return $fallback;
	}

	/**
	 * Build the standard return envelope from current state.
	 *
	 * @param string $status  running|success|error|idle.
	 * @param array  $state   Current state.
	 * @param string $message Optional message override.
	 *
	 * @return array
	 */
	private function envelope( $status, array $state, $message = '' ) {
		$out = array(
			'status'   => $status,
			'phase'    => $state['phase'],
			'progress' => isset( $state['progress'] ) ? $state['progress'] : array(),
		);

		if ( '' !== $message ) {
			$out['message'] = $message;
		} elseif ( ! empty( $state['message'] ) ) {
			$out['message'] = $state['message'];
		}

		return $out;
	}

	/**
	 * Build the completion envelope, merging refreshed staging details for the UI.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function successEnvelope( array $state ) {
		$this->staging->getConfig( false );

		$message = ! empty( $state['message'] )
			? $state['message']
			: __( 'Staging website created successfully.', 'wp-module-staging' );

		return array_merge(
			$this->envelope( 'success', $state, $message ),
			array(
				'creationDate'           => $this->staging->getCreationDate(),
				'currentEnvironment'     => $this->staging->getEnvironment(),
				'productionDir'          => $this->staging->getProductionDir(),
				'productionThumbnailUrl' => $this->staging->getProductionScreenshotUrl(),
				'productionUrl'          => $this->staging->getProductionUrl(),
				'stagingDir'             => $this->staging->getStagingDir(),
				'stagingExists'          => $this->staging->stagingExists(),
				'stagingThumbnailUrl'    => $this->staging->getStagingScreenshotUrl(),
				'stagingUrl'             => $this->staging->getStagingUrl(),
				'createInProgress'       => false,
			)
		);
	}

	/**
	 * Map a phase to its outward status.
	 *
	 * @param string $phase Phase name.
	 *
	 * @return string
	 */
	private function phaseStatus( $phase ) {
		switch ( $phase ) {
			case self::PHASE_DONE:
				return 'success';
			case self::PHASE_ERROR:
				return 'error';
			default:
				return 'running';
		}
	}

	/**
	 * Whether a persisted job-state file exists.
	 *
	 * @return bool
	 */
	private function jobExists() {
		return is_file( $this->statePath() );
	}

	/**
	 * Load the phase state, optionally seeding and persisting a fresh setup-phase state.
	 *
	 * @param bool $create_if_missing When true, seed and persist a fresh setup-phase state.
	 *
	 * @return array
	 */
	private function loadState( $create_if_missing ) {
		$path = $this->statePath();
		if ( is_file( $path ) ) {
			$raw     = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$decoded = $raw ? json_decode( $raw, true ) : null;
			if ( is_array( $decoded ) ) {
				return array_merge( $this->defaultState(), $decoded );
			}
		}

		$state = $this->defaultState();
		if ( $create_if_missing ) {
			$this->saveState( $state );
		}

		return $state;
	}

	/**
	 * Initial phase state for a fresh stepped create job.
	 *
	 * @return array
	 */
	private function defaultState() {
		return array(
			'phase'      => self::PHASE_SETUP,
			'started_at' => time(),
			'progress'   => array(),
			'message'    => '',
			'lock_token' => Staging::randomToken(),
		);
	}

	/**
	 * Persist the phase state atomically (temp file + rename).
	 *
	 * @param array $state State to persist.
	 *
	 * @return void
	 */
	private function saveState( array $state ) {
		$dir = $this->jobDir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}

		$json = wp_json_encode( $state );
		if ( false === $json ) {
			return;
		}

		$tmp = $this->statePath() . '.tmp-' . getmypid();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $tmp, $json, LOCK_EX ) ) {
			return;
		}
		if ( ! rename( $tmp, $this->statePath() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp );
		}
	}

	/**
	 * Log enumeration completion, 10% copy milestones, and copy completion to nfd-staging.log.
	 *
	 * @param array $state  Controller state (updated with milestone markers).
	 * @param array $result Latest CopyEngine advance() result.
	 *
	 * @return void
	 */
	private function logCopyProgress( array &$state, array $result ) {
		$progress    = isset( $result['progress'] ) && is_array( $result['progress'] ) ? $result['progress'] : array();
		$copy_phase  = isset( $progress['phase'] ) ? (string) $progress['phase'] : '';
		$files_done  = isset( $progress['files_done'] ) ? (int) $progress['files_done'] : 0;
		$files_total = isset( $progress['files_total'] ) ? (int) $progress['files_total'] : 0;
		$bytes_done  = isset( $progress['bytes_done'] ) ? (int) $progress['bytes_done'] : 0;
		$bytes_total = isset( $progress['bytes_total'] ) ? (int) $progress['bytes_total'] : 0;
		$percent     = isset( $progress['percent'] ) ? (int) $progress['percent'] : 0;

		if ( empty( $state['log_enum_done'] ) && in_array( $copy_phase, array( CopyCheckpoint::PHASE_COPY, CopyCheckpoint::PHASE_DONE ), true ) ) {
			$state['log_enum_done'] = true;
			$this->log(
				'INFO',
				'create_staging_copy',
				sprintf( 'Enumerated %d files (%d bytes); copying content.', $files_total, $bytes_total )
			);
		}

		$bucket      = (int) ( floor( $percent / 10 ) * 10 );
		$last_bucket = isset( $state['log_last_percent'] ) ? (int) $state['log_last_percent'] : 0;
		if ( CopyCheckpoint::PHASE_COPY === $copy_phase && $bucket > $last_bucket ) {
			$state['log_last_percent'] = $bucket;
			$this->log(
				'INFO',
				'create_staging_copy',
				sprintf( 'Progress: %d%% (%d/%d files, %d/%d bytes).', $percent, $files_done, $files_total, $bytes_done, $bytes_total )
			);
		}

		if ( 'success' === $result['status'] ) {
			$this->log(
				'INFO',
				'create_staging_copy',
				sprintf( 'Copy complete (%d/%d files, %d bytes); moving to db.', $files_done, $files_total, $bytes_done )
			);
		}
	}

	/**
	 * Append a best-effort log entry to nfd-private/nfd-staging.log using the lib/.staging format.
	 *
	 * @param string $level   Log level (INFO, ERROR, etc.).
	 * @param string $step    Step tag.
	 * @param string $message Log message.
	 *
	 * @return void
	 */
	private function log( $level, $step, $message ) {
		$prod_dir = rtrim( (string) $this->staging->getProductionDir(), '/' );
		if ( '' === $prod_dir ) {
			return;
		}
		$log_dir  = $prod_dir . '/nfd-private';
		$log_file = $log_dir . '/nfd-staging.log';
		if ( ! is_dir( $log_dir ) && ! wp_mkdir_p( $log_dir ) ) {
			return;
		}
		$htaccess = $log_dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $htaccess, "Order allow,deny\nDeny from all\n" );
		}
		$line = sprintf( "%s [%s] [%s] %s\n", gmdate( 'Y-m-d H:i:s' ), $level, $step, $message );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $log_file, $line, FILE_APPEND | LOCK_EX );
	}
}
