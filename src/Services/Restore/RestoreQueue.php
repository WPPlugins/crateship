<?php
/**
 * RestoreQueue
 *
 * Executes restore tasks sequentially with retry and logging.
 *
 * @package Crateship\Services\Restore
 */

namespace Crateship\Services\Restore;

use Crateship\Exceptions\RecoveryException;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RestoreQueue Class
 */
class RestoreQueue {

	/**
	 * Queue of tasks.
	 *
	 * @var array
	 */
	private $queue = array();

	/**
	 * Current task index.
	 *
	 * @var int
	 */
	private $current_index = 0;

	/**
	 * Maximum retry attempts.
	 *
	 * @var int
	 */
	private $max_retries = 3;

	/**
	 * Retry delay in seconds.
	 *
	 * @var int
	 */
	private $retry_delay = 5;

	/**
	 * Execution statistics.
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $progress_callback = null;

	/**
	 * Task results.
	 *
	 * @var array
	 */
	private $task_results = array();

	/**
	 * Failed tasks.
	 *
	 * @var array
	 */
	private $failed_tasks = array();

	/**
	 * Constructor.
	 *
	 * @param array $tasks Initial task queue.
	 */
	public function __construct( $tasks = array() ) {
		$this->queue = $tasks;
	}

	/**
	 * Set maximum retry attempts.
	 *
	 * @param int $max_retries Maximum retry attempts.
	 * @return void
	 */
	public function set_max_retries( $max_retries ) {
		$this->max_retries = max( 1, intval( $max_retries ) );
	}

	/**
	 * Set retry delay.
	 *
	 * @param int $delay Delay in seconds.
	 * @return void
	 */
	public function set_retry_delay( $delay ) {
		$this->retry_delay = max( 0, intval( $delay ) );
	}

	/**
	 * Set progress callback.
	 *
	 * @param callable $callback Progress callback function.
	 * @return void
	 */
	public function set_progress_callback( $callback ) {
		if ( is_callable( $callback ) ) {
			$this->progress_callback = $callback;
		}
	}

	/**
	 * Add task to queue.
	 *
	 * @param callable $task Task callback.
	 * @param string   $name Task name.
	 * @param array    $context Task context data.
	 * @return void
	 */
	public function add_task( $task, $name = '', $context = array() ) {
		$this->queue[] = array(
			'task' => $task,
			'name' => $name ?: 'task_' . count( $this->queue ),
			'context' => $context,
		);
	}

	/**
	 * Add tasks to queue.
	 *
	 * @param array $tasks Array of tasks.
	 * @return void
	 */
	public function add_tasks( $tasks ) {
		foreach ( $tasks as $task ) {
			if ( is_callable( $task ) ) {
				$this->add_task( $task );
			} elseif ( isset( $task['task'] ) && is_callable( $task['task'] ) ) {
				$this->add_task(
					$task['task'],
					isset( $task['name'] ) ? $task['name'] : '',
					isset( $task['context'] ) ? $task['context'] : array()
				);
			}
		}
	}

	/**
	 * Execute queue.
	 *
	 * @return array Execution results.
	 * @throws RecoveryException If critical failure occurs.
	 */
	public function execute() {
		// Initialize statistics.
		$this->stats = array(
			'total_tasks' => count( $this->queue ),
			'completed_tasks' => 0,
			'failed_tasks' => 0,
			'retried_tasks' => 0,
			'start_time' => microtime( true ),
			'end_time' => 0,
		);

		$this->current_index = 0;
		$this->task_results = array();
		$this->failed_tasks = array();

		// Trigger progress callback.
		$this->trigger_progress( 'queue_start', array(
			'total_tasks' => $this->stats['total_tasks'],
		) );

		// Execute tasks sequentially.
		foreach ( $this->queue as $index => $task_data ) {
			$this->current_index = $index;
			$result = $this->execute_task_with_retry( $task_data, $index );

			$this->task_results[ $index ] = $result;

			if ( $result['success'] ) {
				$this->stats['completed_tasks']++;
			} else {
				$this->stats['failed_tasks']++;
				$this->failed_tasks[] = array(
					'index' => $index,
					'name' => $task_data['name'],
					'error' => $result['error'],
					'retries' => $result['retries'],
				);
			}
		}

		// Finalize statistics.
		$this->stats['end_time'] = microtime( true );
		$this->stats['duration'] = round( $this->stats['end_time'] - $this->stats['start_time'], 3 );

		// Trigger progress callback.
		$this->trigger_progress( 'queue_complete', array(
			'statistics' => $this->stats,
		) );

		return array(
			'success' => $this->stats['failed_tasks'] === 0,
			'statistics' => $this->stats,
			'task_results' => $this->task_results,
			'failed_tasks' => $this->failed_tasks,
		);
	}

