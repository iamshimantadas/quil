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

	function typeCards() {
		var $grid = el('div', { 'class': 'spinda-types' });
		$.each(Spinda.types, function (id, t) {
			var $b = el('button', { type: 'button', 'class': 'spinda-type', 'data-type': id, disabled: !t.available }, [
				el('b', { text: t.label }), el('small', { text: t.available ? '' : 'WooCommerce is not active' })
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
		$('#spinda-step').append(card('2. Source', row('Export from', $source)), $panel);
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

	function exportPanel($panel, subtype) {
		var $core = el('div', { 'class': 'spinda-grid' });
		$.each(desc.core, function (name, label) {
			$core.append(check(label, { 'class': 'sp-core', value: name }, name !== 'password_hash'));
		});
		var $tax = el('div', { 'class': 'spinda-grid' });
		$.each(desc.taxonomies, function (name, label) { $tax.append(check(label, { 'class': 'sp-tax', value: name }, true)); });

		var $meta = el('div', { 'class': 'spinda-list' });
		var titles = { acf: 'ACF / SCF fields', custom: 'Custom fields', hidden: 'Hidden / plugin fields' };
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
					m.type ? el('span') : select('', { '': 'Value as is', media: 'Media ID → URL' }, /(image|gallery|photo|logo|banner|video|file)/i.test(m.key) && /^\d+(,\d+)*$/.test(m.sample) ? 'media' : '').addClass('sp-treat')
				]));
			});
		});
		if (!desc.meta.length) { $meta.append(el('p', { text: 'No meta fields found.' })); }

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

		var $go = el('button', { type: 'button', 'class': 'button button-primary button-hero', text: 'Export CSV' });
		$panel.append(
			card('3. Standard fields', $core),
			$.isEmptyObject(desc.taxonomies) ? null : card('4. Taxonomies', $tax),
			card('Meta fields', [toolbar($meta), $meta]),
			Spinda.types[type].filters.length ? card('Filters', $filters) : null,
			card('Export', [el('p', { text: desc.total + ' items available.' }), $go, el('div', { id: 'spinda-progress' })])
		);

		$go.on('click', function () {
			var values = function (s) { return $panel.find(s + ':checked').map(function () { return this.value; }).get(); };
			var meta = $panel.find('.sp-meta:checked').map(function () {
				return { key: this.value, treat: $(this).closest('.spinda-field').find('.sp-treat').val() || '' };
			}).get();
			var data = {
				type: type, subtype: subtype, core: values('.sp-core'), taxonomies: values('.sp-tax'), meta: meta,
				filters: { status: values('.sp-status'), date_from: $('#sp-date_from').val(), date_to: $('#sp-date_to').val() }
			};
			start($go);
			api('export_start', data).then(function (job) {
				(function step() {
					api('export_step', { job: job.job }).then(function (r) {
						progress(r.done, r.total, r.done + ' of ' + r.total + ' exported');
						if (!r.finished) { return step(); }
						stop($go);
						$('#spinda-progress').append(el('a', { 'class': 'button button-primary', href: r.download, text: 'Download CSV' }));
						window.location.href = r.download;
					}, fail($go));
				}());
			}, fail($go));
		});
	}

	/* ---------- Import ---------- */

	function importUpload() {
		var $file = el('input', { type: 'file', accept: '.csv' });
		var $go = el('button', { type: 'button', 'class': 'button button-primary', text: 'Upload and analyse' });
		var $panel = el('div');
		$('#spinda-step').append(card('2. Upload CSV', [row('File', $file), $go]), $panel);
		$go.on('click', function () {
			if (!$file[0].files.length) { return notice('Choose a CSV file first.'); }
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
		var u = upload, $settings = el('div');
		if (type === 'post' || type === 'term') {
			$settings.append(row(type === 'post' ? 'Target post type' : 'Target taxonomy', select('sp-target', $.extend({ '': '— Select —' }, u.targets), u.source)));
			if (u.source) { $settings.append(el('p', { 'class': 'description', text: 'The file was exported from: ' + u.source }));  }
		}
		if (type === 'user') {
			$settings.append(row('Role', select('sp-role', $.extend({}, u.targets, { all: 'Keep roles from file' }), 'all')));
		}
		if (type !== 'user') {
			$settings.append(row('Find existing items by', select('sp-match', type === 'term'
				? { auto: 'Slug', none: 'Do not match (always create)' }
				: { auto: (type === 'product' ? 'SKU, then ' : '') + 'previous import, then slug', slug: (type === 'product' ? 'SKU, then ' : '') + 'slug', title: (type === 'product' ? 'SKU, then ' : '') + 'title', none: 'Do not match (always create)' })));
		}
		$settings.append(row('When an item exists', select('sp-existing', { update: 'Update it', skip: 'Skip it' })));
		if (type === 'post' || type === 'product') {
			$settings.append(row('Status', select('sp-status-override', { '': 'Keep from file', draft: 'Draft', publish: 'Published', pending: 'Pending', private: 'Private' })));
		}
		$settings.append(
			check('Download images, videos and files into the media library', { id: 'sp-media' }, true),
			check('Also copy media used inside HTML content', { id: 'sp-localize' }, true),
			check('Empty cells clear the existing value', { id: 'sp-clear' }, false)
		);
		if (type === 'user') {
			$settings.append(
				check('Allow administrator-level roles from the file', { id: 'sp-admin' }, false),
				check('Email new users a set-password link', { id: 'sp-notify' }, false)
			);
		}

		var $list = el('div', { 'class': 'spinda-list' });
		$.each(u.columns, function (i, c) {
			var map = el('span'), isMeta = c.name.indexOf('meta:') === 0, isTax = c.name.indexOf('tax:') === 0;
			if (isMeta) { map = el('input', { type: 'text', 'class': 'sp-map', value: c.name.slice(5), title: 'Target meta key' }); }
			if (isTax) { map = select('', u.taxonomies, c.name.slice(4)).addClass('sp-map'); }
			$list.append(el('div', { 'class': 'spinda-field spinda-column', 'data-search': c.name.toLowerCase() }, [
				check(c.name, { 'class': 'sp-col', value: c.name }, !isTax || !!u.taxonomies[c.name.slice(4)]),
				map,
				el('span', { 'class': 'spinda-sample', text: c.sample, title: c.sample })
			]));
		});

		var $go = el('button', { type: 'button', 'class': 'button button-primary button-hero', text: 'Start import' });
		$panel.append(
			card('3. Settings', $settings),
			card('4. Fields to import', [el('p', { 'class': 'description', text: 'Untick to ignore a column. For meta and taxonomy columns you can change the destination.' }), toolbar($list), $list]),
			card('5. Import', [el('p', { text: u.total + ' rows ready. Back up your database first, and keep this tab open.' }), $go, el('div', { id: 'spinda-progress' })])
		);

		$go.on('click', function () {
			var columns = $list.find('.sp-col:checked').map(function () {
				var item = { name: this.value }, $m = $(this).closest('.spinda-field').find('.sp-map');
				if ($m.length) { item.map = $m.val(); }
				return item;
			}).get();
			if ((type === 'post' || type === 'term') && !$('#sp-target').val()) { return notice('Choose a target first.'); }
			if (!window.confirm('Import ' + u.total + ' rows now?')) { return; }
			var data = {
				type: type, file: u.file, total: u.total, columns: columns,
				target: $('#sp-target').val() || '', role: $('#sp-role').val() || '',
				match: $('#sp-match').val() || 'auto', existing: $('#sp-existing').val(), status: $('#sp-status-override').val() || '',
				download_media: $('#sp-media').prop('checked'), localize_content: $('#sp-localize').prop('checked'),
				clear_empty: $('#sp-clear').prop('checked'), allow_admin: $('#sp-admin').prop('checked'), notify: $('#sp-notify').prop('checked')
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
						progress(s.processed, r.total, s.processed + ' of ' + r.total + ' — created ' + s.created + ', updated ' + s.updated + ', skipped ' + s.skipped + ', failed ' + s.failed + ', media ' + s.media);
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
