<?php
/**
 * Orchestrates the stepped, chunked clone flow (production -> existing staging) over many short requests.
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace NewfoldLabs\WP\Module\Staging\Copy;

/**
 * Drives one production-to-staging clone through five phases -- setup -> copy -> db -> finalize ->
 * done -- doing at most one bounded unit of work per advance() call so a poll driver (the REST
 * advance route or WP-Cron fallback) can clone arbitrarily large sites without PHP/gateway timeouts.
 *
 * The bash bookends run through Staging::runCloneStagingVerb (token handshake, env, escaping, shared
 * staging mutex token):
 *   - setup    -> `clone_staging_setup`    (sweeps stale -new/-old, schema dump in nfd-private, WP core)
 *   - db       -> `clone_staging_db`       (save sessions, drop staging tables/views, import schema, copy data/triggers, restore sessions)
 *   - finalize -> `clone_staging_finalize` (staging env, search-replace, config, coming soon, rewrite, atomic -new promote, release lock, discard -old)
 *   - cleanup  -> `clone_staging_cleanup`  (sweeps stale -new/-old and .export-sql on PHP failure, stale timeout, or abandoned restart)
 *
 * Between setup and db, CopyEngine builds `<staging>/wp-content/{uploads,themes,plugins}-new` in
 * bursts using hardlink delta against `<staging>/wp-content` so unchanged files are hardlinked
 * instead of re-copied and the existing staging site stays untouched until finalize promotes `-new`.
 */
class CloneStagingController extends AbstractSteppedCopyController {

	/**
	 * Running the bash `clone_staging_db` bookend (drop staging tables + schema import + copy data).
	 */
	const PHASE_DB = 'db';

