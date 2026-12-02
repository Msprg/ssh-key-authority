<?php
##
## Copyright 2013-2017 Opera Software AS
## Modifications Copyright 2021 Leitwerk AG
##
## Licensed under the Apache License, Version 2.0 (the "License");
## you may not use this file except in compliance with the License.
## You may obtain a copy of the License at
##
## http://www.apache.org/licenses/LICENSE-2.0
##
## Unless required by applicable law or agreed to in writing, software
## distributed under the License is distributed on an "AS IS" BASIS,
## WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
## See the License for the specific language governing permissions and
## limitations under the License.
##

/**
 * Represent the message of an exception (that might consist of multiple, chained
 * exceptions) as one string.
 *
 * @param Exception $e The exception to describe
 */
function describe_oneline(Exception $e) {
	$prev = $e->getPrevious();
	if ($prev === null) {
		return $e->getMessage();
	} else {
		return $e->getMessage() . ": " . describe_oneline($prev);
	}
}

/**
 * Read the content from multiple streams in parallel until each stream reached eof.
 *
 * @param array $streams An array of streams to read from.
 * @return array An array of strings (output read from the streams)
 */
function read_streams(array $streams): array {
	$output = [];
	foreach ($streams as $stream) {
		$output[] = "";
		stream_set_blocking($stream, false);
	}
	while (!empty($streams)) {
		$sel_streams = $streams;
		$wr_streams = null;
		$err_streams = null;
		stream_select($sel_streams, $wr_streams, $err_streams, null);
		foreach ($sel_streams as $i => $stream) {
			$output[$i] .= fread($stream, 4096);
			if (feof($stream)) {
				unset($streams[$i]);
			}
		}
	}
	return $output;
}

/**
* Synchronization child process object
*/
class SyncProcess {
	private $handle;
	private $pipes;
	private $finished = false;
	private $output = '';
	private $errors = '';
	private $request;
	private $exit_status;

	/**
	* Create a new sync process
	* @param string $command command to run
	* @param array $args arguments
	* @param Request $request object that triggered this sync
	*/
	public function __construct($command, $args, $request = null) {
		global $config;
		$timeout_util = $config['general']['timeout_util'];

		$this->request = $request;
		$this->output = '';
		$descriptorspec = array(
			0 => array("pipe", "r"),  // stdin
			1 => array("pipe", "w"),  // stdout
			2 => array("pipe", "w"),  // stderr
			3 => array("pipe", "w")   //
		);
		switch ($timeout_util) {
			case "BusyBox":
				$commandline = '/usr/bin/timeout -t 60 '.$command.' '.implode(' ', array_map('escapeshellarg', $args));
				break;
			default:
				// The status of the sync process itself is what counts: one that was told to stop but finished its
				// work, or reported the timeout itself, has not failed. After connecting, a sync does not let
				// itself be stopped half way; one that still has not ended four minutes later hangs and is
				// killed, which is then reported as an internal error and tried again.
				$commandline = '/usr/bin/timeout --preserve-status -k 240s 60s '.$command.' '.implode(' ', array_map('escapeshellarg', $args));
		}

		$this->handle = proc_open($commandline, $descriptorspec, $this->pipes);
		stream_set_blocking($this->pipes[1], 0);
		stream_set_blocking($this->pipes[2], 0);
	}

	/**
	* Take what the child process has written so far and see whether it has ended. Never waits: the daemon
	* looks after many of these at once, and one slow sync must not hold up the others or new requests.
	* @return bool true if the process has ended; its output and exit status are then available
	*/
	public function poll() {
		if($this->finished) return true;
		$this->output .= $this->read_available($this->pipes[1]);
		$this->errors .= $this->read_available($this->pipes[2]);
		$status = proc_get_status($this->handle);
		if($status['running']) return false;
		// What it wrote between the read above and its end
		$this->output .= $this->read_available($this->pipes[1]);
		$this->errors .= $this->read_available($this->pipes[2]);
		// The exit code is only reported by the first status call after the end, proc_close() no longer has it
		$this->exit_status = $status['exitcode'];
		foreach($this->pipes as $pipe) {
			fclose($pipe);
		}
		proc_close($this->handle);
		unset($this->handle);
		if($this->errors) {
			// Kept together with the regular output: the error log lines say why, the output says
			// for which server and when
			$this->output .= $this->errors;
		}
		$this->finished = true;
		return true;
	}

	private function read_available($pipe) {
		$data = '';
		while(($chunk = fread($pipe, 8192)) !== false && $chunk !== '') {
			$data .= $chunk;
		}
		return $data;
	}

	/**
	* Wait for the child process to end and get its output.
	* @return array with 'done' and the 'output' of the child process
	*/
	public function get_data() {
		while(!$this->poll()) {
			$read = array($this->pipes[1], $this->pipes[2]);
			$write = null;
			$except = null;
			// Returns as soon as there is output or a pipe was closed, at the latest after 200 ms
			stream_select($read, $write, $except, 0, 200000);
		}
		return array('done' => true, 'output' => $this->output);
	}

	/**
	* @return string what the child process has written, once it has ended
	*/
	public function get_output() {
		return $this->output;
	}

	/**
	 * Check the exit status of the client process.
	 * If the process exited unsuccessfully, set the sync status to failure.
	 * In any case, delete the sync request.
	 */
	public function finish() {
		global $server_dir, $sync_request_dir;
		if(!is_null($this->request)) {
			$this->get_data();
			if ($this->exit_status !== 0) {
				$server = $server_dir->get_server_by_id($this->request->server_id);
				$server->sync_report('sync failure', "Internal error during sync");
				$server->reschedule_sync_request();
			}
			$sync_request_dir->delete_sync_request($this->request);
		}
	}
}
