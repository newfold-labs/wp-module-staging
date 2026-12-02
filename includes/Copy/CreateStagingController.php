<?php
/**
 * Orchestrates the stepped, chunked staging-create flow (production -> new staging) over many short requests.
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace NewfoldLabs\WP\Module\Staging\Copy;

/**
 * Drives one staging-create job through five phases -- setup -> copy -> db -> finalize -> done --
 * doing at most one bounded unit of work per advance() call so a poll driver (the REST advance route
 * or the WP-Cron fallback) can create a staging site for an arbitrarily large production wp-content
 * without hitting PHP/gateway timeouts.
 *
 * The bash bookends run through Staging::runCreateStagingVerb (token handshake, env, escaping, shared
 * staging mutex token):
 *   - setup    -> `create_staging_setup`    (staging_config, schema dump in nfd-private, WP core, wp-config)
 *   - db       -> `create_staging_db`       (rewrite prefix, import schema, server-side table copy, triggers)
 *   - finalize -> `create_staging_finalize` (staging env, search-replace, config, coming soon, rewrite, release lock)
 *   - cleanup  -> `create_staging_cleanup`  (teardown on PHP copy failure, stale timeout, or abandoned restart)
 *
 * Between setup and db, CopyEngine copies `production/wp-content/{uploads,themes,plugins}` directly
 * into `staging/wp-content/{uploads,themes,plugins}` in short resumable bursts.
 */
class CreateStagingController extends AbstractSteppedCopyController {

	/**
	 * Running the bash `create_staging_db` bookend (schema import + server-side table copy).
	 */
	const PHASE_DB = 'db';

