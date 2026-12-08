<?php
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
$results = $this->get('results');
$will_change = 0;
foreach($results as $result) {
	if($result['outcome'] == ServerBulkAction::CHANGED) $will_change++;
}
?>
<h1>Confirm: <?php out($this->get('title'))?></h1>
<div class="alert alert-warning">
	<p><strong>Nothing has been changed yet.</strong> <?php out(ucfirst(bulk_results_summary($results, true)))?>.</p>
	<p><?php out($this->get('warning'))?></p>
</div>
<?php show_bulk_results($results, true) ?>
<div class="row bulk-confirm-buttons">
	<div class="col-md-8">
		<form method="post" action="<?php outurl($this->data->relative_request_url.'#'.$this->get('tab'))?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<?php foreach($this->data->server_names as $server_name) { ?>
			<input type="hidden" name="selected_servers[]" value="<?php out($server_name) ?>">
			<?php } ?>
			<?php foreach($this->get('fields') as $field) { ?>
			<input type="hidden" name="<?php out($field[0]) ?>" value="<?php out($field[1]) ?>">
			<?php } ?>
			<button type="submit" name="confirmed" value="1" class="btn btn-<?php out($this->get('danger') ? 'danger' : 'primary')?> btn-block"<?php if($will_change == 0) out(' disabled') ?>><?php out($this->get('button'))?> on <?php out($will_change)?> server<?php out($will_change == 1 ? '' : 's')?></button>
		</form>
	</div>
	<div class="col-md-4">
		<form method="post" action="<?php outurl($this->data->relative_request_url.'#'.$this->get('tab'))?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<?php foreach($this->data->server_names as $server_name) { ?>
			<input type="hidden" name="selected_servers[]" value="<?php out($server_name) ?>">
			<?php } ?>
			<button type="submit" class="btn btn-default btn-block">Cancel</button>
		</form>
	</div>
</div>
