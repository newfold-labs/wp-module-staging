<?php
/**
 * Shared base class for stepped, chunked copy controllers (deploy_files, create, clone).
 *
 * @package NewfoldLabs\WP\Module\Staging
 */

namespace NewfoldLabs\WP\Module\Staging\Copy;

use NewfoldLabs\WP\Module\Staging\Staging;
use NewfoldLabs\WP\Module\Staging\StagingCommandLock;

/**
 * Encapsulates the common state-machine plumbing shared across ContentCopyController,
 * CreateStagingController, and CloneStagingController:
 *   - Per-job advisory controller lock (controller.lock)
 *   - Site-wide staging mutex integration (StagingCommandLock + compat channel)
 *   - Atomic phase-state persistence (phase-state.json) with short-write verification
 *   - Stale-job detection that only expires active (non-terminal) phases
 *   - Token-verified per-step completion markers (setup-done, db-done, finalized)
 *   - Verb invocation/error helpers and nfd-staging.log progress/error logging
 */
abstract class AbstractSteppedCopyController {

	/**
	 * Running the bash setup bookend.
	 */
	const PHASE_SETUP = 'setup';

	/**
	 * Driving CopyEngine bursts.
	 */
	const PHASE_COPY = 'copy';

	/**
	 * Running the bash finalize bookend.
	 */
	const PHASE_FINALIZE = 'finalize';

	/**
	 * Job finished successfully.
	 */
	const PHASE_DONE = 'done';

	/**
	 * Job failed.
	 */
	const PHASE_ERROR = 'error';

	/**
	 * Advance() calls without a successful state write for this many seconds mark an active job
	 * abandoned so a crashed/closed job stops blocking later staging operations.
	 */
	const STALE_AFTER_SECONDS = 3600;

	/**
	 * Per-step completion marker filenames written under jobDir() by lib/.staging.
	 */
	const MARKER_SETUP     = 'setup-done';
	const MARKER_DB        = 'db-done';
	const MARKER_FINALIZED = 'finalized';

	/**
	 * Staging instance used to resolve paths and run bash verbs.
	 *
	 * @var Staging
	 */
	protected $staging;

	/**
	 * Callable that runs a bash verb and returns its array|WP_Error response.
	 *
	 * @var callable
	 */
	protected $verb_runner;

	/**
	 * Lazily constructed copy engine.
	 *
	 * @var CopyEngine|null
	 */
	protected $engine;

	/**
	 * Lazily constructed staging-lock accessor.
	 *
	 * @var StagingCommandLock|null
	 */
	protected $lock;

	/**
	 * Construct a stepped copy controller bound to a Staging instance.
	 *
	 * @param Staging       $staging     Staging instance.
	 * @param callable|null $verb_runner Optional override for running a bash verb (used by tests).
	 */
	public function __construct( Staging $staging, $verb_runner = null ) {
		$this->staging     = $staging;
		$this->verb_runner = is_callable( $verb_runner )
			? $verb_runner
			: array( $staging, $this->defaultVerbMethod() );
	}

	/**
	 * Subdirectory name under `<production>/nfd-private/` for this job's state and markers.
	 *
	 * @return string
	 */
	abstract protected function jobSubdir();

	/**
	 * Default method name on Staging used to invoke this controller's bash verbs.
	 *
	 * @return string
	 */
	abstract protected function defaultVerbMethod();

	/**
	 * Resolve the CopyEngine configuration for this controller.
	 *
	 * @return array
	 */
	abstract public function engineConfig();

	/**
	 * Non-terminal phases for this controller's state machine.
	 *
	 * @return string[]
	 */
	abstract protected function activePhases();

	/**
	 * Dispatch one bounded unit of work for the given state.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	abstract protected function stepPhase( array $state );

	/**
	 * Step tag used when writing copy progress and failure entries to nfd-staging.log.
	 *
	 * @return string
	 */
	abstract protected function copyLogStep();

	/**
	 * Human label of the phase following CopyEngine completion (e.g., `core` or `db`).
	 *
	 * @return string
	 */
	abstract protected function nextPhaseAfterCopyLabel();

	/**
	 * Error message when the job directory cannot be created.
	 *
	 * @return string
	 */
	abstract protected function dirCreateErrorMessage();

	/**
	 * Error message when the controller advisory lock file cannot be opened.
	 *
	 * @return string
	 */
	abstract protected function lockOpenErrorMessage();

	/**
	 * Error message when an active job exceeds STALE_AFTER_SECONDS without progressing.
	 *
	 * @return string
	 */
	abstract protected function staleTimeoutMessage();