	/**
	 * Execute task with retry logic.
	 *
	 * @param array $task_data Task data.
	 * @param int   $index Task index.
	 * @return array Task result.
	 */
	private function execute_task_with_retry( $task_data, $index ) {
		$task = $task_data['task'];
		$name = $task_data['name'];
		$context = $task_data['context'];

		$result = array(
			'success' => false,
			'error' => null,
			'retries' => 0,
			'duration' => 0,
			'output' => null,
		);

		$attempt = 0;
		$last_error = null;

		while ( $attempt <= $this->max_retries ) {
			$attempt++;
			$start_time = microtime( true );

			// Trigger progress callback.
			$this->trigger_progress( 'task_start', array(
				'task_name' => $name,
				'task_index' => $index,
				'attempt' => $attempt,
				'max_attempts' => $this->max_retries + 1,
			) );

			try {
				// Execute task.
				$output = call_user_func( $task, $context );

				$duration = microtime( true ) - $start_time;

				// Task succeeded.
				$result['success'] = true;
				$result['duration'] = round( $duration, 3 );
				$result['output'] = $output;
				$result['retries'] = $attempt - 1;

				// Log success.
				$this->log_task_success( $name, $attempt, $duration, $output );

				// Trigger progress callback.
				$this->trigger_progress( 'task_complete', array(
					'task_name' => $name,
					'task_index' => $index,
					'attempt' => $attempt,
					'duration' => $duration,
				) );

				break;

			} catch ( \Exception $e ) {
				$duration = microtime( true ) - $start_time;
				$last_error = $e;

				// Log failure.
				$this->log_task_failure( $name, $attempt, $e );

				// Trigger progress callback.
				$this->trigger_progress( 'task_failed', array(
					'task_name' => $name,
					'task_index' => $index,
					'attempt' => $attempt,
					'error' => $e->getMessage(),
					'will_retry' => $attempt <= $this->max_retries,
				) );

				// Check if we should retry.
				if ( $attempt <= $this->max_retries ) {
					$this->stats['retried_tasks']++;

					// Wait before retry.
					if ( $this->retry_delay > 0 ) {
						sleep( $this->retry_delay );
					}
				} else {
					// Max retries reached.
					$result['error'] = $e->getMessage();
					$result['duration'] = round( $duration, 3 );
					$result['retries'] = $attempt - 1;
				}
			}
		}

		return $result;
	}

	/**
	 * Log task success.
	 *
	 * @param string $task_name Task name.
	 * @param int    $attempt Attempt number.
	 * @param float  $duration Duration in seconds.
	 * @param mixed  $output Task output.
	 * @return void
	 */
	private function log_task_success( $task_name, $attempt, $duration, $output ) {
		$message = sprintf(
			'Task "%s" succeeded on attempt %d (duration: %.3fs)',
			$task_name,
			$attempt,
			$duration
		);

		crateship_log_info( $message );
	}

	/**
	 * Log task failure.
	 *
	 * @param string   $task_name Task name.
	 * @param int      $attempt Attempt number.
	 * @param \Exception $exception Exception.
	 * @return void
	 */
	private function log_task_failure( $task_name, $attempt, $exception ) {
		$message = sprintf(
			'Task "%s" failed on attempt %d: %s',
			$task_name,
			$attempt,
			$exception->getMessage()
		);

		crateship_log_error( $message );
	}

	/**
	 * Trigger progress callback.
	 *
	 * @param string $event Event name.
	 * @param array  $data Event data.
	 * @return void
	 */
	private function trigger_progress( $event, $data = array() ) {
		if ( is_callable( $this->progress_callback ) ) {
			call_user_func( $this->progress_callback, $event, $data, $this->stats );
		}
	}

	/**
	 * Get queue statistics.
	 *
	 * @return array Statistics.
	 */
	public function get_statistics() {
		return $this->stats;
	}

	/**
	 * Get task results.
	 *
	 * @return array Task results.
	 */
	public function get_task_results() {
		return $this->task_results;
	}

	/**
	 * Get failed tasks.
	 *
	 * @return array Failed tasks.
	 */
	public function get_failed_tasks() {
		return $this->failed_tasks;
	}

	/**
	 * Get queue size.
	 *
	 * @return int Queue size.
	 */
	public function get_queue_size() {
		return count( $this->queue );
	}

	/**
	 * Clear queue.
	 *
	 * @return void
	 */
	public function clear_queue() {
		$this->queue = array();
		$this->current_index = 0;
		$this->task_results = array();
		$this->failed_tasks = array();
	}

	/**
	 * Reset statistics.
	 *
	 * @return void
	 */
	public function reset_statistics() {
		$this->stats = array();
	}

	/**
	 * Pause execution.
	 *
	 * @return void
	 */
	public function pause() {
		// Implementation for pausing execution.
		// This would require more complex state management.
		$this->trigger_progress( 'queue_paused', array(
			'current_index' => $this->current_index,
		) );
	}

	/**
	 * Resume execution.
	 *
	 * @return void
	 */
	public function resume() {
		// Implementation for resuming execution.
		// This would require more complex state management.
		$this->trigger_progress( 'queue_resumed', array(
			'current_index' => $this->current_index,
		) );
	}

	/**
	 * Stop execution.
	 *
	 * @return void
	 */
	public function stop() {
		// Implementation for stopping execution.
		// This would require more complex state management.
		$this->trigger_progress( 'queue_stopped', array(
			'current_index' => $this->current_index,
		) );
	}

	/**
	 * Get current task index.
	 *
	 * @return int Current index.
	 */
	public function get_current_index() {
		return $this->current_index;
	}

	/**
	 * Get remaining task count.
	 *
	 * @return int Remaining count.
	 */
	public function get_remaining_count() {
		return count( $this->queue ) - $this->current_index - 1;
	}

	/**
	 * Check if queue is empty.
	 *
	 * @return bool True if empty.
	 */
	public function is_empty() {
		return empty( $this->queue );
	}
}
