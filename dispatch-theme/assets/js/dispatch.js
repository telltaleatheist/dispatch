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
	var sprintf = window.wp && wp.i18n ? wp.i18n.sprintf : function (s) {
		var args = Array.prototype.slice.call(arguments, 1), i = 0;
		return s.replace(/%(?:(\d+)\$)?[sd]/g, function (m, n) { return String(args[n ? n - 1 : i++]); });
	};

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

	/**
	 * Turns a form into a tool's input: empty fields are left out (data-blank ones go as "", to clear a value),
	 * data-list fields become lists, and a name like fields[Rarity] goes into an object (DSP-252).
	 */
	function inputOf(form) {
		var input = JSON.parse(form.getAttribute('data-fixed') || '{}');
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled || el.type === 'submit' || el.type === 'file') { return; }
			if (el.type === 'checkbox') { if (el.checked) { input[el.name] = true; } return; }
			var v = el.value.trim();
			if (v === '' && !el.hasAttribute('data-blank')) { return; }
			if (el.hasAttribute('data-list')) { v = v.split(',').map(function (s) { return s.trim(); }).filter(Boolean); }
			if (el.hasAttribute('data-number')) { v = parseInt(v, 10); }
			var m = el.name.match(/^([a-z_]+)\[(.+)\]$/);
			if (m) { input[m[1]] = input[m[1]] || {}; input[m[1]][m[2]] = v; return; }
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
			location.href = to.replace('{key}', result.key || '').replace('{slug}', result.slug || '').replace('{id}', result.id || '');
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
	// The Assets page (DSP-243): Waiting, Done or All; folders that fold and stay folded; and, for the owner, cards
	// dragged onto a folder, pressed and held on a phone (or moved with their button) to pick one, and ticked to move
	// or mark several at once.
	var assets = document.querySelector('.assets[data-project]');
	if (assets) {
		var project = assets.getAttribute('data-project');
		var store = function (name, value) {
			try {
				if (value === undefined) { return JSON.parse(localStorage.getItem('dispatch-assets-' + name + '-' + project) || 'null'); }
				localStorage.setItem('dispatch-assets-' + name + '-' + project, JSON.stringify(value));
			} catch (err) { /* private windows: forget it */ }
			return null;
		};
		var cards = function (where) { return Array.prototype.slice.call((where || assets).querySelectorAll('.asset')); };
		var picked = function () { return cards().filter(function (c) { var p = c.querySelector('.pick'); return p && p.checked; }); };
		// Whether a card is among those shown (Waiting, Done or All), folded away or not.
		var showing = function (card) { var show = assets.getAttribute('data-show'); return show === 'all' || (show === 'waiting') === card.classList.contains('dl-open'); };
		var pageError = function (message) { var box = assets.querySelector('.assetserror'); if (box) { box.textContent = message; box.hidden = false; } };

		// Counts and empty folders, after a move, a fold or a change of what's shown.
		var recount = function () {
			assets.querySelectorAll('.assetfolder').forEach(function (f) {
				var mine = cards(f), waiting = mine.filter(function (c) { return c.classList.contains('dl-open'); }).length;
				var count = f.querySelector('.fcount');
				count.textContent = sprintf(__('%1$s waiting · %2$s', 'dispatch-theme'), waiting, mine.length);
				f.classList.toggle('isempty', !mine.some(showing));
			});
		};
		var setShow = function (show) {
			assets.setAttribute('data-show', show);
			assets.querySelectorAll('.assetshow [data-show]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-show') === show ? 'true' : 'false'); });
			store('show', show);
			recount();
		};
		setShow(store('show') || assets.getAttribute('data-show'));
		assets.querySelectorAll('.assetshow [data-show]').forEach(function (b) {
			b.addEventListener('click', function () { setShow(b.getAttribute('data-show')); });
		});

		var folded = store('folded') || [];
		var fold = function (f, on) {
			f.classList.toggle('folded', on);
			f.querySelector('.fold').setAttribute('aria-expanded', on ? 'false' : 'true');
		};
		assets.querySelectorAll('.assetfolder').forEach(function (f) {
			if (folded.indexOf(f.getAttribute('data-folder')) >= 0) { fold(f, true); }
			f.querySelector('.fold').addEventListener('click', function () {
				fold(f, !f.classList.contains('folded'));
				store('folded', Array.prototype.map.call(assets.querySelectorAll('.assetfolder.folded'), function (x) { return x.getAttribute('data-folder'); }));
			});
		});

		// A card opens for its link, why and forms.
		var openCard = function (card, on) {
			var b = card.querySelector('.assetopen');
			card.querySelector('.assetbody').hidden = !on;
			b.setAttribute('aria-expanded', on ? 'true' : 'false');
			// An open card stops dragging, so its fields take text as usual.
			if (card.hasAttribute('draggable')) { card.setAttribute('draggable', on ? 'false' : 'true'); }
		};
		assets.addEventListener('click', function (e) {
			var b = e.target.closest('.assetopen');
			if (b) { var card = b.closest('.asset'); openCard(card, card.querySelector('.assetbody').hidden); }
		});
		// Come from a story's link (#q-12): its folder unfolds, it opens, and it shows whatever its status.
		var target = location.hash && document.getElementById(location.hash.slice(1));
		if (target && target.classList.contains('asset')) {
			fold(target.closest('.assetfolder'), false);
			if (!target.classList.contains('dl-open')) { setShow('all'); }
			openCard(target, true);
			target.scrollIntoView({ block: 'center' });
		}
		recount();

		if (assets.hasAttribute('data-owner')) {
			var bar = assets.querySelector('.assetbar');
			var sheet = assets.querySelector('.movesheet');
			var moving = [];
			var ids = function (list) { return list.map(function (c) { return parseInt(c.getAttribute('data-id'), 10); }); };
			var syncBar = function () {
				var p = picked();
				bar.hidden = p.length === 0;
				bar.querySelector('.picked').textContent = p.length === 1 ? __('1 selected', 'dispatch-theme') : sprintf(__('%d selected', 'dispatch-theme'), p.length);
				bar.querySelectorAll('form[data-tool=answer_assets]').forEach(function (form) {
					var fixed = JSON.parse(form.getAttribute('data-fixed'));
					fixed.ids = ids(p);
					form.setAttribute('data-fixed', JSON.stringify(fixed));
				});
				cards().forEach(function (c) { c.classList.toggle('picked', c.querySelector('.pick').checked); });
			};
			assets.addEventListener('change', function (e) { if (e.target.classList.contains('pick')) { syncBar(); } });
			assets.querySelectorAll('.fpick').forEach(function (b) {
				b.addEventListener('click', function () {
					var mine = cards(b.closest('.assetfolder')).filter(showing);
					var all = mine.length && mine.every(function (c) { return c.querySelector('.pick').checked; });
					mine.forEach(function (c) { c.querySelector('.pick').checked = !all; });
					syncBar();
				});
			});
			bar.querySelector('.barclear').addEventListener('click', function () {
				cards().forEach(function (c) { c.querySelector('.pick').checked = false; });
				syncBar();
			});

			// Puts the cards in the folder, where the page's order puts them, once the server has moved them.
			var move = function (list, folder) {
				if (!list.length) { return Promise.resolve(); }
				var to = assets.querySelector('.assetfolder[data-folder="' + folder + '"]');
				return run('move_assets', { project: project, ids: ids(list), folder: folder }).then(function () {
					var into = to.querySelector('.assetlist');
					list.forEach(function (card) {
						var place = parseInt(card.getAttribute('data-place'), 10);
						var after = cards(into).filter(function (c) { return parseInt(c.getAttribute('data-place'), 10) > place; })[0];
						into.insertBefore(card, after || null);
						card.querySelector('.pick').checked = false;
					});
					syncBar();
					recount();
				}, function (err) { pageError(err.message); });
			};

			// Desktop: drag a card (with the others ticked, if it is ticked) onto a folder, folded or not.
			var dragging = [];
			assets.addEventListener('dragstart', function (e) {
				var card = e.target.closest && e.target.closest('.asset');
				if (!card) { return; }
				dragging = card.querySelector('.pick').checked ? picked() : [card];
				dragging.forEach(function (c) { c.classList.add('dragging'); });
				e.dataTransfer.effectAllowed = 'move';
				e.dataTransfer.setData('text/plain', ids(dragging).join(','));
			});
			assets.addEventListener('dragend', function () {
				dragging.forEach(function (c) { c.classList.remove('dragging'); });
				assets.querySelectorAll('.assetfolder.over').forEach(function (f) { f.classList.remove('over'); });
			});
			assets.addEventListener('dragover', function (e) {
				var f = dragging.length && e.target.closest('.assetfolder');
				if (!f) { return; }
				e.preventDefault();
				assets.querySelectorAll('.assetfolder.over').forEach(function (x) { if (x !== f) { x.classList.remove('over'); } });
				f.classList.add('over');
			});
			assets.addEventListener('drop', function (e) {
				var f = dragging.length && e.target.closest('.assetfolder');
				if (!f) { return; }
				e.preventDefault();
				f.classList.remove('over');
				var folder = parseInt(f.getAttribute('data-folder'), 10);
				move(dragging.filter(function (c) { return c.closest('.assetfolder') !== f; }), folder);
				dragging = [];
			});

			// The move sheet: from a card's button, a press and hold on a phone, or the bar's Move to.
			var openSheet = function (list) {
				moving = list;
				sheet.querySelector('.movetitle').textContent = list.length === 1
					? sprintf(__('Move Q%d to', 'dispatch-theme'), list[0].getAttribute('data-id'))
					: sprintf(__('Move %d assets to', 'dispatch-theme'), list.length);
				sheet.querySelector('.error').hidden = true;
				var here = list.length && list.every(function (c) { return c.closest('.assetfolder') === list[0].closest('.assetfolder'); }) ? list[0].closest('.assetfolder').getAttribute('data-folder') : null;
				sheet.querySelectorAll('[data-to]').forEach(function (b) { b.disabled = b.getAttribute('data-to') === here; });
				sheet.showModal();
			};
			sheet.querySelector('.moveclose').addEventListener('click', function () { sheet.close(); });
			sheet.addEventListener('click', function (e) {
				var b = e.target.closest('[data-to]');
				if (b) { move(moving, parseInt(b.getAttribute('data-to'), 10)).then(function () { sheet.close(); }); }
				else if (e.target === sheet) { sheet.close(); }
			});
			sheet.querySelector('.movenew').addEventListener('submit', function (e) {
				e.preventDefault();
				var name = e.target.elements.name.value.trim();
				if (!name) { return; }
				// A new folder needs its own section, so the page comes back with the cards in it.
				run('asset_folder', { project: project, name: name }).then(function (made) {
					return run('move_assets', { project: project, ids: ids(moving), folder: made.folder.id });
				}).then(function () { location.reload(); }, function (err) { showError(sheet, err.message); });
			});
			bar.querySelector('.barmove').addEventListener('click', function () { openSheet(picked()); });
			assets.addEventListener('click', function (e) {
				var b = e.target.closest('.amove');
				if (!b) { return; }
				var card = b.closest('.asset');
				openSheet(card.querySelector('.pick').checked ? picked() : [card]);
			});

			// Press and hold (half a second, without moving) picks a folder for the card, and the others ticked with it.
			var hold = null, held = false, startX = 0, startY = 0;
			var cancel = function () { clearTimeout(hold); hold = null; };
			assets.addEventListener('touchstart', function (e) {
				var card = e.target.closest('.asset');
				held = false;
				if (!card || e.target.closest('a, button, input, select, textarea, summary, form') || e.touches.length > 1) { return; }
				startX = e.touches[0].clientX; startY = e.touches[0].clientY;
				hold = setTimeout(function () {
					hold = null; held = true;
					if (navigator.vibrate) { navigator.vibrate(15); }
					openSheet(card.querySelector('.pick').checked ? picked() : [card]);
				}, 500);
			}, { passive: true });
			assets.addEventListener('touchmove', function (e) {
				if (hold && (Math.abs(e.touches[0].clientX - startX) > 10 || Math.abs(e.touches[0].clientY - startY) > 10)) { cancel(); }
			}, { passive: true });
			assets.addEventListener('touchend', function (e) { cancel(); if (held) { e.preventDefault(); held = false; } });
			assets.addEventListener('touchcancel', cancel);
			assets.addEventListener('contextmenu', function (e) { if (held || hold) { e.preventDefault(); } });
		}
	}

	// Records (DSP-252): the table sorts by a column, filters by words, status and any field, and shows the columns
	// chosen, all in the browser and remembered per project; the owner's settings form (DSP-253).
	var recs = document.querySelector('.records[data-project]');
	if (recs) {
		var rproject = recs.getAttribute('data-project');
		var rstore = function (name, value) {
			try {
				if (value === undefined) { return JSON.parse(localStorage.getItem('dispatch-records-' + name + '-' + rproject) || 'null'); }
				localStorage.setItem('dispatch-records-' + name + '-' + rproject, JSON.stringify(value));
			} catch (err) { /* private windows: forget it */ }
			return null;
		};
		var rdata = JSON.parse(recs.querySelector('.recorddata').textContent);
		var rfields = {};
		rdata.fields.forEach(function (f) { rfields[f.slug] = f; });
		var rby = {};
		rdata.records.forEach(function (r) { rby[r.id] = r; });
		var tbody = recs.querySelector('.recordtable tbody');
		var rows = tbody ? Array.prototype.slice.call(tbody.querySelectorAll('tr')) : [];
		var rstate = Object.assign({ q: '', status: '', sort: 'number', desc: false, filters: {}, cols: null }, rstore('state') || {});

		var numOf = function (r, slug) {
			var f = rfields[slug], v = (r.fields || {})[slug];
			if (v === undefined || v === null || v === '') { return null; }
			if (f.type === 'number') { return parseFloat(v); }
			if (f.type === 'choice') { return f.choices.indexOf(v); }
			if (f.type === 'yesno') { return v === 'Yes' ? 1 : 0; }
			if (f.type === 'date') { return parseInt(String(v).replace(/-/g, '').padEnd(8, '0'), 10); }
			return null;
		};
		var keyOf = function (row, r) {
			if (rstate.sort === 'number') { return parseInt(r.id.slice(1), 10); }
			if (rstate.sort === 'title') { return r.title.toLowerCase(); }
			if (rstate.sort === 'status') { return rdata.statuses.indexOf(r.status); }
			if (rstate.sort === 'files') { return parseInt(row.getAttribute('data-files'), 10) || null; }
			var f = rfields[rstate.sort];
			if (!f) { return null; }
			var n = numOf(r, f.slug);
			if (n !== null) { return n; }
			var v = (r.fields || {})[f.slug];
			return v === undefined || v === '' ? null : String(v).toLowerCase();
		};
		var passes = function (r) {
			if (rstate.status && r.status !== rstate.status) { return false; }
			if (rstate.q) {
				var hay = (r.id + ' ' + r.title + ' ' + Object.keys(r.fields || {}).map(function (k) { return r.fields[k]; }).join(' ')).toLowerCase();
				if (rstate.q.toLowerCase().split(/\s+/).some(function (w) { return w && hay.indexOf(w) < 0; })) { return false; }
			}
			return Object.keys(rstate.filters).every(function (slug) {
				var want = rstate.filters[slug], f = rfields[slug];
				if (!f || !want) { return true; }
				var v = (r.fields || {})[slug], empty = v === undefined || v === null || v === '';
				if (want.op === 'empty') { return empty; }
				if (want.op === 'set') { return !empty; }
				if (f.type === 'choice') {
					if (empty) { return false; }
					var at = f.choices.indexOf(v);
					return want.op === '=' ? at === want.at : at >= want.at;
				}
				if (f.type === 'yesno') { return v === want.value; }
				if (f.type === 'number' || f.type === 'date') {
					if (empty) { return false; }
					var n = numOf(r, slug);
					var bound = function (s) { return f.type === 'number' ? parseFloat(String(s).replace(/[,$£€\s]/g, '')) : parseInt(String(s).replace(/-/g, '').padEnd(8, '0'), 10); };
					if (want.min !== '' && want.min !== undefined && n < bound(want.min)) { return false; }
					if (want.max !== '' && want.max !== undefined) {
						var hi = f.type === 'date' ? parseInt(String(want.max).replace(/-/g, '').padEnd(8, '9'), 10) : bound(want.max);
						if (n > hi) { return false; }
					}
					return true;
				}
				return !empty && String(v).toLowerCase().indexOf(String(want.value).toLowerCase()) >= 0;
			});
		};
		var draw = function () {
			var shown = 0;
			var sorted = rows.slice().sort(function (a, b) {
				var ra = rby[a.getAttribute('data-id')], rb = rby[b.getAttribute('data-id')];
				var ka = keyOf(a, ra), kb = keyOf(b, rb);
				if (ka === null && kb === null) { return parseInt(ra.id.slice(1), 10) - parseInt(rb.id.slice(1), 10); }
				if (ka === null) { return 1; }
				if (kb === null) { return -1; }
				var c = ka < kb ? -1 : (ka > kb ? 1 : 0);
				return (rstate.desc ? -c : c) || parseInt(ra.id.slice(1), 10) - parseInt(rb.id.slice(1), 10);
			});
			sorted.forEach(function (row) {
				var ok = passes(rby[row.getAttribute('data-id')]);
				row.hidden = !ok;
				if (ok) { shown++; }
				tbody.appendChild(row);
			});
			var count = recs.querySelector('.shown');
			var total = count.getAttribute('data-total');
			count.textContent = shown === +total ? total : sprintf(/* translators: 1: how many are shown, 2: how many there are */ __('%1$s of %2$s', 'dispatch-theme'), shown, total);
			var none = recs.querySelector('.nomatch');
			if (none) { none.hidden = shown > 0 || !rows.length; }
			recs.querySelectorAll('.recordtable th[data-sort]').forEach(function (th) {
				var on = th.getAttribute('data-sort') === rstate.sort;
				th.setAttribute('aria-sort', on ? (rstate.desc ? 'descending' : 'ascending') : 'none');
			});
			recs.querySelectorAll('.statuschips .chip').forEach(function (c) { c.classList.toggle('on', c.getAttribute('data-status') === rstate.status); });
			var n = Object.keys(rstate.filters).filter(function (k) { return rstate.filters[k]; }).length;
			var nf = recs.querySelector('.nfilters');
			if (nf) { nf.textContent = n ? '(' + n + ')' : ''; }
			if (rstate.cols) {
				recs.querySelectorAll('[data-col]').forEach(function (el) { el.hidden = rstate.cols.indexOf(el.getAttribute('data-col')) < 0; });
				recs.querySelectorAll('.recordcolumns input').forEach(function (box) { box.checked = rstate.cols.indexOf(box.value) >= 0; });
			}
			rstore('state', rstate);
		};
		recs.querySelectorAll('.recordtable th[data-sort] button').forEach(function (b) {
			b.addEventListener('click', function () {
				var by = b.parentNode.getAttribute('data-sort');
				rstate.desc = rstate.sort === by ? !rstate.desc : false;
				rstate.sort = by;
				draw();
			});
		});
		var search = recs.querySelector('.recordsearch');
		search.value = rstate.q;
		search.addEventListener('input', function () { rstate.q = search.value.trim(); draw(); });
		recs.querySelectorAll('.statuschips .chip').forEach(function (c) {
			c.addEventListener('click', function () { rstate.status = c.getAttribute('data-status'); draw(); });
		});
		recs.querySelectorAll('.recordfilters label[data-field]').forEach(function (label) {
			var slug = label.getAttribute('data-field'), type = label.getAttribute('data-type');
			var inputs = label.querySelectorAll('.ff');
			var have = rstate.filters[slug];
			var read = function () {
				if (type === 'number' || type === 'date') {
					var min = inputs[0].value.trim(), max = inputs[1].value.trim();
					return min || max ? { min: min, max: max } : null;
				}
				var v = inputs[0].value;
				if (!v) { return null; }
				if (v === 'empty' || v === 'set') { return { op: v }; }
				if (type === 'choice') { return { op: v[0] === '>' ? '>=' : '=', at: parseInt(v.slice(1), 10) }; }
				if (type === 'yesno') { return { op: '=', value: v.slice(1) }; }
				return { op: '~', value: v.trim() };
			};
			if (have) { // put back what was remembered
				if (type === 'number' || type === 'date') { inputs[0].value = have.min || ''; inputs[1].value = have.max || ''; }
				else if (have.op === 'empty' || have.op === 'set') { inputs[0].value = have.op; }
				else if (type === 'choice') { inputs[0].value = (have.op === '>=' ? '>' : '=') + have.at; }
				else if (type === 'yesno') { inputs[0].value = '=' + have.value; }
				else { inputs[0].value = have.value; }
			}
			Array.prototype.forEach.call(inputs, function (el) {
				el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', function () { rstate.filters[slug] = read(); draw(); });
			});
		});
		var clear = recs.querySelector('.clearfilters');
		if (clear) {
			clear.addEventListener('click', function () {
				rstate.filters = {};
				recs.querySelectorAll('.recordfilters .ff').forEach(function (el) { el.value = ''; });
				draw();
			});
		}
		recs.querySelectorAll('.recordcolumns input').forEach(function (box) {
			box.addEventListener('change', function () {
				rstate.cols = Array.prototype.map.call(recs.querySelectorAll('.recordcolumns input:checked'), function (b) { return b.value; });
				draw();
			});
		});
		if (rows.length) { draw(); }

		// The owner's settings: the type, statuses, tracking and fields, sent as update_project's records.
		var sform = recs.querySelector('.settingsform');
		if (sform) {
			sform.addEventListener('submit', function (e) {
				e.preventDefault();
				var fields = [];
				sform.querySelectorAll('.fieldtable tbody tr').forEach(function (tr) {
					var was = tr.getAttribute('data-was'), label = tr.querySelector('.flabel').value.trim();
					var gone = tr.querySelector('.fremove'), type = tr.querySelector('.ftype').value;
					var choices = tr.querySelector('.fchoices').value.trim();
					if (was && gone && gone.checked) { fields.push({ label: was, remove: true }); return; }
					if (!was && !label) { return; }
					var f = { label: was || label, type: type };
					if (was && label && label !== was) { f.rename = label; }
					if (type === 'choice') { f.choices = choices; }
					fields.push(f);
				});
				var records = {
					type: sform.elements.type.value.trim() || 'Record',
					statuses: sform.elements.statuses.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean),
					tracking: sform.elements.tracking.checked,
					fields: fields
				};
				var button = sform.querySelector('[type=submit]');
				button.disabled = true;
				run('update_project', { project: sform.getAttribute('data-project'), records: records }).then(function () { location.reload(); }, function (err) {
					showError(sform, err.message);
					button.disabled = false;
				});
			});
		}
	}

	// A record's page (DSP-252): its status saved as it is picked, photos and files sent one at a time with progress,
	// and the photos opened full size, one after another (arrows, a swipe on a phone).
	var rec = document.querySelector('.record[data-record]');
	if (rec) {
		var recIn = { project: rec.getAttribute('data-project'), id: rec.getAttribute('data-record') };
		var pick = rec.querySelector('select[data-autosave=status]');
		if (pick) {
			pick.addEventListener('change', function () {
				pick.disabled = true;
				run('record', Object.assign({ status: pick.value }, recIn)).then(function () { pick.disabled = false; }, function (err) {
					var box = rec.querySelector('.statuserror');
					box.textContent = err.message;
					box.hidden = false;
					pick.disabled = false;
				});
			});
		}
		var up = rec.querySelector('.uploader');
		if (up) {
			up.querySelectorAll('input[type=file]').forEach(function (input) {
				input.addEventListener('change', function () {
					var files = Array.prototype.slice.call(input.files);
					if (!files.length) { return; }
					var said = up.querySelector('.progress'), err = up.querySelector('.error');
					err.hidden = true;
					up.querySelectorAll('input[type=file]').forEach(function (i) { i.disabled = true; });
					var i = 0;
					var next = function () {
						if (i >= files.length) { location.reload(); return; }
						said.textContent = sprintf(/* translators: 1: which file is being sent, 2: how many in all */ __('Sending %1$s of %2$s…', 'dispatch-theme'), i + 1, files.length);
						var body = new FormData();
						body.append('project', recIn.project);
						body.append('record', recIn.id);
						body.append('file', files[i]);
						fetch(up.getAttribute('data-rest'), { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce }, body: body }).then(function (r) {
							return r.json().catch(function () { return {}; }).then(function (b) {
								if (!r.ok) { throw { message: b.message || sprintf(__('The server answered %d.', 'dispatch-theme'), r.status) }; }
								i++;
								next();
							});
						}).catch(function (e) {
							err.textContent = files[i].name + ': ' + (e.message || __("Couldn't reach the server. Check the connection and try again.", 'dispatch-theme')) + (i ? ' ' + sprintf(/* translators: %d: how many files were kept before the one that failed */ __('%d sent before it are kept.', 'dispatch-theme'), i) : '');
							err.hidden = false;
							said.textContent = '';
							up.querySelectorAll('input[type=file]').forEach(function (x) { x.disabled = false; });
							if (i) { setTimeout(function () { location.reload(); }, 4000); }
						});
					};
					next();
				});
			});
		}
		var lb = document.querySelector('dialog.lightbox');
		var shots = Array.prototype.slice.call(rec.querySelectorAll('.thumbs a[data-full]'));
		if (lb && lb.showModal && shots.length) {
			var at = 0;
			var show = function (n) {
				at = (n + shots.length) % shots.length;
				lb.querySelector('img').src = shots[at].getAttribute('data-full');
				lb.querySelector('.lbname').textContent = shots[at].getAttribute('title') + ' · ' + (at + 1) + ' / ' + shots.length;
			};
			shots.forEach(function (a, n) {
				a.addEventListener('click', function (e) { e.preventDefault(); show(n); lb.showModal(); });
			});
			lb.querySelector('.lbprev').addEventListener('click', function () { show(at - 1); });
			lb.querySelector('.lbnext').addEventListener('click', function () { show(at + 1); });
			lb.querySelector('.lbclose').addEventListener('click', function () { lb.close(); });
			lb.addEventListener('click', function (e) { if (e.target === lb) { lb.close(); } });
			document.addEventListener('keydown', function (e) {
				if (!lb.open) { return; }
				if (e.key === 'ArrowLeft') { show(at - 1); }
				if (e.key === 'ArrowRight') { show(at + 1); }
			});
			var x0 = null;
			lb.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
			lb.addEventListener('touchend', function (e) {
				if (x0 === null) { return; }
				var dx = e.changedTouches[0].clientX - x0;
				if (Math.abs(dx) > 40) { show(at + (dx < 0 ? 1 : -1)); }
				x0 = null;
			});
		}
	}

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