	/**
	 * Error message when the site-wide staging mutex is lost mid-job.
	 *
	 * @return string
	 */
	abstract protected function lockLostMessage();

	/**
	 * Handle an active job whose phase-state file has exceeded STALE_AFTER_SECONDS.
	 *
	 * @param array $stale Persisted state of the stale active job.
	 *
	 * @return array
	 */
	abstract protected function handleStaleActiveJob( array $stale );

	/**
	 * Optional subclass cleanup before resetting an existing job under controller.lock.
	 *
	 * @param array $old Previous persisted state.
	 *
	 * @return void
	 */
	protected function beforeResetLocked( array $old ) {}

	/**
	 * Optional hook invoked right before returning a running envelope for a live own verb.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	protected function onOwnStepStillRunning( array $state ) {}

	/**
	 * Envelope returned by status() when the job is already in PHASE_DONE.
	 *
	 * @param array $state Current state.
	 *
	 * @return array
	 */
	protected function statusDoneEnvelope( array $state ) {
		return $this->envelope( 'success', $state );
	}

	/**
	 * Absolute job directory for CopyEngine state, phase-state.json, lock, and completion markers.
	 *
	 * @return string
	 */
	protected function jobDir() {
		return trailingslashit( $this->staging->getProductionDir() ) . 'nfd-private/' . $this->jobSubdir();
	}

	/**
	 * Absolute path to the persisted phase-state file.
	 *
	 * @return string
	 */
	protected function statePath() {
		return $this->jobDir() . '/phase-state.json';
	}

	/**
	 * Absolute path to the controller's advisory lock file.
	 *
	 * @return string
	 */
	protected function controllerLockPath() {
		return $this->jobDir() . '/controller.lock';
	}

	/**
	 * Absolute path to a per-step completion marker inside jobDir().
	 *
	 * @param string $name Marker filename (one of MARKER_*).
	 *
	 * @return string
	 */
	protected function markerPath( $name ) {
		return $this->jobDir() . '/' . $name;
	}

	/**
	 * Lazily build (and reuse) the CopyEngine instance.
	 *
	 * @return CopyEngine
	 */
	protected function engine() {
		if ( null === $this->engine ) {
			$this->engine = new CopyEngine( $this->engineConfig() );
		}

		return $this->engine;
	}

	/**
	 * Lazily build (and reuse) the site-wide staging command mutex handle.
	 *
	 * @return StagingCommandLock
	 */
	protected function lock() {
		if ( null === $this->lock ) {
			$this->lock = new StagingCommandLock( $this->staging->getProductionDir() );
		}

		return $this->lock;
	}

	/**
	 * Return this job's validated lock token, or empty string if absent/malformed.
	 *
	 * @param array $state Current state.
	 *
	 * @return string
	 */
	protected function jobToken( array $state ) {
		return isset( $state['lock_token'] ) && is_string( $state['lock_token'] ) ? $state['lock_token'] : '';
	}

	/**
	 * Do at most one bounded unit of work (one bash verb OR one CopyEngine burst) and return progress.
	 *
	 * @param bool $restart When true, discard any prior job and start fresh (unless our own bash verb
	 *                      from an active non-stale job is still running).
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
				'message'  => $this->dirCreateErrorMessage(),
			);
		}

		if ( function_exists( 'error_clear_last' ) ) {
			error_clear_last();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$lock = @fopen( $this->controllerLockPath(), 'cb' );
		if ( false === $lock ) {
			$err     = error_get_last();
			$message = $this->lockOpenErrorMessage();
			if ( is_array( $err ) && ! empty( $err['message'] ) ) {
				$message .= ' (' . $err['message'] . ')';
			}
			return array(
				'status'   => 'error',
				'phase'    => self::PHASE_ERROR,
				'progress' => array(),
				'message'  => $message,
			);
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $this->status();
		}

		try {
			if ( $restart ) {
				// If a gateway timeout caused the UI to retry restart=true while our own bash verb
				// is still actively running, do not tear down the live job; resume polling cleanly.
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
				$stale = $this->loadState( false );
				// Only expire active (non-terminal) jobs: a completed PHASE_DONE or already-failed
				// PHASE_ERROR job that is older than STALE_AFTER_SECONDS must never be overwritten.
				if ( $this->isActivePhase( $stale['phase'] ) ) {
					return $this->handleStaleActiveJob( $stale );
				}
			}

			$state = $this->loadState( true );

			return $this->stepPhase( $state );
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
			return $this->statusDoneEnvelope( $state );
		}

		return $this->envelope( $this->phaseStatus( $state['phase'] ), $state );
	}

	/**
	 * Whether a job exists and has not yet reached a terminal phase or gone stale.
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
	 * Whether a phase name represents an active (non-terminal) phase.
	 *
	 * @param string $phase Phase name.
	 *
	 * @return bool
	 */
	protected function isActivePhase( $phase ) {
		return in_array( $phase, $this->activePhases(), true );
	}

