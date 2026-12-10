/*
 * Dispatch screens: forms and the board's drag and drop. Every change goes through the same abilities the agents
 * use (/wp-json/wp-abilities/v1/abilities/dispatch/<tool>/run), so every workflow rule applies to people too; a
 * refusal comes back in plain words and is shown where the change was made.
 */
(function () {
	'use strict';
	var cfg = window.DISPATCH || {};
	// The words people see, translated like the theme's PHP (wp-i18n is loaded first).
	var __ = window.wp && wp.i18n ? wp.i18n.__ : function (s) { return s; };
	var sprintf = window.wp && wp.i18n ? wp.i18n.sprintf : function (s, a) { return s.replace('%d', a); };

	/** Calls one Dispatch tool. Resolves with its result; rejects with {code, message}. */
	function run(tool, input, readonly) {
		var url = cfg.root + 'wp-abilities/v1/abilities/dispatch/' + tool.replace(/_/g, '-') + '/run';
		var opts = { method: readonly ? 'GET' : 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } };
		if (readonly) {
			url += (url.indexOf('?') < 0 ? '?' : '&') + Object.keys(input).map(function (k) {
				return 'input[' + encodeURIComponent(k) + ']=' + encodeURIComponent(input[k]);
			}).join('&');
		} else {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify({ input: input });
		}
		return fetch(url, opts).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (body) {
				if (!r.ok) {
					throw { code: body.code || 'error', message: body.message || sprintf(/* translators: %d: the HTTP status */ __('The server answered %d.', 'dispatch-theme'), r.status) };
				}
				return body;
			});
		}, function () {
			throw { code: 'network', message: "Couldn't reach the server. Check the connection and try again." };
		});
	}

	/** Turns a form into a tool's input: empty fields are left out, data-list fields become lists. */
	function inputOf(form) {
		var input = JSON.parse(form.getAttribute('data-fixed') || '{}');
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled || el.type === 'submit') { return; }
			if (el.type === 'checkbox') { if (el.checked) { input[el.name] = true; } return; }
			var v = el.value.trim();
			if (v === '') { return; }
			if (el.hasAttribute('data-list')) { v = v.split(',').map(function (s) { return s.trim(); }).filter(Boolean); }
			if (el.hasAttribute('data-number')) { v = parseInt(v, 10); }
			input[el.name] = v;
		});
		return input;
	}

	function showError(where, message) {
		var box = where.querySelector('.error');
		if (box) { box.textContent = message; box.hidden = false; }
	}

	/** After a change: go where the form says ({key} and {slug} from the result), or reload. */
	function done(form, result) {
		var to = form && form.getAttribute('data-then');
		if (to) {
			location.href = to.replace('{key}', result.key || '').replace('{slug}', result.slug || '');
		} else {
			location.reload();
		}
	}

	// Forms: <form data-tool="comment" data-fixed='{"key":"APP-1"}'>.
	document.addEventListener('submit', function (e) {
		var form = e.target.closest('form[data-tool]');
		if (!form) { return; }
		e.preventDefault();
		var button = form.querySelector('[type=submit]');
		if (button) { button.disabled = true; }
		run(form.getAttribute('data-tool'), inputOf(form)).then(function (result) {
			done(form, result);
		}, function (err) {
			showError(form, err.message);
			if (button) { button.disabled = false; }
		});
	});

	// New project (DSP-85): suggest a key from the name, until the person types a key of their own. The server checks
	// the key either way; this only saves typing. "Sarah's garden" -> SG, "Garden" -> GARD.
	var np = document.querySelector('form.newproject');
	if (np) {
		var keyField = np.elements.key, ownKey = keyField.value !== '';
		keyField.addEventListener('input', function () { ownKey = keyField.value !== ''; });
		np.elements.name.addEventListener('input', function () {
			if (ownKey) { return; }
			var words = np.elements.name.value.normalize('NFD').replace(/[̀-ͯ'’]/g, '').toUpperCase()
				.split(/[^A-Z0-9]+/).filter(Boolean);
			var key = words.length > 1 ? words.slice(0, 4).map(function (w) { return w[0]; }).join('') : (words[0] || '').slice(0, 4);
			keyField.value = /^[A-Z][A-Z0-9]{1,9}$/.test(key) ? key : '';
		});
	}

	// A select that sends its form as soon as it changes, like the Ideas page's group (DSP-155); without scripts, its
	// form has a button. A choice button is disabled once pressed, so a double tap sends one choice.
	document.querySelectorAll('select[data-submit]').forEach(function (sel) {
		sel.addEventListener('change', function () { sel.form.submit(); });
	});
	document.querySelectorAll('form.choose').forEach(function (form) {
		form.addEventListener('submit', function () {
			// After the form is sent, so the pressed button's value still goes with it.
			setTimeout(function () {
				form.querySelectorAll('.choices .button').forEach(function (b) { b.disabled = true; });
			}, 0);
		});
	});

	// The list of every story under the board (DSP-195): a tab or a search fetches the section anew, "Load more" the
	// next page of rows into its place, without leaving the page; the address keeps the tab and search for the reload.
	var every = document.getElementById('every');
	if (every) {
		var part = function (href, which) {
			var u = new URL(href, location.href);
			u.searchParams.set('every_part', which);
			u.hash = '';
			return fetch(u, { credentials: 'same-origin' }).then(function (r) {
				if (!r.ok) { throw new Error(); }
				return r.text();
			});
		};
		var failed = function () {
			var box = every.querySelector('.box');
			if (box) { box.removeAttribute('aria-busy'); }
			alertBox(__("The stories didn't load. Try again.", 'dispatch-theme'));
		};
		var asked = 0;
		var load = function (href, keepFocus) {
			var mine = ++asked;
			every.querySelector('.box').setAttribute('aria-busy', 'true');
			part(href, 'section').then(function (html) {
				if (mine !== asked) { return; } // a newer tab or search is on its way
				var input = every.querySelector('.search');
				var caret = keepFocus && document.activeElement === input ? input.selectionStart : null;
				var page = document.createElement('template');
				page.innerHTML = html.trim();
				var fresh = page.content.querySelector('#every');
				every.replaceWith(fresh);
				every = fresh;
				bindEvery();
				history.replaceState(null, '', every.getAttribute('data-every'));
				if (null !== caret) {
					var again = every.querySelector('.search');
					again.focus();
					again.setSelectionRange(caret, caret);
				}
			}, failed);
		};
		var timer = null;
		var bindEvery = function () {
			var form = every.querySelector('form.filters');
			var url = function () {
				var u = new URL(form.action, location.href);
				new FormData(form).forEach(function (v, k) { if (v) { u.searchParams.set(k, v); } });
				return u.href;
			};
			form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); load(url(), true); });
			form.querySelector('.search').addEventListener('input', function () {
				clearTimeout(timer);
				timer = setTimeout(function () { load(url(), true); }, 300);
			});
		};
		bindEvery();
		document.addEventListener('click', function (e) {
			if (!every.contains(e.target)) { return; }
			var tab = e.target.closest('a.tab');
			if (tab) {
				e.preventDefault();
				load(tab.href, false);
				return;
			}
			var more = e.target.closest('[data-every-more] a');
			if (!more) { return; }
			e.preventDefault();
			if (more.getAttribute('aria-busy')) { return; }
			more.setAttribute('aria-busy', 'true');
			part(more.href, 'rows').then(function (html) {
				var page = document.createElement('template');
				page.innerHTML = html.trim();
				more.closest('[data-every-more]').replaceWith(page.content);
			}, function () {
				more.removeAttribute('aria-busy');
				alertBox(__("The next stories didn't load. Try again.", 'dispatch-theme'));
			});
		});
	}

	// Where each version stands (DSP-194): a row opens its lanes in place, fetched the first time; the rest show on ask.
	var versions = document.getElementById('versions');
	if (versions) {
		versions.addEventListener('click', function (ev) {
			var all = ev.target.closest('[data-epics-more] a');
			if (all) {
				ev.preventDefault();
				versions.querySelectorAll('[data-later]').forEach(function (el) { el.hidden = false; });
				all.closest('[data-epics-more]').remove();
				return;
			}
			var row = ev.target.closest('a.ep[data-epx]');
			if (!row || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.button) {
				return; // a new tab still opens the epic's own board
			}
			ev.preventDefault();
			var drawer = document.getElementById(row.getAttribute('aria-controls'));
			var open = drawer.hidden;
			drawer.hidden = !open;
			row.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (open && !drawer.innerHTML.trim()) {
				drawer.setAttribute('aria-busy', 'true');
				fetch(drawer.getAttribute('data-epx-load'), { credentials: 'same-origin' }).then(function (r) {
					if (!r.ok) { throw new Error(); }
					return r.text();
				}).then(function (html) {
					drawer.innerHTML = html;
					drawer.removeAttribute('aria-busy');
				}, function () {
					drawer.removeAttribute('aria-busy');
					drawer.hidden = true;
					row.setAttribute('aria-expanded', 'false');
					alertBox(__("This version's stories didn't load. Try again.", 'dispatch-theme'));
				});
			}
		});
	}

	// Moving an epic within its group under Where each version stands (DSP-226): drag it, Alt+arrow keys (Alt+Shift for
	// the top or bottom) or its buttons. Each movable row says its place in the whole queue (data-place); the epic takes
	// the place of the row it goes before, as a story does on an epic's board.
	if (versions) {
		var siblings = function (row) {
			return Array.prototype.slice.call(versions.querySelectorAll('a.ep[data-place][data-group="' + row.getAttribute('data-group') + '"]'));
		};
		var moveTo = function (row, index) {
			var others = siblings(row).filter(function (r) { return r !== row; });
			if (!others.length) { return; }
			index = Math.max(0, Math.min(others.length, index));
			var mine = +row.getAttribute('data-place');
			var at = index < others.length ? +others[index].getAttribute('data-place') : +others[others.length - 1].getAttribute('data-place') + 1;
			var place = at > mine ? at - 1 : at;
			if (place === mine) { return; }
			var key = row.getAttribute('data-key');
			run('reorder', { project: key.replace(/-\d+$/, ''), keys: [key], start_at: place }).then(function () {
				location.reload();
			}, function (err) { alertBox(err.message); });
		};
		var step = function (row, how) {
			var i = siblings(row).indexOf(row);
			moveTo(row, { top: 0, up: i - 1, down: i + 1, bottom: Infinity }[how]);
		};
		versions.addEventListener('click', function (e) {
			var button = e.target.closest('.emove button[data-move]');
			if (!button) { return; }
			e.preventDefault();
			step(button.closest('.eprow').querySelector('a.ep[data-place]'), button.getAttribute('data-move'));
		});
		versions.addEventListener('keydown', function (e) {
			var row = e.target.closest('a.ep[data-place]');
			if (!row || !e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) { return; }
			e.preventDefault();
			step(row, e.key === 'ArrowUp' ? (e.shiftKey ? 'top' : 'up') : (e.shiftKey ? 'bottom' : 'down'));
		});
		var draggedEpic = null;
		var clearMarks = function () {
			versions.querySelectorAll('.drop-before, .drop-after, .dragging').forEach(function (el) { el.classList.remove('drop-before', 'drop-after', 'dragging'); });
		};
		var target = function (e) {
			var row = e.target.closest('a.ep[data-place]');
			return row && draggedEpic && row !== draggedEpic && row.getAttribute('data-group') === draggedEpic.getAttribute('data-group') ? row : null;
		};
		versions.addEventListener('dragstart', function (e) {
			var row = e.target.closest && e.target.closest('a.ep[data-place]');
			if (!row) { return; }
			draggedEpic = row;
			row.closest('.eprow').classList.add('dragging');
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData('text/plain', row.getAttribute('data-key'));
		});
		versions.addEventListener('dragover', function (e) {
			var row = target(e);
			if (!row) { return; }
			e.preventDefault();
			var box = row.getBoundingClientRect();
			var before = e.clientY < box.top + box.height / 2;
			versions.querySelectorAll('.drop-before, .drop-after').forEach(function (el) { el.classList.remove('drop-before', 'drop-after'); });
			row.closest('.eprow').classList.add(before ? 'drop-before' : 'drop-after');
		});
		versions.addEventListener('drop', function (e) {
			var row = target(e);
			if (!row) { return; }
			e.preventDefault();
			var moving = draggedEpic;
			var box = row.getBoundingClientRect();
			var others = siblings(moving).filter(function (r) { return r !== moving; });
			var index = others.indexOf(row) + (e.clientY < box.top + box.height / 2 ? 0 : 1);
			draggedEpic = null;
			clearMarks();
			moveTo(moving, index);
		});
		versions.addEventListener('dragend', function () { draggedEpic = null; clearMarks(); });
	}

	// Needs you on the board (DSP-192): a tile opens its list in place (a second click closes it) and the address
	// keeps which, so a reload after answering a question comes back to it; Load more fetches the next rows into
	// its place. Without the script, each is a link to the board with that list open.
	var needs = document.getElementById('needs');
	if (needs) {
		needs.addEventListener('click', function (e) {
			var tile = e.target.closest('a.need[data-need]');
			if (tile) {
				e.preventDefault();
				var which = tile.getAttribute('data-need');
				var open = tile.getAttribute('aria-expanded') !== 'true';
				needs.querySelectorAll('a.need[data-need]').forEach(function (t) {
					var mine = t === tile && open;
					t.setAttribute('aria-expanded', mine ? 'true' : 'false');
					document.getElementById(t.getAttribute('aria-controls')).hidden = !mine;
				});
				// A list not read with the page is fetched the first time it opens.
				var load = open && document.getElementById(tile.getAttribute('aria-controls')).querySelector('[data-needs-load]:empty');
				if (load) {
					load.setAttribute('aria-busy', 'true');
					fetch(load.getAttribute('data-needs-load'), { credentials: 'same-origin' }).then(function (r) {
						if (!r.ok) { throw new Error(); }
						return r.text();
					}).then(function (html) {
						load.innerHTML = html;
						load.removeAttribute('aria-busy');
					}, function () {
						load.removeAttribute('aria-busy');
						alertBox(__("The stories didn't load. Try again.", 'dispatch-theme'));
					});
				}
				var u = new URL(location.href);
				if (open) { u.searchParams.set('need', which); } else { u.searchParams.delete('need'); }
				u.searchParams.delete('from');
				history.replaceState(null, '', u.pathname + u.search + '#needs');
				return;
			}
			var more = e.target.closest('[data-needs-more] a');
			if (!more) { return; }
			e.preventDefault();
			if (more.getAttribute('aria-busy')) { return; }
			more.setAttribute('aria-busy', 'true');
			var part = new URL(more.href, location.href);
			part.searchParams.set('needs_part', part.searchParams.get('need'));
			part.hash = '';
			fetch(part, { credentials: 'same-origin' }).then(function (r) {
				if (!r.ok) { throw new Error(); }
				return r.text();
			}).then(function (html) {
				var page = document.createElement('template');
				page.innerHTML = html.trim();
				more.closest('[data-needs-more]').replaceWith(page.content);
			}, function () {
				more.removeAttribute('aria-busy');
				alertBox(__("The next stories didn't load. Try again.", 'dispatch-theme'));
			});
		});
	}

	// The Ideas page's list (DSP-215): "Load more" fetches the next ideas into its place; without the script, the link
	// opens the page with every idea up to there.
	document.addEventListener('click', function (e) {
		var more = e.target.closest('[data-ideas-more] a');
		if (!more) { return; }
		e.preventDefault();
		if (more.getAttribute('aria-busy')) { return; }
		more.setAttribute('aria-busy', 'true');
		var u = new URL(more.href, location.href);
		u.searchParams.set('ideas_part', 'rows');
		fetch(u, { credentials: 'same-origin' }).then(function (r) {
			if (!r.ok) { throw new Error(); }
			return r.text();
		}).then(function (html) {
			var page = document.createElement('template');
			page.innerHTML = html.trim();
			more.closest('[data-ideas-more]').replaceWith(page.content);
		}, function () {
			more.removeAttribute('aria-busy');
			alertBox(__("The next ideas didn't load. Try again.", 'dispatch-theme'));
		});
	});

	// The board.
	var board = document.querySelector('.columns[data-project]');
	if (!board) { return; }
	var project = board.getAttribute('data-project');

	// On a phone: one column at a time, picked from the tabs (the choice survives the minute's reload).
	var tabs = document.querySelector('.statustabs');
	var phone = window.matchMedia('(max-width: 700px)');
	function show(status) {
		board.querySelectorAll('.column').forEach(function (c) { c.classList.toggle('on', c.getAttribute('data-status') === status); });
		tabs.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-status') === status ? 'true' : 'false'); });
		try { sessionStorage.setItem('dispatch-tab-' + project, status); } catch (e) {}
	}
	function layout() {
		board.classList.toggle('switch', phone.matches);
		if (!phone.matches) { return; }
		var saved = null;
		try { saved = sessionStorage.getItem('dispatch-tab-' + project); } catch (e) {}
		var busy = board.querySelector('.column.s-active .card') ? 'active' : 'ready';
		if (location.hash === '#inbox' && board.querySelector('.column.s-inbox')) { saved = 'inbox'; } // the board of epics' Inbox link
		show(saved && board.querySelector('.column.s-' + saved) ? saved : busy);
	}
	if (tabs) {
		tabs.addEventListener('click', function (e) {
			var b = e.target.closest('button[data-status]');
			if (b) { show(b.getAttribute('data-status')); }
		});
		layout();
		if (phone.addEventListener) { phone.addEventListener('change', layout); }
	}
	var fab = document.querySelector('.fab');
	if (fab) {
		fab.addEventListener('click', function (e) {
			var input = document.getElementById('qa-title');
			if (!input) { return; }
			e.preventDefault();
			input.scrollIntoView({ block: 'center' });
			input.focus();
		});
	}
	// A card is a link to its story, so the epic named on it can't be a link of its own: a click on it opens the epic.
	board.addEventListener('click', function (e) {
		var epic = e.target.closest('.epiclink');
		if (!epic) { return; }
		e.preventDefault();
		window.location.href = epic.getAttribute('data-href');
	});
	// Done and Won't do draw their newest cards; "Show 50 more" fetches the next page of cards and puts it in its place,
	// with the button for the page after it.
	board.addEventListener('click', function (e) {
		var more = e.target.closest('a[data-more]');
		if (!more) { return; }
		e.preventDefault();
		if (more.getAttribute('aria-busy')) { return; }
		more.setAttribute('aria-busy', 'true');
		fetch(more.href, { credentials: 'same-origin' }).then(function (r) {
			if (!r.ok) { throw new Error(); }
			return r.text();
		}).then(function (html) {
			var page = document.createElement('template');
			page.innerHTML = html;
			more.replaceWith(page.content);
		}, function () {
			more.removeAttribute('aria-busy');
			alertBox(__("The next cards didn't load. Try again.", 'dispatch-theme'));
		});
	});
	var dialog = document.getElementById('move-dialog');
	var dragged = null;

	board.addEventListener('dragstart', function (e) {
		var card = e.target.closest('.card');
		if (!card) { return; }
		dragged = card;
		card.classList.add('dragging');
		e.dataTransfer.effectAllowed = 'move';
		e.dataTransfer.setData('text/plain', card.getAttribute('data-key'));
	});
	board.addEventListener('dragend', function () {
		if (dragged) { dragged.classList.remove('dragging'); }
		Array.prototype.forEach.call(board.querySelectorAll('.over'), function (c) { c.classList.remove('over'); });
	});
	board.addEventListener('dragover', function (e) {
		var column = e.target.closest('.column');
		if (!column || !dragged) { return; }
		e.preventDefault();
		Array.prototype.forEach.call(board.querySelectorAll('.over'), function (c) { if (c !== column) { c.classList.remove('over'); } });
		column.classList.add('over');
	});
	board.addEventListener('drop', function (e) {
		var column = e.target.closest('.column');
		if (!column || !dragged) { return; }
		e.preventDefault();
		var card = dragged;
		dragged = null;
		var key = card.getAttribute('data-key');
		var from = card.getAttribute('data-status');
		var to = column.getAttribute('data-status');
		if (from === to) {
			if (to === 'ready') { reorder(column, card, e.clientY); }
			return;
		}
		decide(key, from, to);
	});

	/** Ready is the queue: dropping a card between two others gives it that place. */
	function reorder(column, card, y) {
		var cards = Array.prototype.filter.call(column.querySelectorAll('.card'), function (c) { return c !== card; });
		var place = cards.length + 1;
		for (var i = 0; i < cards.length; i++) {
			var box = cards[i].getBoundingClientRect();
			if (y < box.top + box.height / 2) { place = i + 1; break; }
		}
		// On an epic's board the column holds only some of the queue, so each card says its place in the whole queue
		// (data-place) and the card takes the place of the one it was dropped before (DSP-72).
		if (card.hasAttribute('data-place')) {
			if (!cards.length) { return; }
			var mine = +card.getAttribute('data-place');
			var before = cards[place - 1];
			var at = before ? +before.getAttribute('data-place') : +cards[cards.length - 1].getAttribute('data-place') + 1;
			place = at > mine ? at - 1 : at;
		}
		run('reorder', { project: project, keys: [card.getAttribute('data-key')], start_at: place }).then(function () {
			location.reload();
		}, function (err) { alertBox(err.message); });
	}

	/** Which call a drop means, and whether to ask for anything first. */
	function decide(key, from, to) {
		if (from === 'inbox' && to === 'ready') { return ask(key, from, to, 'triage'); }
		var working = from === 'active' || from === 'paused';
		if (to === 'active' && from !== 'review') { return attempt(key, from, to, 'check_out', {}); }
		if (working && to === 'review') { return ask(key, from, to, 'check_in', null, { how: 'done' }); }
		if (working && to === 'ready') { return ask(key, from, to, 'check_in', null, { how: 'hand_back' }); }
		var needsNote = to === 'blocked' || to === 'wontdo' || to === 'ready' || (from === 'review' && to === 'active');
		if (needsNote) { return ask(key, from, to, 'move'); }
		attempt(key, from, to, 'move', {});
	}

	function attempt(key, from, to, tool, extra) {
		var input = Object.assign({ key: key }, extra);
		if (tool === 'move') { input.to = to; }
		return run(tool, input).then(function () { location.reload(); }, function (err) {
			ask(key, from, to, tool, err.message, extra);
		});
	}

	var LABELS = { inbox: 'Inbox', ready: 'Ready', active: 'Active', paused: 'Paused', review: 'Review', blocked: 'Blocked', done: 'Done', wontdo: "Won't do" };

	/** The move dialog: a note (and the owner's override) for a move, or the estimate for triage. */
	function ask(key, from, to, tool, refusal, fixed) {
		var form = dialog.querySelector('form');
		form.reset();
		dialog.querySelector('.what').textContent = key + ': ' + LABELS[from] + ' → ' + LABELS[to];
		dialog.querySelector('.triage').hidden = tool !== 'triage';
		dialog.querySelector('.note').hidden = tool === 'triage';
		Array.prototype.forEach.call(dialog.querySelectorAll('.triage [name]'), function (el) { el.disabled = tool !== 'triage'; });
		dialog.querySelector('.note textarea').disabled = tool === 'triage';
		var override = dialog.querySelector('.override');
		override.hidden = !(refusal && cfg.isOwner);
		override.querySelector('input').disabled = override.hidden;
		var box = dialog.querySelector('.error');
		box.hidden = !refusal;
		box.textContent = refusal || '';
		if (tool === 'triage') {
			run('get_story', { key: key }, true).then(function (s) {
				form.elements.body.value = s.body || '';
				form.elements.type.value = s.type || 'story';
			}, function () {});
		}
		form.onsubmit = function (e) {
			e.preventDefault();
			var input = inputOf(form);
			delete input.to;
			if (tool === 'triage') {
				run('triage', Object.assign({ key: key }, input)).then(function () { location.reload(); }, function (err) { showError(dialog, err.message); });
				return;
			}
			if (tool === 'move') { input.to = to; }
			run(tool, Object.assign({ key: key }, fixed || {}, input)).then(function () { location.reload(); }, function (err) {
				showError(dialog, err.message);
				if (cfg.isOwner) { override.hidden = false; override.querySelector('input').disabled = false; }
			});
		};
		dialog.showModal();
	}

	function alertBox(message) {
		var bar = document.querySelector('.boardmsg');
		if (bar) { bar.textContent = message; bar.hidden = false; }
	}

	dialog.querySelector('.cancel').addEventListener('click', function () { dialog.close(); });

	/** The tab and search of the list of every story, kept across the minute's reload. */
	function everyKept() {
		var from = new URLSearchParams(location.search);
		var keep = new URLSearchParams();
		['view', 'every', 'q'].forEach(function (k) { if (from.get(k)) { keep.set(k, from.get(k)); } });
		var q = keep.toString();
		return q ? '?' + q : '';
	}

	// Keep the board current while it's on screen: reload every minute, unless someone is busy with it.
	setInterval(function () {
		var el = document.activeElement;
		var typing = el && /INPUT|SELECT|TEXTAREA/.test(el.tagName) && el.value;
		// Not while someone reads the list of every story below the board: the reload would take them back to the top.
		var reading = every && every.getBoundingClientRect().top < window.innerHeight / 2;
		if (!document.hidden && !typing && !reading && !dialog.open && !board.querySelector('.dragging')) { location.replace(location.pathname + everyKept()); }
	}, 60000);
})();
