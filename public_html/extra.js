/*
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
*/
'use strict';

// Handle 'navigate-back' links
$(function() {
	$('a.navigate-back').on('click', function(e) {
		window.history.back();
		event.stopPropagation();
	});
});

// Tab behavior: default to first tab; honor URL hash if present; do not persist selection
$(function() {
	function show_initial_tab() {
		var fragment = window.location.hash.substring(1);
		if (fragment) {
			var $tab = $('.nav-tabs a[href="#' + fragment + '"]');
			if ($tab.length) {
				$tab.tab('show');
				return;
			}
		}
		$('a[data-toggle="tab"]:first').tab('show');
	}
	show_initial_tab();

	// Update URL hash when switching tabs so refresh keeps the selected tab
	$('a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
		if (window.history && history.replaceState) {
			history.replaceState(null, null, e.target.hash);
		} else {
			window.location.hash = e.target.hash;
		}
	});
});

// Remember the expanded-state of a collapsible section
$(function() {
	get_section_from_location();
	window.onpopstate = function(event) {
		get_section_from_location();
	}
	function get_section_from_location() {
		// Javascript to enable link to section
		var url = document.location.toString();
		if(url.match('#')) {
			var fragment = url.split('#')[1];
		} else {
			var fragment = '';
		}
		$(".collapse").each(function(){
			if(this.id == fragment) $(this).addClass("in");
			else $(this).removeClass("in");
		});
	}

	// Do the location modifying code after all other setup, since we don't want the initial loading to trigger this
	$('.panel-collapse').on('show.bs.collapse', function (e) {
		if(history) {
			history.replaceState(null, null, '#' + e.target.id);
		} else {
			window.location.hash = e.target.id;
		}
	});

});

// Show only chosen fingerprint hash format in list views
$(function() {
	$('table th.fingerprint').first().each(function() {
		$(this).append(' ');
		var select = $('<select>');
		var options = ['MD5', 'SHA256'];
		for(var i = 0, option; option = options[i]; i++) {
			select.append($('<option>').text(option).val(option));
		}
		if(localStorage) {
			var fingerprint_hash = localStorage.getItem('preferred_fingerprint_hash');
			if(fingerprint_hash) {
				select.val(fingerprint_hash);
			}
		}
		$(this).append(select);
		select.on('change', function() {
			if(this.value == 'SHA256') {
				$('span.fingerprint_md5').hide();
				$('span.fingerprint_sha256').show();
			} else {
				$('span.fingerprint_sha256').hide();
				$('span.fingerprint_md5').show();
			}
			if(localStorage) {
				localStorage.setItem('preferred_fingerprint_hash', this.value);
			}
		});
	});
});

// Add confirmation dialog to all submit buttons with data-confirm attribute
$(function() {
	$('button[type="submit"][data-confirm]').each(function() {
		$(this).on('click', function() { return confirm($(this).data('confirm')); });
	});
});

// Add "clear field" button functionality
$(function() {
	$('button[data-clear]').each(function() {
		$(this).on('click', function() { this.form[$(this).data('clear')].value = ''; });
	});
});

// Home page dynamic add pubkey form
$(function() {
	$('#add_key_button').on('click', function() {
		$('#help').hide().removeClass('hidden');
		$('#add_key_form').hide().removeClass('hidden');
		$('#add_key_form').show('fast');
		$('#add_key_button').hide();
		$('#add_public_key').focus();
	});
	$('#add_key_form button[type=button].btn-info').on('click', function() {
		$('#help').toggle('fast');
	});
	$('#add_key_form button[type=button].btn-default').on('click', function() {
		$('#add_key_form').hide('fast');
		$('#add_key_button').show();
	});
});