	/**
	 * Whether the persisted phase-state file has not been touched within the stale window.
	 *
	 * @return bool
	 */
	protected function isStale() {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime = @filemtime( $this->statePath() );
		return false !== $mtime && $mtime < ( time() - self::STALE_AFTER_SECONDS );
	}

	/**
	 * Discard any prior job so a fresh run starts clean. Call only under controller.lock.
	 *
	 * @return void
	 */
	protected function resetLocked() {
		if ( is_file( $this->statePath() ) ) {
			$old       = $this->loadState( false );
			$old_token = $this->jobToken( $old );

			$this->beforeResetLocked( $old );

			$this->lock()->releaseIfOurs( $old_token );
			$this->staging->withdrawCompatLockPublication( $old_token );
		}

		$this->engine()->cleanup();
		$this->engine = null;

		$this->deleteAllStepMarkers();
		if ( is_file( $this->statePath() ) ) {
			wp_delete_file( $this->statePath() );
		}
	}

	/**
	 * Return a running envelope when our own previous bash verb is still actively holding the lock.
	 *
	 * Deliberately does NOT rewrite phase-state.json so the stale window stays bounded.
	 *
	 * @param array $state Current state.
	 *
	 * @return array|null
	 */
	protected function ownStepStillRunning( array $state ) {
		if ( ! $this->lock()->heldByOwnLiveProcess( $this->jobToken( $state ) ) ) {
			return null;
		}

		$this->onOwnStepStillRunning( $state );

		return $this->envelope( 'running', $state );
	}

