/**
 * Mapa de entrega (Leaflet + Nominatim vía AJAX de WordPress).
 *
 * Classic / shortcode: rellena inputs hidden del formulario.
 * Blocks: setExtensionData('yologistico', …) sin tocar otros plugins.
 */
(function (window, document) {
	'use strict';

	var cfg = window.yologisticoMap || null;
	if (!cfg || typeof L === 'undefined') {
		return;
	}

	var state = {
		map: null,
		marker: null,
		lat: null,
		lng: null,
		address: '',
		label: '',
		locationId: '',
		mounted: false,
	};

	function qs(sel, root) {
		return (root || document).querySelector(sel);
	}

	function qsa(sel, root) {
		return Array.prototype.slice.call((root || document).querySelectorAll(sel));
	}

	function rootEl() {
		return document.getElementById('yologistico-delivery-map');
	}

	function setStatus(text, isError) {
		var el = rootEl() && qs('[data-role="status"]', rootEl());
		if (!el) {
			return;
		}
		el.textContent = text || '';
		if (rootEl()) {
			rootEl().classList.toggle('is-invalid', !!isError);
		}
	}

	function writeFields() {
		var map = {
			yologistico_lat: state.lat != null ? String(state.lat) : '',
			yologistico_lng: state.lng != null ? String(state.lng) : '',
			yologistico_map_address: state.address || '',
			yologistico_map_label: state.label || '',
			yologistico_location_id: state.locationId || '',
		};
		Object.keys(map).forEach(function (id) {
			var input = document.getElementById(id);
			if (input) {
				input.value = map[id];
			}
		});
		pushBlocksExtension();
	}

	function pushBlocksExtension() {
		try {
			if (!window.wp || !wp.data || !wp.data.dispatch) {
				return;
			}
			var dispatch = wp.data.dispatch('wc/store/checkout');
			if (!dispatch || typeof dispatch.setExtensionData !== 'function') {
				return;
			}
			dispatch.setExtensionData('yologistico', {
				lat: state.lat,
				lng: state.lng,
				address: state.address || '',
				label: state.label || '',
				location_id: state.locationId || '',
			});
		} catch (e) {
			/* Otros plugins pueden no tener el store listo aún. */
		}
	}

	function setPoint(lat, lng, opts) {
		opts = opts || {};
		state.lat = Math.round(lat * 1e7) / 1e7;
		state.lng = Math.round(lng * 1e7) / 1e7;
		if (typeof opts.address === 'string') {
			state.address = opts.address;
		}
		if (typeof opts.label === 'string') {
			state.label = opts.label;
		}
		if (typeof opts.locationId === 'string') {
			state.locationId = opts.locationId;
		} else if (!opts.keepId) {
			state.locationId = '';
		}

		if (state.map) {
			if (!state.marker) {
				state.marker = L.marker([state.lat, state.lng], { draggable: true }).addTo(state.map);
				state.marker.on('dragend', function () {
					var p = state.marker.getLatLng();
					setPoint(p.lat, p.lng, {
						address: state.address,
						label: state.label,
						keepId: false,
					});
					setStatus(cfg.i18n.selected + ': ' + state.lat + ', ' + state.lng);
				});
			} else {
				state.marker.setLatLng([state.lat, state.lng]);
			}
			state.map.setView([state.lat, state.lng], Math.max(state.map.getZoom(), 16));
		}

		writeFields();
		highlightSaved();
		setStatus(
			(state.address ? state.address + ' · ' : '') +
				cfg.i18n.selected +
				': ' +
				state.lat +
				', ' +
				state.lng
		);
	}

	function clearPoint() {
		state.lat = null;
		state.lng = null;
		state.address = '';
		state.label = '';
		state.locationId = '';
		if (state.marker && state.map) {
			state.map.removeLayer(state.marker);
			state.marker = null;
		}
		writeFields();
		highlightSaved();
		setStatus('');
	}

	function highlightSaved() {
		qsa('.yologistico-map__chip', rootEl()).forEach(function (btn) {
			var id = btn.getAttribute('data-id') || '';
			var active =
				(state.locationId && id === state.locationId) ||
				(state.lat != null &&
					Math.abs(parseFloat(btn.getAttribute('data-lat')) - state.lat) < 0.00025 &&
					Math.abs(parseFloat(btn.getAttribute('data-lng')) - state.lng) < 0.00025);
			btn.classList.toggle('is-active', !!active);
		});
	}

	function renderSaved(locations) {
		var wrap = rootEl() && qs('[data-role="saved"]', rootEl());
		if (!wrap) {
			return;
		}
		wrap.innerHTML = '';
		if (!locations || !locations.length) {
			wrap.hidden = true;
			return;
		}
		wrap.hidden = false;
		locations.forEach(function (loc, index) {
			var chip = document.createElement('button');
			chip.type = 'button';
			chip.className = 'yologistico-map__chip';
			chip.setAttribute('data-id', loc.id);
			chip.setAttribute('data-lat', String(loc.lat));
			chip.setAttribute('data-lng', String(loc.lng));
			chip.title = loc.address || loc.label || '';

			var label = document.createElement('span');
			label.className = 'yologistico-map__chip-label';
			label.textContent = loc.label || loc.address || cfg.i18n.selected;
			chip.appendChild(label);

			if (index === 0) {
				var meta = document.createElement('span');
				meta.className = 'yologistico-map__chip-meta';
				meta.textContent = cfg.i18n.lastUsed;
				chip.appendChild(meta);
			}

			chip.addEventListener('click', function () {
				setPoint(loc.lat, loc.lng, {
					address: loc.address || '',
					label: loc.label || '',
					locationId: loc.id || '',
				});
			});

			var del = document.createElement('button');
			del.type = 'button';
			del.className = 'yologistico-map__chip-delete';
			del.setAttribute('aria-label', cfg.i18n.delete);
			del.textContent = '×';
			del.addEventListener('click', function (ev) {
				ev.preventDefault();
				ev.stopPropagation();
				deleteLocation(loc.id);
			});
			chip.appendChild(del);

			wrap.appendChild(chip);
		});
		highlightSaved();
	}

	function postForm(data) {
		var body = new URLSearchParams();
		Object.keys(data).forEach(function (k) {
			body.append(k, data[k]);
		});
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		}).then(function (r) {
			return r.json();
		});
	}

	function getJson(params) {
		var url = cfg.ajaxUrl + (cfg.ajaxUrl.indexOf('?') >= 0 ? '&' : '?') + new URLSearchParams(params).toString();
		return fetch(url, { credentials: 'same-origin' }).then(function (r) {
			return r.json();
		});
	}

	function deleteLocation(id) {
		if (!id) {
			return;
		}
		postForm({
			action: 'yologistico_delete_location',
			nonce: cfg.nonce,
			id: id,
		}).then(function (res) {
			if (res && res.success && res.data && res.data.locations) {
				cfg.locations = res.data.locations;
				renderSaved(cfg.locations);
				if (state.locationId === id) {
					clearPoint();
				}
			}
		}).catch(function () {});
	}

	function search() {
		var input = rootEl() && qs('#yologistico-map-query', rootEl());
		var q = input ? String(input.value || '').trim() : '';
		if (q.length < 3) {
			return;
		}
		setStatus('…');
		getJson({
			action: 'yologistico_geocode',
			nonce: cfg.nonce,
			q: q,
		})
			.then(function (res) {
				var results = (res && res.success && res.data && res.data.results) || [];
				showResults(results);
				if (!results.length) {
					setStatus(cfg.i18n.notFound, true);
				}
			})
			.catch(function () {
				setStatus(cfg.i18n.notFound, true);
			});
	}

	function showResults(results) {
		var list = rootEl() && qs('[data-role="results"]', rootEl());
		if (!list) {
			return;
		}
		list.innerHTML = '';
		if (!results.length) {
			list.hidden = true;
			return;
		}
		list.hidden = false;
		results.forEach(function (row) {
			var li = document.createElement('li');
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'yologistico-map__result';
			btn.textContent = row.label || row.lat + ', ' + row.lng;
			btn.addEventListener('click', function () {
				list.hidden = true;
				setPoint(row.lat, row.lng, { address: row.label || '', label: '', locationId: '' });
			});
			li.appendChild(btn);
			list.appendChild(li);
		});
	}

	function useGps() {
		if (!navigator.geolocation) {
			setStatus(cfg.i18n.gpsDenied, true);
			return;
		}
		navigator.geolocation.getCurrentPosition(
			function (pos) {
				setPoint(pos.coords.latitude, pos.coords.longitude, {
					address: '',
					label: '',
					locationId: '',
				});
			},
			function () {
				setStatus(cfg.i18n.gpsDenied, true);
			},
			{ enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 }
		);
	}

	function initMap() {
		var canvas = document.getElementById('yologistico-map-canvas');
		if (!canvas || state.map) {
			return;
		}

		var startLat = cfg.defaultLat;
		var startLng = cfg.defaultLng;
		var startZoom = cfg.defaultZoom || 15;
		var last = cfg.lastLocation;

		if (last && typeof last.lat === 'number' && typeof last.lng === 'number') {
			startLat = last.lat;
			startLng = last.lng;
			startZoom = 16;
		}

		state.map = L.map(canvas, {
			scrollWheelZoom: false,
			attributionControl: true,
		}).setView([startLat, startLng], startZoom);

		L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
		}).addTo(state.map);

		state.map.on('click', function (e) {
			setPoint(e.latlng.lat, e.latlng.lng, {
				address: state.address,
				label: state.label,
				keepId: false,
			});
		});

		// Leaflet necesita invalidar tamaño si el contenedor estaba oculto (bloques / tabs).
		setTimeout(function () {
			state.map.invalidateSize();
		}, 120);

		if (last) {
			setPoint(last.lat, last.lng, {
				address: last.address || '',
				label: last.label || '',
				locationId: last.id || '',
			});
		}
	}

	function bindUi() {
		var root = rootEl();
		if (!root || root.getAttribute('data-bound') === '1') {
			return;
		}
		root.setAttribute('data-bound', '1');

		var searchBtn = qs('[data-role="search"]', root);
		var gpsBtn = qs('[data-role="gps"]', root);
		var input = qs('#yologistico-map-query', root);

		if (searchBtn) {
			searchBtn.addEventListener('click', search);
		}
		if (gpsBtn) {
			gpsBtn.addEventListener('click', useGps);
		}
		if (input) {
			input.addEventListener('keydown', function (ev) {
				if (ev.key === 'Enter') {
					ev.preventDefault();
					search();
				}
			});
		}

		renderSaved(cfg.locations || []);
		initMap();
		state.mounted = true;
	}

	function markupHtml() {
		var required = cfg.required ? '1' : '0';
		return (
			'<section id="yologistico-delivery-map" class="yologistico-map" data-context="blocks" data-required="' +
			required +
			'" aria-label="' +
			escapeAttr(cfg.i18n.title) +
			'">' +
			'<header class="yologistico-map__header">' +
			'<h3 class="yologistico-map__title">' +
			escapeHtml(cfg.i18n.title) +
			'</h3>' +
			'<p class="yologistico-map__hint">' +
			escapeHtml(cfg.i18n.hint) +
			'</p>' +
			'</header>' +
			'<div class="yologistico-map__saved" data-role="saved" hidden></div>' +
			'<div class="yologistico-map__search">' +
			'<label class="screen-reader-text" for="yologistico-map-query">' +
			escapeHtml(cfg.i18n.search) +
			'</label>' +
			'<input type="search" id="yologistico-map-query" class="yologistico-map__input" autocomplete="off" placeholder="' +
			escapeAttr(cfg.i18n.search) +
			'" />' +
			'<button type="button" class="button yologistico-map__btn" data-role="search">' +
			escapeHtml(cfg.i18n.searchBtn) +
			'</button>' +
			'<button type="button" class="button yologistico-map__btn yologistico-map__btn--ghost" data-role="gps">' +
			escapeHtml(cfg.i18n.useGps) +
			'</button>' +
			'</div>' +
			'<ul class="yologistico-map__results" data-role="results" hidden></ul>' +
			'<div id="yologistico-map-canvas" class="yologistico-map__canvas" role="application" aria-label="' +
			escapeAttr(cfg.i18n.title) +
			'"></div>' +
			'<p class="yologistico-map__status" data-role="status" aria-live="polite"></p>' +
			'<input type="hidden" name="yologistico_lat" id="yologistico_lat" value="" autocomplete="off" />' +
			'<input type="hidden" name="yologistico_lng" id="yologistico_lng" value="" autocomplete="off" />' +
			'<input type="hidden" name="yologistico_map_address" id="yologistico_map_address" value="" autocomplete="off" />' +
			'<input type="hidden" name="yologistico_map_label" id="yologistico_map_label" value="" autocomplete="off" />' +
			'<input type="hidden" name="yologistico_location_id" id="yologistico_location_id" value="" autocomplete="off" />' +
			'</section>'
		);
	}

	function escapeHtml(s) {
		return String(s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function escapeAttr(s) {
		return escapeHtml(s).replace(/'/g, '&#39;');
	}

	function ensureBlocksMount() {
		if (rootEl()) {
			bindUi();
			return;
		}
		var checkout =
			document.querySelector('.wp-block-woocommerce-checkout') ||
			document.querySelector('.wc-block-checkout');
		if (!checkout) {
			return;
		}
		var anchor =
			checkout.querySelector('.wc-block-checkout__actions') ||
			checkout.querySelector('.wp-block-woocommerce-checkout-actions-block') ||
			checkout.querySelector('.wc-block-components-checkout-place-order-button') ||
			null;

		var holder = document.createElement('div');
		holder.className = 'yologistico-map-blocks-slot';
		holder.innerHTML = markupHtml();

		if (anchor && anchor.parentNode) {
			anchor.parentNode.insertBefore(holder, anchor);
		} else {
			checkout.appendChild(holder);
		}
		bindUi();
	}

	function validateBeforeSubmit(ev) {
		if (!cfg.required) {
			return;
		}
		if (state.lat != null && state.lng != null) {
			return;
		}
		setStatus(cfg.i18n.requiredError, true);
		if (rootEl()) {
			rootEl().scrollIntoView({ behavior: 'smooth', block: 'center' });
		}
		if (ev) {
			ev.preventDefault();
			ev.stopImmediatePropagation();
		}
		return false;
	}

	function watchClassicSubmit() {
		var form = document.querySelector('form.checkout');
		if (!form) {
			return;
		}
		form.addEventListener(
			'submit',
			function (ev) {
				if (validateBeforeSubmit(ev) === false) {
					return false;
				}
				writeFields();
			},
			true
		);
	}

	function watchBlocks() {
		if (!window.wp || !wp.hooks || !wp.hooks.addAction) {
			return;
		}
		wp.hooks.addAction(
			'experimental__woocommerce_blocks-checkout-validation',
			'yologistico/map',
			function (validation) {
				if (!cfg.required) {
					return;
				}
				if (state.lat == null || state.lng == null) {
					setStatus(cfg.i18n.requiredError, true);
					validation.yologistico_map = {
						message: cfg.i18n.requiredError,
						hidden: false,
					};
				}
			}
		);
		// Empuja datos justo antes de crear el pedido.
		wp.hooks.addAction(
			'experimental__woocommerce_blocks-checkout-update-order-meta',
			'yologistico/map',
			function () {
				writeFields();
			}
		);
	}

	function boot() {
		ensureBlocksMount();
		bindUi();
		watchClassicSubmit();
		watchBlocks();
		// Reintento: el checkout por bloques monta tarde / tras pasos.
		var tries = 0;
		var timer = setInterval(function () {
			tries += 1;
			ensureBlocksMount();
			if (state.mounted || tries > 40) {
				clearInterval(timer);
			}
		}, 250);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})(window, document);