// Show/hide appropriate sections of the server settings form
$(function() {
	var form = $('#server_settings');
	form.each(function() {
		$('#authorization.hide').hide().removeClass('hide');
		$('#ldap_access_options.hide').hide().removeClass('hide');
		$('#history_username_env.hide').hide().removeClass('hide');
		$("input[name='key_management']", form).on('click', function() {display_relevant_options()});
		$("input[name='authorization']", form).on('click', function() {display_relevant_options()});
		function display_relevant_options() {
			if($("input[name='key_management']:checked").val() == 'keys') {
				$('#authorization').show('fast');
				$('#supervision').show('fast');
				$('#history_username_env').show('fast');
				if($("input[name='authorization']:checked").val() == 'manual') {
					$('#ldap_access_options').hide('fast');
				} else {
					$('#ldap_access_options').show('fast');
				}
			} else {
				$('#authorization').hide('fast');
				$('#ldap_access_options').hide('fast');
				$('#supervision').hide('fast');
				$('#history_username_env').hide('fast');
			}
		}

		var ao_command_enabled = $("input[name='access_option[command][enabled]']", form);
		var ao_command_value = $("input[name='access_option[command][value]']", form);
		var ao_from_enabled = $("input[name='access_option[from][enabled]']", form);
		var ao_from_value = $("input[name='access_option[from][value]']", form);
		ao_command_enabled.on('click', function() {ao_update_disabled()});
		ao_from_enabled.on('click', function() {ao_update_disabled()});
		ao_update_disabled();
		function ao_update_disabled() {
			ao_command_value.prop('disabled', !ao_command_enabled.prop('checked'));
			ao_command_value.prop('required', ao_command_enabled.prop('checked'));
			ao_from_value.prop('disabled', !ao_from_enabled.prop('checked'));
			ao_from_value.prop('required', ao_from_enabled.prop('checked'));
		}
	});
});

// Enable/disable relevant sections of the access options form
$(function() {
	var form = $('#access_options');
	form.each(function() {
		var ao_command_enabled = $("input[name='access_option[command][enabled]']", form);
		var ao_command_value = $("input[name='access_option[command][value]']", form);
		var ao_from_enabled = $("input[name='access_option[from][enabled]']", form);
		var ao_from_value = $("input[name='access_option[from][value]']", form);
		var ao_noportfwd_enabled = $("input[name='access_option[no-port-forwarding][enabled]']", form);
		var ao_nox11fwd_enabled = $("input[name='access_option[no-X11-forwarding][enabled]']", form);
		var ao_nopty_enabled = $("input[name='access_option[no-pty][enabled]']", form);

		ao_command_enabled.on('click', function() {ao_update_disabled()});
		ao_from_enabled.on('click', function() {ao_update_disabled()});

		$("button[type='button']", form).on('click', function(e) {
			var preset
			if(preset = $(e.target).attr('data-preset')) {
				$('input:checkbox', form).val([]);
				ao_command_value.val('');
				ao_from_value.val('');
				if(preset == 'command' || preset == 'dbbackup' || preset == 'checkmk') {
					ao_command_enabled.prop('checked', true);
					ao_command_value.focus();
					ao_noportfwd_enabled.prop('checked', true);
					ao_nox11fwd_enabled.prop('checked', true);
					ao_nopty_enabled.prop('checked', true);
				}
				if(preset == 'dbbackup') {
					ao_command_value.val('/usr/bin/innobackupex --slave-info --defaults-file=/etc/mysql/my.cnf /var/tmp');
				} else if (preset == 'checkmk') {
					ao_command_value.val('/usr/bin/check_mk_agent');
				}
			}
			ao_update_disabled();
		});
		ao_update_disabled();
		function ao_update_disabled() {
			ao_command_value.prop('disabled', !ao_command_enabled.prop('checked'));
			ao_command_value.prop('required', ao_command_enabled.prop('checked'));
			ao_from_value.prop('disabled', !ao_from_enabled.prop('checked'));
			ao_from_value.prop('required', ao_from_enabled.prop('checked'));
		}
	});
});

