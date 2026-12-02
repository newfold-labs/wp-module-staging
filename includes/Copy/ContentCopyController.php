<?php
/**
 * Orchestrates the stepped, chunked content-deploy (staging -> production) over many short requests.
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace NewfoldLabs\WP\Module\Staging\Copy;

/**
 * Drives one deploy-files content copy through five phases -- setup -> copy -> core -> finalize ->
 * done -- doing at most one bounded unit of work per advance() call, so a poll loop (the REST advance
 * route or the WP-cron fallback) can finish an arbitrarily large deploy without any single request
 * running long.
 *
 * The three bash bookends run through Staging's existing command path (token handshake, env, escaping):
 *   - setup    -> `deploy_content_setup`    (sweeps stale -new/-old; nothing else)
 *   - core     -> `deploy_content_core`     (WordPress core download + php-ai-client, deliberately
 *                                            after the copy so a long copy never leaves production
 *                                            running new core against old content)
 *   - finalize -> `deploy_content_finalize` (atomic promote of the finished -new tree over production)
 *
 * Between them, CopyEngine builds the `-new` hardlink-delta tree in bursts. Phase and progress are
 * persisted under nfd-private so a crashed/closed request resumes instead of restarting, and every
 * transition is mirrored into Staging's deploy-result file so the legacy `/staging/deploy` GET status
 * poller and a recorded failure both keep working.
 */
class ContentCopyController extends AbstractSteppedCopyController {

	/**
	 * Running the bash `deploy_content_core` bookend (WordPress core download + php-ai-client), after
	 * the copy finishes and immediately before the swap. Its own phase so finalize stays an instant,
	 * cannot-time-out rename -- see deploy_content_core in lib/.staging.
	 */
	const PHASE_CORE = 'core';

	/**
	 * The deploy command name this copy reports as, so it shares the legacy result/log plumbing.
	 */
	const DEPLOY_COMMAND = 'deploy_files';

	/**
	 * The cross-version compat channel lib/.staging publishes the held mutex on (its LEGACY_LOCK_NAME
	 * transient). Kept in sync with that bash constant.
	 */
	const COMPAT_CHANNEL_TRANSIENT = 'nfd_staging_lock';