	/**
	 * Whether a completion marker file exists and carries this job's exact lock token.
	 *
	 * @param array  $state       Current state.
	 * @param string $marker_name Marker filename (one of MARKER_*).
	 *
	 * @return bool
	 */
	protected function stepMarkerMatches( array $state, $marker_name ) {
		$path = $this->markerPath( $marker_name );
		if ( ! is_file( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$recorded = trim( (string) @file_get_contents( $path ) );
		$token    = $this->jobToken( $state );

		return '' !== $token && hash_equals( $token, $recorded );
	}

	/**
	 * Remove a single completion marker if present.
	 *
	 * @param string $marker_name Marker filename.
	 *
	 * @return void
	 */
	protected function deleteMarker( $marker_name ) {
		$path = $this->markerPath( $marker_name );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Remove all per-step completion markers for this job.
	 *
	 * @return void
	 */
	protected function deleteAllStepMarkers() {
		$this->deleteMarker( self::MARKER_SETUP );
		$this->deleteMarker( self::MARKER_DB );
		$this->deleteMarker( self::MARKER_FINALIZED );
	}

	/**
	 * Release the staging mutex if we still hold it, and withdraw compat-channel publication when released.
	 *
	 * @param string $token Job lock token.
	 *
	 * @return void
	 */
	protected function releaseLockOnFinish( $token ) {
		if ( $this->lock()->releaseIfOurs( $token ) ) {
			$this->staging->withdrawCompatLockPublication( $token );
		}
	}

	/**
	 * Invoke a bash verb through the configured runner, handing it this job's lock token.
	 *
	 * @param string $verb  Verb name.
	 * @param array  $state Current state.
	 *
	 * @return array|\WP_Error
	 */
	protected function callVerb( $verb, array $state ) {
		return call_user_func( $this->verb_runner, $verb, $this->jobToken( $state ) );
	}

	/**
	 * Whether a verb response indicates failure.
	 *
	 * @param mixed $response Verb response.
	 *
	 * @return bool
	 */
	protected function verbFailed( $response ) {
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
	protected function verbMessage( $response, $fallback ) {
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
	protected function envelope( $status, array $state, $message = '' ) {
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
	 * Map a phase to its outward status.
	 *
	 * @param string $phase Phase name.
	 *
	 * @return string
	 */
	protected function phaseStatus( $phase ) {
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
	protected function jobExists() {
		return is_file( $this->statePath() );
	}

	/**
	 * Load the phase state, optionally seeding and persisting a fresh setup-phase state.
	 *
	 * @param bool $create_if_missing When true, seed and persist a fresh setup-phase state.
	 *
	 * @return array
	 */
	protected function loadState( $create_if_missing ) {
		$path = $this->statePath();
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw     = @file_get_contents( $path );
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
	 * Initial phase state for a fresh job.
	 *
	 * @return array
	 */
	protected function defaultState() {
		return array(
			'phase'      => self::PHASE_SETUP,
			'started_at' => time(),
			'progress'   => array(),
			'message'    => '',
			'lock_token' => Staging::randomToken(),
		);
	}

	/**
	 * Persist the phase state atomically (temp file + length check + rename).
	 *
	 * Suppresses filesystem warnings so a disk-full/quota failure cannot corrupt REST JSON output,
	 * verifies the full JSON payload was written before renaming, and logs persistence errors.
	 *
	 * @param array $state State to persist.
	 *
	 * @return bool True on success, false if persistence failed.
	 */
	protected function saveState( array $state ) {
		$dir = $this->jobDir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			$this->log( 'ERROR', $this->copyLogStep(), 'Failed to create job directory for phase-state.json.' );
			return false;
		}

		$json = wp_json_encode( $state );
		if ( false === $json ) {
			$this->log( 'ERROR', $this->copyLogStep(), 'Failed to JSON-encode phase state.' );
			return false;
		}

		$tmp = $this->statePath() . '.tmp-' . getmypid();
		if ( function_exists( 'error_clear_last' ) ) {
			error_clear_last();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = @file_put_contents( $tmp, $json, LOCK_EX );
		if ( false === $written || strlen( $json ) !== $written ) {
			$err = error_get_last();
			wp_delete_file( $tmp );
			$this->log(
				'ERROR',
				$this->copyLogStep(),
				sprintf(
					'Failed to write phase-state temp file (%s).',
					is_array( $err ) && ! empty( $err['message'] ) ? $err['message'] : 'short write'
				)
			);
			return false;
		}

		if ( function_exists( 'error_clear_last' ) ) {
			error_clear_last();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $this->statePath() ) ) {
			$err = error_get_last();
			wp_delete_file( $tmp );
			$this->log(
				'ERROR',
				$this->copyLogStep(),
				sprintf(
					'Failed to rename phase-state temp file (%s).',
					is_array( $err ) && ! empty( $err['message'] ) ? $err['message'] : 'rename failed'
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Log enumeration completion, 10% copy milestones, and copy completion to nfd-staging.log.
	 *
	 * @param array $state  Controller state (updated with milestone markers).
	 * @param array $result Latest CopyEngine advance() result.
	 *
	 * @return void
	 */
	protected function logCopyProgress( array &$state, array $result ) {
		$progress    = isset( $result['progress'] ) && is_array( $result['progress'] ) ? $result['progress'] : array();
		$copy_phase  = isset( $progress['phase'] ) ? (string) $progress['phase'] : '';
		$files_done  = isset( $progress['files_done'] ) ? (int) $progress['files_done'] : 0;
		$files_total = isset( $progress['files_total'] ) ? (int) $progress['files_total'] : 0;
		$bytes_done  = isset( $progress['bytes_done'] ) ? (int) $progress['bytes_done'] : 0;
		$bytes_total = isset( $progress['bytes_total'] ) ? (int) $progress['bytes_total'] : 0;
		$percent     = isset( $progress['percent'] ) ? (int) $progress['percent'] : 0;
		$step        = $this->copyLogStep();

		if ( empty( $state['log_enum_done'] ) && in_array( $copy_phase, array( CopyCheckpoint::PHASE_COPY, CopyCheckpoint::PHASE_DONE ), true ) ) {
			$state['log_enum_done'] = true;
			$this->log(
				'INFO',
				$step,
				sprintf( 'Enumerated %d files (%d bytes); copying content.', $files_total, $bytes_total )
			);
		}

		$bucket      = (int) ( floor( $percent / 10 ) * 10 );
		$last_bucket = isset( $state['log_last_percent'] ) ? (int) $state['log_last_percent'] : 0;
		if ( CopyCheckpoint::PHASE_COPY === $copy_phase && $bucket > $last_bucket ) {
			$state['log_last_percent'] = $bucket;
			$this->log(
				'INFO',
				$step,
				sprintf( 'Progress: %d%% (%d/%d files, %d/%d bytes).', $percent, $files_done, $files_total, $bytes_done, $bytes_total )
			);
		}

		if ( 'success' === $result['status'] ) {
			$this->log(
				'INFO',
				$step,
				sprintf(
					'Copy complete (%d/%d files, %d bytes); moving to %s.',
					$files_done,
					$files_total,
					$bytes_done,
					$this->nextPhaseAfterCopyLabel()
				)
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
	protected function log( $level, $step, $message ) {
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