	/**
	 * {@inheritdoc}
	 */
	protected function jobSubdir() {
		return 'copy-create';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function defaultVerbMethod() {
		return 'runCreateStagingVerb';
	}

	/**
	 * Resolve the CopyEngine config for a stepped staging create (direct copy into fresh staging dir).
	 *
	 * @return array
	 */
	public function engineConfig() {
		$production = untrailingslashit( $this->staging->getProductionDir() );
		$staging    = untrailingslashit( $this->resolveStagingDir() );

		return array(
			'source_root'    => $production . '/wp-content',
			'dest_root'      => $staging . '/wp-content',
			'dest_suffix'    => '',
			'link_dest_root' => null,
			'job_dir'        => $this->jobDir(),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	protected function activePhases() {
		return array( self::PHASE_SETUP, self::PHASE_COPY, self::PHASE_DB, self::PHASE_FINALIZE );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function copyLogStep() {
		return 'create_staging_copy';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function nextPhaseAfterCopyLabel() {
		return 'db';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function dirCreateErrorMessage() {
		return __( 'Could not create the staging copy job directory.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockOpenErrorMessage() {
		return __( 'Could not open the staging copy lock.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function staleTimeoutMessage() {
		return __( 'Creating the staging site timed out. Start it again.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockLostMessage() {
		return __( 'Staging creation lost its lock to another staging operation and was stopped. Start it again.', 'wp-module-staging' );
	}

	/**
	 * Whether a stepped create job has an incomplete staging directory on disk that must not be
	 * exposed as a live staging site (active job whether fresh or stale, or a failed job whose
	 * cleanup did not complete).
	 *
	 * Returns false once finalize has written its completion marker so a finished site whose final
	 * HTTP response timed out is never hidden.
	 *
	 * @return bool
	 */
	public function hasIncompleteStaging() {
		if ( ! $this->jobExists() ) {
			return false;
		}

		$state = $this->loadState( false );
		if ( $this->isActivePhase( $state['phase'] ) ) {
			if ( self::PHASE_FINALIZE === $state['phase'] && $this->finalizeAlreadyCompleted( $state ) ) {
				return false;
			}
			return true;
		}

		return self::PHASE_ERROR === $state['phase'] && ! empty( $state['needs_cleanup'] );
	}

	/**
	 * Return the completed staging-details envelope when status() sees PHASE_DONE.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	protected function statusDoneEnvelope( array $state ) {
		return $this->successEnvelope( $state );
	}

	/**
	 * Run create_staging_cleanup before discarding an active or uncleaned failed create job.
	 *
	 * @param array $old Previous persisted state.
	 *
	 * @return void
	 */
	protected function beforeResetLocked( array $old ) {
		$old_token    = $this->jobToken( $old );
		$should_clean = $this->isActivePhase( $old['phase'] ) || ! empty( $old['needs_cleanup'] );

		if ( $should_clean && '' !== $old_token && ! empty( $old['setup_attempted'] ) ) {
			$this->callVerb( 'create_staging_cleanup', $old );
		}
	}

	/**
	 * Expire a stale active create job (running cleanup) unless finalize already completed.
	 *
	 * @param array $stale Persisted state of the stale active job.
	 *
	 * @return array
	 */
	protected function handleStaleActiveJob( array $stale ) {
		if ( self::PHASE_FINALIZE === $stale['phase'] && $this->finalizeAlreadyCompleted( $stale ) ) {
			return $this->finishLocked( $stale );
		}

		return $this->fail(
			$stale,
			$this->staleTimeoutMessage(),
			! empty( $stale['setup_attempted'] )
		);
	}

	/**
	 * Dispatch one bounded unit of work for the current create phase.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	protected function stepPhase( array $state ) {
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
	}

	/**
	 * Resolve the target staging directory from persisted phase state or refreshed staging_config.
	 *
	 * @return string
	 */
	private function resolveStagingDir() {
		if ( $this->jobExists() ) {
			$state = $this->loadState( false );
			if ( ! empty( $state['staging_dir'] ) && is_string( $state['staging_dir'] ) ) {
				return $state['staging_dir'];
			}
		}

		return (string) $this->staging->getStagingDir();
	}

	/**
	 * Whether a staging directory currently exists on disk for cleanup decisions.
	 *
	 * @return bool
	 */
	private function hasStagingDirOnDisk() {
		$this->staging->getConfig( false );
		$staging_dir = $this->resolveStagingDir();
		return '' !== $staging_dir && is_dir( $staging_dir );
	}

	/**
	 * Phase 1: pre-flight checks + bash setup bookend (`create_staging_setup`), then move to copy.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runSetup( array $state ) {
		if ( ! empty( $state['setup_attempted'] ) ) {
			if ( $this->stepMarkerMatches( $state, self::MARKER_SETUP ) ) {
				return $this->completeSetup( $state );
			}

			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}
		} else {
			if ( ! $this->staging->isProduction() ) {
				return $this->fail(
					$state,
					__( 'Staging can only be created from the production environment.', 'wp-module-staging' )
				);
			}

			// Check for a real existing staging site (bypassing our own incomplete-create gate, since
			// this state file was just seeded for a brand-new job).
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
			if ( $this->stepMarkerMatches( $state, self::MARKER_SETUP ) ) {
				return $this->completeSetup( $state );
			}

			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail(
				$state,
				$this->verbMessage( $response, __( 'Staging setup failed.', 'wp-module-staging' ) ),
				$this->hasStagingDirOnDisk()
			);
		}

		return $this->completeSetup( $state );
	}

	/**
	 * Finalize the setup transition into PHASE_COPY after reloading staging_config.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function completeSetup( array $state ) {
		$this->deleteMarker( self::MARKER_SETUP );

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

		$result            = $this->engine()->advance();
		$state['progress'] = isset( $result['progress'] ) ? $result['progress'] : array();

		if ( 'error' === $result['status'] ) {
			return $this->fail(
				$state,
				isset( $result['message'] ) ? $result['message'] : __( 'Copying content files to staging failed.', 'wp-module-staging' ),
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
		if ( ! empty( $state['db_attempted'] ) && $this->stepMarkerMatches( $state, self::MARKER_DB ) ) {
			return $this->completeDb( $state );
		}

		$running = $this->ownStepStillRunning( $state );
		if ( null !== $running ) {
			return $running;
		}

		// Read-only lock check: never overwrite the pid of a possibly still-running bash verb.
		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		if ( empty( $state['db_attempted'] ) ) {
			$state['db_attempted'] = true;
			$this->saveState( $state );
		}

		$response = $this->callVerb( 'create_staging_db', $state );
		if ( $this->verbFailed( $response ) ) {
			if ( $this->stepMarkerMatches( $state, self::MARKER_DB ) ) {
				return $this->completeDb( $state );
			}

			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail(
				$state,
				$this->verbMessage( $response, __( 'Copying the staging database failed.', 'wp-module-staging' ) ),
				$this->hasStagingDirOnDisk()
			);
		}

		return $this->completeDb( $state );
	}

	/**
	 * Advance state from PHASE_DB to PHASE_FINALIZE after clearing the db-done marker.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function completeDb( array $state ) {
		$this->deleteMarker( self::MARKER_DB );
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

		$running = $this->ownStepStillRunning( $state );
		if ( null !== $running ) {
			return $running;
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
				$this->verbMessage( $response, __( 'Finalizing the staging site failed.', 'wp-module-staging' ) ),
				$this->hasStagingDirOnDisk()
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

		$failure = $this->fail( $state, $this->lockLostMessage() );

		return false;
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

		return $this->stepMarkerMatches( $state, self::MARKER_FINALIZED );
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
		$this->deleteAllStepMarkers();

		$this->releaseLockOnFinish( $this->jobToken( $state ) );

		$state['phase']         = self::PHASE_DONE;
		$state['needs_cleanup'] = false;
		$state['message']       = __( 'Staging website created successfully.', 'wp-module-staging' );
		$this->saveState( $state );

		return $this->successEnvelope( $state );
	}

	/**
	 * Record a failure, optionally clean up partial staging artifacts, and release the mutex.
	 *
	 * @param array  $state         Current state.
	 * @param string $message       Human-readable failure message.
	 * @param bool   $needs_cleanup Whether to run `create_staging_cleanup`.
	 *
	 * @return array
	 */
	private function fail( array $state, $message, $needs_cleanup = false ) {
		$token        = $this->jobToken( $state );
		$failed_phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'unknown';
		$progress     = isset( $state['progress'] ) && is_array( $state['progress'] ) ? $state['progress'] : array();

		$cleanup_pending = false;
		if ( $needs_cleanup && '' !== $token ) {
			$cleanup_response = $this->callVerb( 'create_staging_cleanup', $state );
			if ( $this->verbFailed( $cleanup_response ) ) {
				$cleanup_pending = true;
			}
		}

		$this->engine()->cleanup();
		$this->engine = null;
		$this->deleteAllStepMarkers();

		$state['phase']         = self::PHASE_ERROR;
		$state['message']       = $message;
		$state['needs_cleanup'] = $cleanup_pending;
		$this->saveState( $state );

		$this->lock()->releaseIfOurs( $token );
		$this->staging->withdrawCompatLockPublication( $token );

		$this->log(
			'ERROR',
			$this->copyLogStep(),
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
}