// Provide dynamic reassign form on user page
$(function() {
	$('button[data-reassign]').on('click', function() {
		var id = $(this).data('reassign');
		var table = $('#' + id);
		var cell = document.createElement('th');
		var checkbox = document.createElement('input');
		checkbox.type = 'checkbox';
		$(checkbox).on('click', function() {$("input[type='checkbox']", table).prop('checked', this.checked)});
		cell.appendChild(checkbox);
		table.children('thead').children('tr').prepend(cell);
		table.children('tbody').children('tr').each(function() {
			var hostname = $(this).children('td:first-child').text().trim();
			var cell = document.createElement('td');
			var checkbox = document.createElement('input');
			checkbox.type = 'checkbox';
			checkbox.name = 'servers[]';
			checkbox.value = hostname;
			cell.appendChild(checkbox);
			$(this).prepend(cell);
		});
		$(this).parent().append('<div class="form-group"><label>Reassign to <input type="text" name="reassign_to" class="form-control"></label></div>');
		$(this).parent().append('<div class="form-group"><button type="submit" name="reassign_servers" class="btn btn-primary">Reassign selected servers</button></div>');
		$(this).remove();
	});
});

// Server sync status
$(function() {
	var status_div = $('#server_sync_status');
	status_div.each(function() {
		// "Explain" opens what the server says about its own status message, in place
		var explanation_div = $('#server_sync_explanation');
		var explain_button = $('button.sync-explain', status_div);
		explain_button.on('click', function() {
			var open = explanation_div.hasClass('hidden');
			explanation_div.toggleClass('hidden', !open);
			explain_button.attr('aria-expanded', open ? 'true' : 'false');
		});
		var timeout = 1000;
		var max_timeout = 10000;
		// A request that fails is repeated a few times before giving up, as a web server restart takes a moment
		var failures = 0;
		var max_failures = 5;
		var poll = false;
		if(status_div.data('class')) {
			update_server_sync_status(status_div.data('class'), status_div.data('message'), status_div.data('date'), status_div.data('explanation'));
		} else {
			$('span', status_div).addClass('text-warning');
			$('span', status_div).text('Pending');
			poll = true;
		}
		$('span.server_account_sync_status').each(function() {
			if($(this).data('class')) {
				update_server_account_sync_status(this.id, $(this).data('class'), $(this).data('message'));
			} else {
				// An account can have a sync of its own waiting while none is queued for the whole server
				update_server_account_sync_status(this.id, 'warning', 'Pending');
				$(this).data('pending', true);
				poll = true;
			}
		});
		if(poll) get_server_sync_status();
		function get_server_sync_status() {
			var xhr = $.ajax({
				url: window.location.pathname + '/sync_status',
				dataType: 'json'
			});
			xhr.done(function(status) {
				if(!status || typeof status != 'object') {
					sync_status_unavailable();
					return;
				}
				failures = 0;
				var pending = !!status.pending;
				if(status.pending && status.daemon_warning) {
					// Nothing will come of waiting; say so instead of showing a spinner for ever. The page
					// keeps asking, so the status appears by itself once the daemon is back.
					$('span', status_div).removeClass('text-success text-warning text-muted').addClass('text-danger').text('Pending, but the sync daemon is not running');
					$('div.spinner', status_div).addClass('hidden');
				} else if(status.pending) {
					// Also after the daemon has come back: the notice above must not stay
					$('span', status_div).removeClass('text-success text-danger text-muted').addClass('text-warning').text('Pending');
					$('div.spinner', status_div).removeClass('hidden');
				}
				if(!status.pending) {
					update_server_sync_status(sync_status_class(status.sync_status), sync_status_message(status), status.last_sync ? status.last_sync.date : null, status.explanation);
				}
				$.each(status.accounts || [], function(index, item) {
					if(item.pending) {
						pending = true;
					} else {
						var classname = 'warning';
						var message = 'Not synced';
						if(item.sync_status == 'proposed') { classname = 'info'; message = 'Requested'; }
						if(item.sync_status == 'sync success') { classname = 'success'; message = 'Synced'; }
						if(item.sync_status == 'sync failure') { classname = 'danger'; message = 'Failed'; }
						update_server_account_sync_status('server_account_sync_status_' + item.name, classname, message);
					}
				});
				if(pending) {
					timeout = Math.min(timeout * 1.5, max_timeout);
					setTimeout(get_server_sync_status, timeout);
				}
			});
			xhr.fail(function(xhr, text_status) {
				failures++;
				// An answer that is not JSON is the login page of an expired session or an error page.
				// Asking again would not change it.
				if(text_status == 'parsererror' || failures > max_failures) {
					sync_status_unavailable();
				} else {
					timeout = Math.min(timeout * 1.5, max_timeout);
					setTimeout(get_server_sync_status, timeout);
				}
			});
		}
		function sync_status_class(sync_status) {
			if(sync_status == 'sync success') return 'success';
			if(sync_status == 'sync failure') return 'danger';
			// 'sync warning', 'not synced yet' and anything this script does not know
			return 'warning';
		}
		function sync_status_message(status) {
			if(status.last_sync && status.last_sync.details) return status.last_sync.details;
			if(status.message) return status.message;
			return 'Not synced yet';
		}
		function sync_status_unavailable() {
			update_server_sync_status('muted', 'Could not get the sync status', null, null);
			$('span.server_account_sync_status').each(function() {
				if($(this).data('pending')) {
					$(this).removeClass('text-success text-warning text-danger text-info').addClass('text-muted').text('Unknown');
				}
			});
		}
		function update_server_sync_status(classname, message, date, explanation) {
			$('span', status_div).removeClass('text-success text-warning text-danger text-muted');
			$('span', status_div).addClass('text-' + classname);
			$('span', status_div).text(message);
			// The text is stored when it changes, so its date tells how long it has been standing
			$('small.sync-status-date', status_div).text(date ? '(since ' + date + ')' : '');
			if(explanation && typeof explanation == 'object' && explanation.meaning) {
				// Filled in as text: the message can contain what a target server sent
				$('.sync-explanation-meaning', explanation_div).text(explanation.meaning);
				var steps = $('.sync-explanation-steps', explanation_div).empty();
				$.each(explanation.steps || [], function(index, step) {
					steps.append($('<li>').text(step));
				});
				explain_button.removeClass('hidden');
			} else {
				// Nothing to explain (any more): a successful sync, or no status at all
				explain_button.addClass('hidden').attr('aria-expanded', 'false');
				explanation_div.addClass('hidden');
			}
			$('div.spinner', status_div).remove();
			$('button[name=sync]', status_div).removeClass('invisible');
		}
		function update_server_account_sync_status(id, classname, message) {
			// Not a selector: an account name may contain '.' and other characters that mean something there
			var cell = $(document.getElementById(id));
			cell.removeClass('text-success text-warning text-danger text-info text-muted');
			cell.addClass('text-' + classname);
			cell.text(message);
			if(message != 'Pending') cell.removeData('pending');
		}
	});
});

