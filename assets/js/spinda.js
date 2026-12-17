(function ($) {
	'use strict';

	var $app, type = '', desc = null, upload = null, busy = false;

	function el(tag, attrs, children) {
		var $e = $('<' + tag + '>');
		$.each(attrs || {}, function (k, v) {
			if (k === 'text') { $e.text(v); } else if (k === 'value') { $e.val(v); } else if (v !== false) { $e.attr(k, v === true ? k : v); }
		});
		$.each([].concat(children || []), function (i, c) { if (c) { $e.append(typeof c === 'string' ? document.createTextNode(c) : c); } });
		return $e;
	}
	function card(title, body) { return el('section', { 'class': 'spinda-card' }, [el('h2', { text: title })].concat(body)); }
	function check(label, attrs, checked) {
		var input = el('input', $.extend({ type: 'checkbox' }, attrs));
		input.prop('checked', !!checked);
		return el('label', { 'class': 'spinda-check' }, [input, el('span', { text: label })]);
	}
	function select(id, options, selected) {
		var $s = el('select', { id: id });
		$.each(options, function (v, label) { $s.append(el('option', { value: v, text: label })); });
		if (selected && options[selected] !== undefined) { $s.val(selected); }
		return $s;
	}
	function row(label, control) { return el('div', { 'class': 'spinda-row' }, [el('strong', { text: label }), control]); }
	function notice(message, kind) {
		$('.spinda-msg').remove();
		$app.prepend(el('div', { 'class': 'notice spinda-msg notice-' + (kind || 'error') }, el('p', { text: message })));
		window.scrollTo(0, 0);
	}

	function api(action, data, file) {
		var form = new FormData();
		form.append('action', 'spinda_' + action);
		form.append('nonce', Spinda.nonce);
		form.append('data', JSON.stringify(data));
		if (file) { form.append('file', file); }
		return $.ajax({ url: Spinda.ajax, method: 'POST', data: form, processData: false, contentType: false }).then(
			function (r) { return r.success ? r.data : $.Deferred().reject(r.data.message); },
			function (xhr) { return $.Deferred().reject('Server error (' + xhr.status + '). Check the PHP error log.'); }
		);
	}

	/**
	 * Searchable multi select. opts.fetch(q) returns a promise of [{value,label,sub}],
	 * opts.extra(item) may return extra controls shown on the selected row.
	 */
	function picker(opts) {
		var chosen = {}, order = [], shown = [], timer;
		var $search = el('input', { type: 'search', 'class': 'spinda-picker-search', placeholder: opts.placeholder || 'Search…', autocomplete: 'off' });
		var $drop = el('div', { 'class': 'spinda-drop' }).hide();
		var $rows = el('div', { 'class': 'spinda-picked' });
		var $bulk = el('span', { 'class': 'spinda-bulk' });
		var $box = el('div', { 'class': 'spinda-picker' }, [el('div', { 'class': 'spinda-picker-bar' }, [$search, $bulk]), $drop, $rows]);

		function draw() {
			$rows.empty();
			$.each(order, function (i, v) {
				var it = chosen[v];
				var $r = el('div', { 'class': 'spinda-pick', 'data-value': v }, [
					el('span', { 'class': 'spinda-pick-label', text: it.label }),
					it.sub ? el('code', { text: it.sub }) : null,
					opts.extra ? opts.extra(it) : null,
					el('button', { type: 'button', 'class': 'button-link spinda-remove', 'aria-label': 'Remove', text: '×' }).on('click', function () { toggle(it); })
				]);
				$rows.append($r);
			});
			if (!order.length) { $rows.append(el('p', { 'class': 'description', text: opts.empty || 'Nothing selected yet.' })); }
			$drop.find('[data-value]').each(function () {
				$(this).toggleClass('is-on', !!chosen[$(this).attr('data-value')]);
			});
		}
		function toggle(it) {
			var v = String(it.value);
			if (chosen[v]) { delete chosen[v]; order.splice(order.indexOf(v), 1); } else { chosen[v] = it; order.push(v); }
			draw();
		}
		function load() {
			var q = $.trim($search.val());
			$drop.empty().append(el('p', { 'class': 'description', text: 'Searching…' })).show();
			$.when(opts.fetch(q)).then(function (items) {
				shown = items;
				$drop.empty();
				if (!items.length) { $drop.append(el('p', { 'class': 'description', text: 'No results.' })); }
				$.each(items, function (i, it) {
					$drop.append(el('div', { 'class': 'spinda-opt', 'data-value': String(it.value), tabindex: 0 }, [
						el('span', { text: it.label }), it.sub ? el('code', { text: it.sub }) : null
					]).on('click keydown', function (e) { if (e.type === 'click' || e.which === 13) { toggle(it); } }));
				});
				draw();
			}, function (m) { $drop.empty().append(el('p', { 'class': 'spinda-error', text: String(m) })); });
		}
		$search.on('focus', load).on('input', function () { clearTimeout(timer); timer = setTimeout(load, opts.local ? 0 : 300); });
		$(document).on('click', function (e) { if (!$(e.target).closest($box).length) { $drop.hide(); } });
		if (opts.bulk) {
			$bulk.append(
				el('button', { type: 'button', 'class': 'button', text: 'Add all listed' }).on('click', function () {
					$.when(opts.fetch($.trim($search.val()))).then(function (items) {
						$.each(items, function (i, it) { if (!chosen[String(it.value)]) { toggle(it); } });
					});
				}),
				el('button', { type: 'button', 'class': 'button', text: 'Clear' }).on('click', function () { chosen = {}; order = []; draw(); })
			);
		}
		draw();
		return { el: $box, values: function () { return order.slice(); }, items: function () { return $.map(order, function (v) { return chosen[v]; }); } };
	}

	function typeCards() {
		var $grid = el('div', { 'class': 'spinda-types' });
		var hints = { meta: 'Only the meta fields of existing posts', order: 'With items, refunds, notes and order meta' };
		$.each(Spinda.types, function (id, t) {
			var $b = el('button', { type: 'button', 'class': 'spinda-type', 'data-type': id, disabled: !t.available }, [
				el('b', { text: t.label }), el('small', { text: t.available ? (hints[id] || '') : 'WooCommerce is not active' })
			]);
			$b.on('click', function () {
				if (busy) { return; }
				type = id;
				$('.spinda-type').removeClass('is-active');
				$b.addClass('is-active');
				$('.spinda-msg').remove();
				$('#spinda-step').empty();
				if (Spinda.mode === 'export') { exportSource(); } else { importUpload(); }
			});
			$grid.append($b);
		});
		return card('1. What do you want to ' + Spinda.mode + '?', $grid);
	}

	/* ---------- Export ---------- */

	function exportSource() {
		var t = Spinda.types[type];
		var $source = select('spinda-source', $.extend({ '': '— Select —' }, t.subtypes));
		var $panel = el('div');
		$('#spinda-step').append(card('2. Source', row(type === 'user' ? 'Role' : (type === 'term' ? 'Taxonomy' : 'Export from'), $source)), $panel);
		$source.on('change', function () {
			var subtype = $source.val();
			$panel.empty();
			if (!subtype) { return; }
			$panel.append(el('p', { text: 'Reading fields…' }));
			api('describe', { type: type, subtype: subtype }).then(function (d) {
				if ($source.val() !== subtype) { return; }
				desc = d;
				$panel.empty();
				exportPanel($panel, subtype);
			}, notice);
		});
		if (Object.keys(t.subtypes).length === 1) { $source.val(Object.keys(t.subtypes)[0]).trigger('change'); }
	}

	function toolbar($box) {
		var $search = el('input', { type: 'search', placeholder: 'Search fields…' });
		$search.on('input', function () {
			var q = $search.val().toLowerCase();
			$box.find('[data-search]').each(function () { $(this).toggle($(this).attr('data-search').indexOf(q) > -1); });
		});
		function set(on) { return function () { $box.find('[data-search]:visible input[type=checkbox]').prop('checked', on); }; }
		return el('div', { 'class': 'spinda-toolbar' }, [
			$search,
			el('button', { type: 'button', 'class': 'button', text: 'Select all' }).on('click', set(true)),
			el('button', { type: 'button', 'class': 'button', text: 'Select none' }).on('click', set(false))
		]);
	}

	var noun = { post: 'items', product: 'products', user: 'users', meta: 'items', order: 'orders' };

	/** "All" or "Specific" with a searchable list. */
	function scopeCard(subtype) {
		var what = noun[type];
		var pick = picker({
			placeholder: 'Type to search ' + what + '…', empty: 'Search and click ' + what + ' to add them.',
			fetch: function (q) { return api('search', { type: type, subtype: subtype, q: q }); }
		});
		var $pick = pick.el.hide();
		var $all = el('input', { type: 'radio', name: 'sp-scope', value: 'all', checked: true });
		var $one = el('input', { type: 'radio', name: 'sp-scope', value: 'specific' });
		var $wrap = card('Which ' + what + '?', [
			el('div', { 'class': 'spinda-inline' }, [
				el('label', { 'class': 'spinda-check' }, [$all, el('span', { text: 'All (' + desc.total + ')' })]),
				el('label', { 'class': 'spinda-check' }, [$one, el('span', { text: 'Specific ' + what })])
			]),
			$pick
		]);
		$wrap.on('change', 'input[name=sp-scope]', function () {
			var specific = $one.prop('checked');
			$pick.toggle(specific);
			$('.sp-filters').toggle(!specific);
		});
		return { el: $wrap, get: function () { return $one.prop('checked') ? { scope: 'specific', ids: pick.values() } : { scope: 'all' }; } };
	}

	function exportPanel($panel, subtype) {
		var isMeta = type === 'meta';
		var scope = type === 'term' ? null : scopeCard(subtype);

		var $core = el('div', { 'class': 'spinda-grid' });
		$.each(desc.core, function (name, label) {
			$core.append(check(label, { 'class': 'sp-core', value: name }, name !== 'password_hash'));
		});
		var $tax = el('div', { 'class': 'spinda-grid' });
		$.each(desc.taxonomies, function (name, label) { $tax.append(check(label, { 'class': 'sp-tax', value: name }, true)); });

		var titles = { acf: 'ACF / SCF fields', custom: 'Custom fields', hidden: 'Hidden / plugin fields' };
		function treatSelect(m) {
			var guess = /(image|gallery|photo|logo|banner|video|file)/i.test(m.key) && /^\d+(,\d+)*$/.test(m.sample) ? 'media' : '';
			return m.type ? null : select('', { '': 'Value as is', media: 'Media ID → URL' }, guess).addClass('sp-treat');
		}
		var metaCard, metaPick;
		if (isMeta) {
			// Meta module: pick fields from a searchable select box.
			var all = $.map(desc.meta, function (m) {
				return { value: m.key, label: m.label + (m.type ? ' [' + m.type + ']' : ''), sub: m.key, raw: m, group: titles[m.group] };
			});
			metaPick = picker({
				placeholder: 'Search meta fields (' + all.length + ')…', empty: 'Pick the meta fields to export.', bulk: true, local: true,
				fetch: function (q) {
					q = q.toLowerCase();
					return $.Deferred().resolve($.grep(all, function (it) { return !q || (it.label + ' ' + it.sub).toLowerCase().indexOf(q) > -1; }).slice(0, 200));
				},
				extra: function (it) { return treatSelect(it.raw); }
			});
			metaCard = card('Meta fields to export', [el('p', { 'class': 'description', text: all.length ? 'ACF / SCF fields are exported together with their sub-fields. Images, files and galleries are exported as URLs; related posts, terms and users by slug.' : 'No meta fields were found for this post type.' }), metaPick.el]);
		} else {
			var $meta = el('div', { 'class': 'spinda-list' });
			$.each(titles, function (group, title) {
				var items = $.grep(desc.meta, function (m) { return m.group === group; });
				if (!items.length) { return; }
				$meta.append(el('h3', { text: title + ' (' + items.length + ')' }));
				$.each(items, function (i, m) {
					$meta.append(el('div', { 'class': 'spinda-field', 'data-search': (m.key + ' ' + m.label).toLowerCase() }, [
						check(m.label, { 'class': 'sp-meta', value: m.key }, group !== 'hidden'),
						el('code', { text: m.key }),
						el('span', { 'class': 'spinda-badge', text: m.type || 'meta' }),
						el('span', { 'class': 'spinda-sample', text: m.count + ' × ' + m.sample, title: m.sample }),
						treatSelect(m) || el('span')
					]));
				});
			});
			if (!desc.meta.length) { $meta.append(el('p', { text: 'No meta fields found.' })); }
			metaCard = card('Meta fields', [toolbar($meta), $meta]);
		}

		var $filters = el('div');
		$.each(Spinda.types[type].filters, function (i, f) {
			var control;
			if (f[2] === 'checks') {
				control = el('div', { 'class': 'spinda-inline' });
				$.each(f[3], function (v, label) { control.append(check(label, { 'class': 'sp-status', value: v }, true)); });
			} else {
				control = el('input', { type: 'date', id: 'sp-' + f[0] });
			}
			$filters.append(row(f[1], control));
		});

		var $go = el('button', { type: 'button', 'class': 'button button-primary button-hero', text: 'Export JSON' });
		$panel.append(
			scope ? scope.el : null,
			isMeta ? null : card('3. Standard fields', $core),
			isMeta || $.isEmptyObject(desc.taxonomies) ? null : card('4. Taxonomies', [$tax, check('Include term descriptions (HTML kept) and term meta', { id: 'sp-taxdetails' }, true)]),
			metaCard,
			Spinda.types[type].filters.length ? card('Filters', $filters).addClass('sp-filters') : null,
			card('Export', [el('p', { text: desc.total + ' items available.' }), $go, el('div', { id: 'spinda-progress' })])
		);

		$go.on('click', function () {
			var values = function (s) { return $panel.find(s + ':checked').map(function () { return this.value; }).get(); };
			var meta = isMeta
				? $.map(metaPick.items(), function (it) {
					return { key: it.value, treat: metaPick.el.find('[data-value="' + it.value.replace(/"/g, '\\"') + '"] .sp-treat').val() || '' };
				})
				: $panel.find('.sp-meta:checked').map(function () {
					return { key: this.value, treat: $(this).closest('.spinda-field').find('.sp-treat').val() || '' };
				}).get();
			var filters = $.extend({ status: values('.sp-status'), date_from: $('#sp-date_from').val(), date_to: $('#sp-date_to').val() }, scope ? scope.get() : {});
			var data = { type: type, subtype: subtype, core: values('.sp-core'), taxonomies: values('.sp-tax'), meta: meta, filters: filters, tax_details: $('#sp-taxdetails').length ? $('#sp-taxdetails').prop('checked') : true };
			start($go);
			api('export_start', data).then(function (job) {
				(function step() {
					api('export_step', { job: job.job }).then(function (r) {
						progress(r.done, r.total, r.done + ' of ' + r.total + ' exported');
						if (!r.finished) { return step(); }
						stop($go);
						$('#spinda-progress').append(el('a', { 'class': 'button button-primary', href: r.download, text: 'Download JSON' }));
						window.location.href = r.download;
					}, fail($go));
				}());
			}, fail($go));
		});
	}

	/* ---------- Import ---------- */

	function importUpload() {
		var $file = el('input', { type: 'file', accept: '.json,application/json' });
		var $go = el('button', { type: 'button', 'class': 'button button-primary', text: 'Upload and analyse' });
		var $panel = el('div');
		$('#spinda-step').append(card('2. Upload JSON file', [row('File', $file), $go]), $panel);
		$go.on('click', function () {
			if (!$file[0].files.length) { return notice('Choose a JSON file first.'); }
			$('.spinda-msg').remove();
			$go.prop('disabled', true);
			$panel.empty();
			api('upload', { type: type }, $file[0].files[0]).then(function (u) {
				upload = u;
				$go.prop('disabled', false);
				importPanel($panel);
			}, function (m) { $go.prop('disabled', false); notice(m); });
		});
	}

	function importPanel($panel) {
		var u = upload, $settings = el('div'), isMeta = type === 'meta';
		if (type === 'post' || type === 'term' || isMeta) {
			$settings.append(row(type === 'term' ? 'Target taxonomy' : 'Target post type', select('sp-target', $.extend({ '': '— Select —' }, u.targets), u.targets[u.source] ? u.source : '')));
			$settings.append(el('p', { 'class': 'description', text: 'The file was exported from "' + u.source + '"' + (u.site ? ' on ' + u.site : '') + '.' }));
		}
		if (type === 'user') {
			$settings.append(row('Role', select('sp-role', $.extend({}, u.targets, { all: 'Keep roles from file' }), 'all')));
		}
		if (type === 'order') {
			$settings.append(row('Find existing orders by', select('sp-match', { auto: 'Previous import of the same order', none: 'Do not match (always create new orders)' })));
		} else if (type !== 'user') {
			var by = type === 'product' ? 'SKU, then ' : '';
			$settings.append(row(isMeta ? 'Find the matching post by' : 'Find existing items by', select('sp-match', type === 'term'
				? { auto: 'Slug', none: 'Do not match (always create)' }
				: (isMeta
					? { auto: 'Previous import, then slug', slug: 'Slug', title: 'Title', id: 'Same post ID' }
					: { auto: by + 'previous import, then slug', slug: by + 'slug', title: by + 'title', none: 'Do not match (always create)' }))));
		}
		if (isMeta) {
			$settings.append(row('If no matching post exists', select('sp-missing', { skip: 'Skip it', create: 'Create it as a draft' })));
		} else {
			$settings.append(row(type === 'order' ? 'When the order was imported before' : 'When an item exists', select('sp-existing', { update: 'Update it', skip: 'Skip it' })));
		}
		if (type === 'post' || type === 'product') {
			$settings.append(row('Status', select('sp-status-override', { '': 'Keep from file', draft: 'Draft', publish: 'Published', pending: 'Pending', private: 'Private' })));
		}
		$settings.append(
			type === 'order' ? null : check('Download images, videos and files into the media library', { id: 'sp-media' }, true),
			isMeta || type === 'order' ? null : check('Also copy media used inside HTML content', { id: 'sp-localize' }, true),
			check('Empty values clear the existing value', { id: 'sp-clear' }, false),
			check('Keep HTML exactly as exported (no tag filtering) in content, descriptions and meta', { id: 'sp-keephtml' }, true),
			type === 'post' || type === 'product' ? check('Update description and meta of taxonomy terms that already exist', { id: 'sp-updateterms' }, true) : null
		);
		if (type === 'order') {
			$settings.append(
				row('If a customer account does not exist', select('sp-missing-users', { create: 'Create the account (role from the file)', guest: 'Import the order as a guest order', skip: 'Skip the order' })),
				check('Send WooCommerce emails for imported orders', { id: 'sp-emails' }, false),
				check('Reduce stock and update sales / coupon counts for imported orders', { id: 'sp-stock' }, false)
			);
		}
		if (type === 'user') {
			$settings.append(
				check('Allow administrator-level roles from the file', { id: 'sp-admin' }, false),
				check('Email new users a set-password link', { id: 'sp-notify' }, false)
			);
		}

		var $list = el('div', { 'class': 'spinda-list' });
		$.each(u.columns, function (i, c) {
			var map = el('span'), isM = c.name.indexOf('meta:') === 0, isTax = c.name.indexOf('tax:') === 0;
			if (isM) { map = el('input', { type: 'text', 'class': 'sp-map', value: c.name.slice(5), title: 'Target meta key' }); }
			if (isTax) { map = select('', u.taxonomies, c.name.slice(4)).addClass('sp-map'); }
			$list.append(el('div', { 'class': 'spinda-field spinda-column', 'data-search': c.name.toLowerCase() }, [
				check(c.label || (isM ? c.name.slice(5) : c.name), { 'class': 'sp-col', value: c.name }, !isTax || !!u.taxonomies[c.name.slice(4)]),
				map,
				el('span', { 'class': 'spinda-sample', text: c.sample, title: c.sample })
			]));
		});
		if (!u.columns.length) { $list.append(el('p', { text: 'The file has no importable fields.' })); }

		var $go = el('button', { type: 'button', 'class': 'button button-primary button-hero', text: 'Start import' });
		$panel.append(
			u.check && type === 'order' ? orderCheck(u.check) : null,
			card('3. Settings', $settings),
			card(isMeta ? '4. Meta fields to import' : '4. Fields to import', [el('p', { 'class': 'description', text: 'Untick a field to leave it out. For meta and taxonomy fields you can change where the value is saved.' }), toolbar($list), $list]),
			card('5. Import', [el('p', { text: u.total + ' items ready. Back up your database first, and keep this tab open.' }), $go, el('div', { id: 'spinda-progress' })])
		);

		$go.on('click', function () {
			var columns = $list.find('.sp-col:checked').map(function () {
				var item = { name: this.value }, $m = $(this).closest('.spinda-field').find('.sp-map');
				if ($m.length) { item.map = $m.val(); }
				return item;
			}).get();
			if ((type === 'post' || type === 'term' || isMeta) && !$('#sp-target').val()) { return notice('Choose a target first.'); }
			if (!window.confirm('Import ' + u.total + ' items now?')) { return; }
			var data = {
				type: type, file: u.file, columns: columns,
				target: $('#sp-target').val() || '', role: $('#sp-role').val() || '',
				match: $('#sp-match').val() || 'auto', existing: $('#sp-existing').val() || 'update', missing: $('#sp-missing').val() || 'skip',
				status: $('#sp-status-override').val() || '',
				download_media: $('#sp-media').prop('checked'), localize_content: $('#sp-localize').prop('checked'),
				clear_empty: $('#sp-clear').prop('checked'), allow_admin: $('#sp-admin').prop('checked'), notify: $('#sp-notify').prop('checked'),
				keep_html: $('#sp-keephtml').prop('checked'), update_terms: $('#sp-updateterms').prop('checked'),
				missing_users: $('#sp-missing-users').val() || 'guest', send_emails: $('#sp-emails').prop('checked'), adjust_stock: $('#sp-stock').prop('checked')
			};
			start($go);
			api('import_start', data).then(function (job) {
				var $stop = el('button', { type: 'button', 'class': 'button', text: 'Pause' }), $log = el('pre', { 'class': 'spinda-log' }).hide(), paused = false;
				$('#spinda-progress').append($stop, $log);
				$stop.on('click', function () {
					paused = !paused;
					$stop.text(paused ? 'Resume' : 'Pause');
					if (!paused) { step(); }
				});
				function step() {
					api('import_step', { job: job.job }).then(function (r) {
						var s = r.stats;
						progress(s.processed, r.total, s.processed + ' of ' + r.total + ' — created ' + s.created + ', updated ' + s.updated + ', skipped ' + s.skipped + ', failed ' + s.failed + (type === 'order' ? ', accounts created ' + s.users : ', media ' + s.media));
						if (r.log.length) { $log.show().append(document.createTextNode(r.log.join('\n') + '\n')); }
						if (r.finished) {
							stop($go);
							$go.prop('disabled', true);
							$stop.remove();
							notice('Import finished.', 'success');
						} else if (!paused) {
							step();
						}
					}, function (m) {
						paused = true;
						$stop.text('Retry');
						notice(m);
					});
				}
				step();
			}, fail($go));
		});
	}

	/** Pre-import report for orders: customers and products the file refers to. */
	function orderCheck(c) {
		var s = c.summary, p = c.products;
		var $table = el('table', { 'class': 'widefat striped spinda-check-table' }, [
			el('thead', {}, el('tr', {}, ['Customer', 'Email', 'Orders', 'Role in file', 'Role here', 'Status'].map(function (h) { return el('th', { text: h }); }))),
			el('tbody', {}, $.map(c.customers, function (u) {
				var label = { found: 'Found', missing: 'Missing', role_differs: 'Found, role differs' }[u.status];
				return el('tr', { 'class': 'is-' + u.status }, [
					el('td', { text: u.name || u.login }), el('td', { text: u.email }), el('td', { text: u.orders }),
					el('td', { text: u.roles.join(', ') || '—' }), el('td', { text: u.local_roles.join(', ') || '—' }), el('td', {}, el('b', { text: label }))
				]);
			}))
		]);
		var notes = [];
		if (s.missing) { notes.push(s.missing + ' customer account(s) do not exist on this site. Choose below what to do with their orders.'); }
		if (s.role_differs) { notes.push(s.role_differs + ' existing account(s) have a different role than in the file. Roles of existing accounts are not changed.'); }
		if (c.unknown_roles.length) { notes.push('Roles missing on this site: ' + c.unknown_roles.join(', ') + '. New accounts with these roles get the Customer role instead.'); }
		if (p.missing) { notes.push(p.missing + ' of ' + p.total + ' products in these orders were not found here (matched by earlier import, SKU or slug). Those lines are imported without a product link: ' + $.map(p.list.slice(0, 8), function (x) { return x.name; }).join(', ') + (p.missing > 8 ? '…' : '')); }
		return card('Check before importing', [
			el('p', { text: c.orders + ' orders · ' + s.total + ' customer accounts (' + s.found + ' found, ' + s.missing + ' missing) · ' + c.guest_orders + ' guest orders' }),
			$.map(notes, function (n) { return el('p', { 'class': 'spinda-warn', text: n }); }),
			s.total ? el('div', { 'class': 'spinda-list' }, $table) : null
		]);
	}

	/* ---------- Progress ---------- */

	function start($button) {
		busy = true;
		$('.spinda-msg').remove();
		$button.prop('disabled', true);
		$('#spinda-progress').empty().append(el('div', { 'class': 'spinda-bar' }, el('i')), el('p', { 'class': 'spinda-status', text: 'Starting…' }));
	}
	function stop($button) { busy = false; $button.prop('disabled', false); }
	function fail($button) { return function (m) { stop($button); notice(m); }; }
	function progress(done, total, text) {
		$('.spinda-bar i').css('width', (total ? Math.min(100, Math.round(done / total * 100)) : 100) + '%');
		$('.spinda-status').text(text);
	}

	$(window).on('beforeunload', function () { if (busy) { return 'A job is still running.'; } });

	$(function () {
		$app = $('#spinda-app');
		if ($app.length) { $app.append(typeCards(), el('div', { id: 'spinda-step' })); }
	});
}(jQuery));