	/**
	 * {@inheritdoc}
	 */
	protected function jobSubdir() {
		return 'copy-deploy-files';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function defaultVerbMethod() {
		return 'runContentDeployVerb';
	}

	/**
	 * Resolve the CopyEngine config for a deploy-files content copy.
	 *
	 * @return array
	 */
	public function engineConfig() {
		$production = untrailingslashit( $this->staging->getProductionDir() );
		$staging    = untrailingslashit( $this->staging->getStagingDir() );

		return array(
			'source_root'    => $staging . '/wp-content',
			'dest_root'      => $production . '/wp-content',
			'dest_suffix'    => '-new',
			'link_dest_root' => $production . '/wp-content',
			'job_dir'        => $this->jobDir(),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	protected function activePhases() {
		return array( self::PHASE_SETUP, self::PHASE_COPY, self::PHASE_CORE, self::PHASE_FINALIZE );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function copyLogStep() {
		return 'deploy_content_copy';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function nextPhaseAfterCopyLabel() {
		return 'core';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function dirCreateErrorMessage() {
		return __( 'Could not create the content copy job directory.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockOpenErrorMessage() {
		return __( 'Could not open the content copy lock.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function staleTimeoutMessage() {
		return __( 'The deploy was abandoned and timed out. Start it again.', 'wp-module-staging' );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function lockLostMessage() {
		return __( 'The deploy lost its lock to another staging operation and was stopped before changing production. Start the deploy again.', 'wp-module-staging' );
	}

	/**
	 * Mirror running state to the deploy-result file while an own verb is still active.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	protected function onOwnStepStillRunning( array $state ) {
		$this->writeRunning( $state );
	}

	/**
	 * Expire a stale active deploy job, or finish it if finalize already swapped the trees.
	 *
	 * @param array $stale Persisted state of the stale active job.
	 *
	 * @return array
	 */
	protected function handleStaleActiveJob( array $stale ) {
		if ( self::PHASE_FINALIZE === $stale['phase'] && $this->swapAlreadyCompleted( $stale ) ) {
			return $this->finishLocked( $stale );
		}

		return $this->fail( $stale, $this->staleTimeoutMessage() );
	}

	/**
	 * Dispatch one bounded unit of work for the current deploy phase.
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
			case self::PHASE_CORE:
				return $this->runCore( $state );
			case self::PHASE_FINALIZE:
				return $this->runFinalize( $state );
			case self::PHASE_ERROR:
				return $this->envelope( 'error', $state );
			case self::PHASE_DONE:
			default:
				return $this->envelope( 'success', $state );
		}
	}

	/**
	 * Phase 1: run the bash setup bookend, then move to the copy phase.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runSetup( array $state ) {
		$running = $this->ownStepStillRunning( $state );
		if ( null !== $running ) {
			return $running;
		}

		// Start the engine from a clean slate every time setup runs. A support engineer who deletes the
		// phase-state file (but not the engine's cursor) would otherwise fall back to the setup phase
		// while a STALE cursor still points mid-tree; the copy phase would then resume from it and
		// promote only the tail of the tree over production.
		$this->engine()->cleanup();

		$this->writeRunning( $state );

		$response = $this->callVerb( 'deploy_content_setup', $state );
		if ( $this->verbFailed( $response ) ) {
			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail( $state, $this->verbMessage( $response, __( 'Content deploy setup failed.', 'wp-module-staging' ) ) );
		}

		$state['phase'] = self::PHASE_COPY;
		$this->saveState( $state );
		$this->writeRunning( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Confirm this job still holds the staging mutex, and build the failure envelope if it does not.
	 *
	 * @param array $state   Current state.
	 * @param array $failure Set to the failure envelope when this returns false.
	 * @param bool  $refresh Whether to also push the lock's timestamp forward (copy phase only).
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
	 * Phase 2: run one CopyEngine burst. Still reports running when the copy completes, because the
	 * core-download and finalize bookends have not run yet, so the poll driver keeps calling advance().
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
			return $this->fail( $state, isset( $result['message'] ) ? $result['message'] : __( 'Copying content files failed.', 'wp-module-staging' ) );
		}

		$this->logCopyProgress( $state, $result );

		if ( 'success' === $result['status'] ) {
			$state['phase'] = self::PHASE_CORE;
		}

		$this->saveState( $state );
		$this->writeRunning( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 2.5: run the bash core-download bookend (WordPress core + php-ai-client), then move to
	 * finalize. Kept distinct from finalize so finalize is only the instant swap.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runCore( array $state ) {
		$running = $this->ownStepStillRunning( $state );
		if ( null !== $running ) {
			return $running;
		}

		// Read-only: this phase invokes a bash verb, so it must not overwrite the pid in the lock.
		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		$response = $this->callVerb( 'deploy_content_core', $state );
		if ( $this->verbFailed( $response ) ) {
			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail( $state, $this->verbMessage( $response, __( 'Preparing the WordPress core for deploy failed.', 'wp-module-staging' ) ) );
		}

		$state['phase'] = self::PHASE_FINALIZE;
		$this->saveState( $state );
		$this->writeRunning( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Phase 3: run the bash finalize bookend, clean up the engine, mark done.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function runFinalize( array $state ) {
		if ( $this->swapAlreadyCompleted( $state ) ) {
			return $this->finishLocked( $state );
		}

		$running = $this->ownStepStillRunning( $state );
		if ( null !== $running ) {
			return $running;
		}

		// Read-only: this phase invokes a bash verb, so it must not overwrite the pid in the lock.
		if ( ! $this->holdsLockOrFail( $state, $failure, false ) ) {
			return $failure;
		}

		if ( empty( $state['finalize_attempted'] ) ) {
			$state['finalize_attempted'] = true;
			$this->saveState( $state );
		}

		$response = $this->callVerb( 'deploy_content_finalize', $state );
		if ( $this->verbFailed( $response ) ) {
			if ( $this->swapAlreadyCompleted( $state ) ) {
				return $this->finishLocked( $state );
			}

			$running = $this->ownStepStillRunning( $state );
			if ( null !== $running ) {
				return $running;
			}

			return $this->fail( $state, $this->verbMessage( $response, __( 'Finalizing the content deploy failed.', 'wp-module-staging' ) ) );
		}

		return $this->finishLocked( $state );
	}

	/**
	 * Whether the swap this job was running has already finished, leaving nothing to promote.
	 *
	 * @param array $state Current state.
	 *
	 * @return bool
	 */
	private function swapAlreadyCompleted( array $state ) {
		if ( empty( $state['finalize_attempted'] ) ) {
			return false;
		}

		$config = $this->engineConfig();
		foreach ( CopyEngine::DEFAULT_ROOTS as $dir ) {
			if ( is_dir( $config['dest_root'] . '/' . $dir . $config['dest_suffix'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Record a completed deploy.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	private function finishLocked( array $state ) {
		$this->engine()->cleanup();
		$this->deleteAllStepMarkers();

		$this->releaseLockOnFinish( $this->jobToken( $state ) );

		$state['phase'] = self::PHASE_DONE;
		$this->saveState( $state );
		$this->writeSuccess( $state );

		return $this->envelope( 'success', $state );
	}

	/**
	 * Record a failure: mark the error phase, release lock, and persist it to the result file.
	 *
	 * @param array  $state   Current state.
	 * @param string $message Failure message.
	 *
	 * @return array
	 */
	private function fail( array $state, $message ) {
		$failed_phase     = isset( $state['phase'] ) ? (string) $state['phase'] : 'unknown';
		$progress         = isset( $state['progress'] ) && is_array( $state['progress'] ) ? $state['progress'] : array();
		$state['phase']   = self::PHASE_ERROR;
		$state['message'] = $message;
		$this->saveState( $state );

		$token = $this->jobToken( $state );
		$this->lock()->releaseIfOurs( $token );
		$this->staging->withdrawCompatLockPublication( $token );

		$this->staging->recordDeployResult(
			array(
				'status'     => 'error',
				'command'    => self::DEPLOY_COMMAND,
				'started_at' => $state['started_at'],
				'message'    => $message,
			)
		);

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
	 * Write a running snapshot to the shared deploy-result file.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private function writeRunning( array $state ) {
		$this->staging->recordDeployResult(
			array(
				'status'     => 'running',
				'command'    => self::DEPLOY_COMMAND,
				'started_at' => $state['started_at'],
				'message'    => __( 'Deployment in progress. This may take several minutes.', 'wp-module-staging' ),
				'progress'   => isset( $state['progress'] ) ? $state['progress'] : array(),
			)
		);
	}

	/**
	 * Write the final success result to the shared deploy-result file.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private function writeSuccess( array $state ) {
		$this->staging->recordDeployResult(
			array(
				'status'     => 'success',
				'command'    => self::DEPLOY_COMMAND,
				'started_at' => $state['started_at'],
				'message'    => __( 'Files deployed successfully.', 'wp-module-staging' ),
				'progress'   => isset( $state['progress'] ) ? $state['progress'] : array(),
			)
		);
	}
}