// Server account sync status
$(function() {
	var status_div = $('#server_account_sync_status');
	status_div.each(function() {
		var timeout = 1000;
		var max_timeout = 10000;
		var failures = 0;
		var max_failures = 5;
		if(status_div.data('class')) {
			update_server_account_sync_status(status_div.data('class'), status_div.data('message'));
		} else {
			$('span', status_div).addClass('text-warning');
			$('span', status_div).text('Pending');
			get_server_account_sync_status();
		}
		function get_server_account_sync_status() {
			var xhr = $.ajax({
				url: window.location.pathname + '/sync_status',
				dataType: 'json'
			});
			xhr.done(function(status) {
				if(!status || typeof status != 'object') {
					update_server_account_sync_status('muted', 'Could not get the sync status');
					return;
				}
				failures = 0;
				if(status.pending) {
					timeout = Math.min(timeout * 1.5, max_timeout);
					setTimeout(get_server_account_sync_status, timeout);
				} else {
					var classname = 'warning';
					var message = 'Not synced';
					if(status.sync_status == 'proposed') { classname = 'info'; message = 'Requested'; }
					if(status.sync_status == 'sync success') { classname = 'success'; message = 'Synced'; }
					if(status.sync_status == 'sync failure') { classname = 'danger'; message = 'Failed'; }
					update_server_account_sync_status(classname, message);
				}
			});
			xhr.fail(function(xhr, text_status) {
				failures++;
				// As for the server: an answer that is not JSON will not get better by asking again
				if(text_status == 'parsererror' || failures > max_failures) {
					update_server_account_sync_status('muted', 'Could not get the sync status');
				} else {
					timeout = Math.min(timeout * 1.5, max_timeout);
					setTimeout(get_server_account_sync_status, timeout);
				}
			});
		}
		function update_server_account_sync_status(classname, message) {
			$('span', status_div).removeClass('text-success text-warning text-danger text-info text-muted');
			$('span', status_div).addClass('text-' + classname);
			$('span', status_div).text(message);
			$('div.spinner', status_div).remove();
		}
	});
});