	/**
	 * {@inheritdoc}
	 */
	protected function jobSubdir() {
		return 'copy-clone';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function defaultVerbMethod() {
		return 'runCloneStagingVerb';
	}

	/**
	 * Resolve the CopyEngine config for a stepped production-to-staging clone (hardlink delta into `-new`).
	 *
	 * @return array
	 */
	public function engineConfig() {
		$production = untrailingslashit( $this->staging->getProductionDir() );
		$staging    = untrailingslashit( $this->staging->getStagingDir() );

		return array(
			'source_root'    => $production . '/wp-content',
			'dest_root'      => $staging . '/wp-content',
			'dest_suffix'    => '-new',
			'link_dest_root' => $staging . '/wp-content',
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
		return 'clone_staging_copy';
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
		return __( 'Could not create the clone copy job directory.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockOpenErrorMessage() {
		return __( 'Could not open the clone copy lock.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function staleTimeoutMessage() {
		return __( 'Cloning to staging timed out. Start it again.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockLostMessage() {
		return __( 'Cloning to staging lost its lock to another staging operation and was stopped. Start it again.', 'wp-module-staging' );
	}

	/**
	 * Return the completed clone envelope when status() sees PHASE_DONE.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	protected function statusDoneEnvelope( array $state ) {
		return $this->successEnvelope( $state );
	}

	/**
	 * Run clone_staging_cleanup before discarding an active or uncleaned failed clone job.
	 *
	 * @param array $old Previous persisted state.
	 *
	 * @return void
	 */
	protected function beforeResetLocked( array $old ) {
		$old_token    = $this->jobToken( $old );
		$should_clean = $this->isActivePhase( $old['phase'] ) || ! empty( $old['needs_cleanup'] );

		if ( $should_clean && '' !== $old_token && ! empty( $old['setup_attempted'] ) ) {
			$this->callVerb( 'clone_staging_cleanup', $old );
		}
	}

	/**
	 * Expire a stale active clone job (running cleanup) unless finalize already completed.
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
	 * Dispatch one bounded unit of work for the current clone phase.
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
	 * Whether temporary clone artifacts (`-new` trees or private `.export-sql`) remain on disk.
	 *
	 * @return bool
	 */
	private function hasCloneTempArtifacts() {
		if ( is_file( $this->jobDir() . '/.export-sql' ) ) {
			return true;
		}

		$staging = untrailingslashit( (string) $this->staging->getStagingDir() );
		if ( '' === $staging ) {
			return false;
		}

		if ( is_file( $staging . '/.export-sql' ) ) {
			return true;
		}

		foreach ( CopyEngine::DEFAULT_ROOTS as $dir ) {
			if ( file_exists( $staging . '/wp-content/' . $dir . '-new' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Phase 1: pre-flight checks + bash setup bookend (`clone_staging_setup`), then move to copy.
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
					__( 'Cloning can only be done from the production environment.', 'wp-module-staging' )
				);
			}

			if ( ! $this->staging->stagingExists() ) {
				return $this->fail(
					$state,
					__( 'Staging environment does not exist!', 'wp-module-staging' )
				);
			}

			$prod_bootstrap = $this->staging->checkProductionBootstrap();
			if ( is_wp_error( $prod_bootstrap ) ) {
				return $this->fail( $state, $prod_bootstrap->get_error_message() );
			}

			$staging_bootstrap = $this->staging->checkStagingBootstrap();
			if ( is_wp_error( $staging_bootstrap ) ) {
				return $this->fail( $state, $staging_bootstrap->get_error_message() );
			}

			$state['setup_attempted'] = true;
			$this->saveState( $state );
		}

		$this->engine()->cleanup();
		$this->engine = null;

		$response = $this->callVerb( 'clone_staging_setup', $state );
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
				$this->verbMessage( $response, __( 'Clone setup failed.', 'wp-module-staging' ) ),
				$this->hasCloneTempArtifacts()
			);
		}

		return $this->completeSetup( $state );
	}

	/**
	 * Finalize the setup transition into PHASE_COPY after clearing setup-done marker.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function completeSetup( array $state ) {
		$this->deleteMarker( self::MARKER_SETUP );
		$state['phase'] = self::PHASE_COPY;
		$this->saveState( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 2: run one CopyEngine burst (production wp-content -> staging wp-content `<dir>-new`).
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
	 * Phase 3: run the bash database bookend (`clone_staging_db`), then move to finalize.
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

		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		if ( empty( $state['db_attempted'] ) ) {
			$state['db_attempted'] = true;
			$this->saveState( $state );
		}

		$response = $this->callVerb( 'clone_staging_db', $state );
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
				$this->verbMessage( $response, __( 'Cloning the database to staging failed.', 'wp-module-staging' ) ),
				$this->hasCloneTempArtifacts()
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
	 * Phase 4: run the bash finalize bookend (`clone_staging_finalize`), mark done, return success.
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

		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		if ( empty( $state['finalize_attempted'] ) ) {
			$state['finalize_attempted'] = true;
			$this->saveState( $state );
		}

		$response = $this->callVerb( 'clone_staging_finalize', $state );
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
				$this->verbMessage( $response, __( 'Finalizing the staging clone failed.', 'wp-module-staging' ) ),
				$this->hasCloneTempArtifacts()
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
	 * Whether `clone_staging_finalize` already wrote this job's completion marker and released the lock.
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
	 * Record a completed clone and return the success envelope.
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
		$state['message']       = __( 'Website cloned successfully.', 'wp-module-staging' );
		$this->saveState( $state );

		return $this->successEnvelope( $state );
	}

	/**
	 * Record a failure, optionally sweep `-new`/`-old` and `.export-sql`, and release the mutex.
	 *
	 * @param array  $state         Current state.
	 * @param string $message       Human-readable failure message.
	 * @param bool   $needs_cleanup Whether to run `clone_staging_cleanup`.
	 *
	 * @return array
	 */
	private function fail( array $state, $message, $needs_cleanup = false ) {
		$token        = $this->jobToken( $state );
		$failed_phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'unknown';
		$progress     = isset( $state['progress'] ) && is_array( $state['progress'] ) ? $state['progress'] : array();

		$cleanup_pending = false;
		if ( $needs_cleanup && '' !== $token ) {
			$cleanup_response = $this->callVerb( 'clone_staging_cleanup', $state );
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
	 * Build the completion envelope for a finished clone.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function successEnvelope( array $state ) {
		$message = ! empty( $state['message'] )
			? $state['message']
			: __( 'Website cloned successfully.', 'wp-module-staging' );

		return array_merge(
			$this->envelope( 'success', $state, $message ),
			array(
				'cloneInProgress' => false,
			)
		);
	}
}