// Server add form - multiple leader autocomplete
$(function() {
	var server_admin = $('input#server_admin');
	server_admin.each(function() {
		server_admin.on('keydown', function(event) {
			var keycode = (event.keyCode ? event.keyCode : event.which);
			if((keycode == 13 || keycode == 32 || keycode == 188) && $("#server_admin").val() != '') { // Enter, space, comma
				appendAdmin();
				// Reset focus to remove <datalist> autocomplete dialog
				$("#server_admin").blur();
				$("#server_admin").focus();
				return false;
			}
		});
		server_admin.on('blur', function(event) {
			if($("#server_admin").val()) {
				appendAdmin();
			}
		});
		function appendAdmin() {
			if($("#server_admins").val()) {
				$("#server_admins").val($("#server_admins").val() + ', ' + $("#server_admin").val());
			} else {
				$("#server_admins").val($("#server_admin").val());
			}
			$("#server_admin").val("");
			$("#server_admins").removeClass('hidden');
			$("#server_admin").removeAttr("required");
		}
		$('input#server_admins').on('blur', function(event) {
			if(!$("#server_admins").val()) {
				$("#server_admins").addClass('hidden');
				$("#server_admin").attr("required", "");
			}
		});
		if($("#server_admins").val()) {
			$("#server_admins").removeClass('hidden');
			$("#server_admin").removeAttr("required");
		}
	});
});

// ldap tree view
function requestOU(guid, callback) {
	// fetch('/groups?' + new URLSearchParams({ //absolute vs relative path. change to absolute if ever needed.
	fetch('groups?' + new URLSearchParams({
		get_ldap_groups: "",
		guid,
	}))
		.then(response => response.json())
		.then(callback)
		.catch(() => {
			callback(null);
		});
}
function registerClickHandler(li, link, icon, guid) {
	let ul = null;
	link.addEventListener("click", (event) => {
		event.preventDefault();
		if (ul == null) {
			ul = genUL(guid);
			li.appendChild(ul);
			icon.classList.remove("glyphicon-folder-close");
			icon.classList.add("glyphicon-folder-open");
		} else {
			icon.classList.remove("glyphicon-folder-open");
			icon.classList.add("glyphicon-folder-close");
			li.removeChild(ul);
			ul = null;
		}
	});
}
function addOU(li, ou) {
	let link = document.createElement("a");
	link.setAttribute("href", "#");
	let icon = document.createElement("i");
	icon.classList.add("glyphicon");
	icon.classList.add("glyphicon-folder-close");
	link.appendChild(icon);
	let text = document.createTextNode(" " + ou.name);
	link.appendChild(text);
	li.appendChild(link);
	registerClickHandler(li, link, icon, ou.guid);
}
function addGroup(li, group) {
	let input = document.createElement("input");
	input.setAttribute("type", "checkbox");
	input.setAttribute("name", "groups[]");
	input.setAttribute("value", group.guid);
	input.id = group.guid;
	li.appendChild(input);
	let text = document.createTextNode(" " + group.name);
	let label = document.createElement("label");
	label.appendChild(text);
	label.setAttribute("for", group.guid);
	li.appendChild(label);
}
function genUL(guid) {
	let li = document.createElement("li");
	li.textContent = "Loading ...";
	let ul = document.createElement("ul");
	ul.appendChild(li);
	requestOU(guid, (result) => {
		if (result == null) {
			li.textContent = "(Error while loading groups)";
			return;
		}
		ul.removeChild(li);
		result.forEach((row) => {
			let rowLi = document.createElement("li");
			if (row.type == "ou") {
				addOU(rowLi, row);
			} else if (row.type == "group") {
				addGroup(rowLi, row);
			}
			ul.appendChild(rowLi);
		});
		if (result.length == 0) {
			let emptyLi = document.createElement("li");
			emptyLi.textContent = "(empty)";
			ul.appendChild(emptyLi);
		}
	});
	return ul;
}
function createTreeview(elem) {
	elem.innerHTML = "";
	elem.appendChild(genUL(null));
}
$(function() {
	let trees = $('div.ldap-treeview');
	trees.each(function(idx) {
		createTreeview(trees[idx]);
	});
});

// Manage "select-all" checkbox on /servers
$(function() {
	let select_all = $('#cb_all_servers');
	if (select_all.length == 1) {
		select_all = select_all[0];
		let host_selects = $('[name=selected_servers\\[\\]]');
		select_all.addEventListener("input", () => {
			host_selects.each((i, sel) => {
				sel.checked = select_all.checked;
			});
		});
		function update_select_all_box() {
			let all_checked = true;
			host_selects.each((i, sel) => all_checked = all_checked && sel.checked);
			select_all.checked = all_checked;
		}
		host_selects.each((i, sel) => {
			sel.addEventListener("input", update_select_all_box);
		});
	}
});

// Troubleshoot access: the detailed report stays open or closed as the user left it, from one search to the next
$(function() {
	var details = document.getElementById('troubleshoot_details');
	if(!details) return;
	var storage_key = 'troubleshoot_details_open';
	try {
		if(localStorage.getItem(storage_key) === '1') details.open = true;
	} catch(e) {
		// Without storage the report simply starts closed
	}
	// Only opening or closing the report by its own heading is remembered. A link to one of its sections opens
	// it for the moment, without changing what the next search starts with.
	$(details).children('summary').on('click', function() {
		try {
			// The click comes before the state changes
			localStorage.setItem(storage_key, details.open ? '0' : '1');
		} catch(e) {}
	});
	$('a.troubleshoot-jump').on('click', function() {
		details.open = true;
	});
	if(window.location.hash.indexOf('#section_') === 0) {
		var section = document.getElementById(window.location.hash.substring(1));
		if(section) {
			details.open = true;
			section.scrollIntoView();
		}
	}
});

// Bulk action for servers: show the whole selection, and a field that only counts while its box is ticked
$(function() {
	$('button[data-bulk-show-all]').on('click', function() {
		$(this).closest('ul').addClass('bulk-all');
	});
	$('input[data-bulk-enables]').each(function() {
		var box = this;
		var field = document.getElementById($(box).data('bulk-enables'));
		function apply() {
			field.readOnly = !box.checked;
			field.placeholder = box.checked ? 'Empty: remove the jumphosts' : 'Leave unchanged';
		}
		$(box).on('change', apply);
		// Typing into the field is a quicker way to say "change it" than finding the box first
		$(field).on('focus', function() {
			if(!box.checked) { box.checked = true; apply(); }
		});
		apply();
	});
});
