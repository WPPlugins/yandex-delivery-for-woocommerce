import { __, _n, sprintf } from '../../i18n.js';
import { pinKind, pinOptions } from './pins.js';
import { pointTypeLabel, projectCustomerPointCard } from '../projection/customer-point.js';

const loaderByDocument = new WeakMap();

const escapeHtml = (value) => String(value)
	.replaceAll('&', '&amp;')
	.replaceAll('<', '&lt;')
	.replaceAll('>', '&gt;')
	.replaceAll('"', '&quot;')
	.replaceAll('\'', '&#039;');

export const yandexMapsLocale = (documentRef = globalThis.document) => {
	const documentLocale = documentRef?.documentElement?.lang;
	const localeData = globalThis.wp?.i18n?.getLocaleData?.('yandex-delivery-for-woocommerce')
		|| globalThis.wp?.i18n?.getLocaleData?.();
	const catalogLocale = localeData?.['']?.lang || localeData?.['']?.language;
	const locale = String(documentLocale || catalogLocale || '');
	return /^ru(?:[-_]|$)/i.test(locale) ? 'ru_RU' : 'en_US';
};

export const yandexMapsUrl = (apiKey, locale = yandexMapsLocale()) => (
	`https://api-maps.yandex.ru/2.1/?apikey=${encodeURIComponent(apiKey)}&lang=${locale === 'ru_RU' ? 'ru_RU' : 'en_US'}`
);

const finiteInRange = (value, minimum, maximum) => (
	typeof value === 'number' && Number.isFinite(value) && value >= minimum && value <= maximum
);

/** Translate the exact Maps API bounds shape into the shared viewport bbox. */
export const yandexBoundsToBbox = (bounds) => {
	if (!Array.isArray(bounds) || bounds.length !== 2
		|| !Array.isArray(bounds[0]) || bounds[0].length !== 2
		|| !Array.isArray(bounds[1]) || bounds[1].length !== 2) {
		throw new TypeError('Yandex Maps bounds are invalid.');
	}
	const [south, west] = bounds[0];
	const [north, east] = bounds[1];
	if (!finiteInRange(south, -90, 90) || !finiteInRange(north, -90, 90)
		|| !finiteInRange(west, -180, 180) || !finiteInRange(east, -180, 180)
		|| south > north || west > east) {
		throw new TypeError('Yandex Maps bounds are invalid.');
	}
	return Object.freeze({ south, west, north, east });
};

const centerOf = ({ south, west, north, east }) => [
	south + ((north - south) / 2),
	west + ((east - west) / 2),
];

const toYandexBounds = (bbox) => {
	const normalized = yandexBoundsToBbox([
		[bbox?.south, bbox?.west],
		[bbox?.north, bbox?.east],
	]);
	return [[normalized.south, normalized.west], [normalized.north, normalized.east]];
};

const coordinatesFrom = (value) => {
	if (!Array.isArray(value) || value.length !== 2
		|| !finiteInRange(value[0], -90, 90) || !finiteInRange(value[1], -180, 180)) {
		throw new Error('maps_geocode_invalid');
	}
	return Object.freeze({ latitude: value[0], longitude: value[1] });
};

/** Load the browser Maps API once for a document and wait for ymaps.ready. */
export const loadYandexMaps = (apiKey, { documentRef = document, timeoutMs = 15000 } = {}) => {
	if (typeof apiKey !== 'string' || apiKey.trim() === '') {
		return Promise.reject(new Error('maps_api_key_missing'));
	}
	if (!documentRef || typeof documentRef.createElement !== 'function' || !documentRef.head) {
		return Promise.reject(new Error('maps_document_unavailable'));
	}

	const existing = loaderByDocument.get(documentRef);
	if (existing) {
		return existing.apiKey === apiKey
			? existing.promise
			: Promise.reject(new Error('maps_api_key_conflict'));
	}

	const windowRef = documentRef.defaultView || globalThis;
	const promise = new Promise((resolve, reject) => {
		const script = documentRef.createElement('script');
		const setTimer = windowRef.setTimeout?.bind(windowRef) || globalThis.setTimeout;
		const clearTimer = windowRef.clearTimeout?.bind(windowRef) || globalThis.clearTimeout;
		let settled = false;
		const finish = (callback, value) => {
			if (settled) return;
			settled = true;
			clearTimer(timer);
			callback(value);
		};
		const fail = () => finish(reject, new Error('maps_api_load_failed'));
		const timer = setTimer(fail, timeoutMs);

		script.src = yandexMapsUrl(apiKey, yandexMapsLocale(documentRef));
		script.async = true;
		script.dataset.ydwcYandexMaps = '2.1';
		script.onload = () => {
			const maps = windowRef.ymaps;
			if (!maps || typeof maps.ready !== 'function') {
				fail();
				return;
			}
			try {
				maps.ready(() => finish(resolve, maps));
			} catch (_error) {
				fail();
			}
		};
		script.onerror = fail;
		documentRef.head.append(script);
	});

	loaderByDocument.set(documentRef, Object.freeze({ apiKey, promise }));
	return promise;
};

/** Render normalized pickup points with the Maps JS API without owning selection. */
export const createYandexMapView = ({
	container,
	previewHost = container,
	apiKey,
	pinBaseUrl,
	onSelect,
	onPreview = null,
	loadMaps = loadYandexMaps,
	onStatus = () => {},
	onBoundsChange = () => {},
} = {}) => {
	if (!container || typeof onSelect !== 'function' || (onPreview !== null && typeof onPreview !== 'function')
		|| typeof loadMaps !== 'function'
		|| typeof onStatus !== 'function' || typeof onBoundsChange !== 'function') {
		throw new TypeError('A map container, selection callback and loader are required.');
	}

	let map = null;
	let maps = null;
	let objectManager = null;
	let destroyed = false;
	let loadPromise = null;
	let revision = 0;
	let viewportRevision = 0;
	let programmaticViewport = false;
	let previewRevision = 0;
	let card = null;
	let preview = null;
	let cardResizeObserver = null;
	let reportedBounds = null;
	const pointsById = new Map();
	let highlightedPointId = null;
	let previewPointId = null;

	const emitVisibleBounds = (userAction) => {
		if (destroyed || !map || programmaticViewport) return;
		try {
			const bounds = yandexBoundsToBbox(map.getBounds?.());
			// Loading/status rows can shrink the map. Keep the covering request
			// instead of starting a resize -> loading -> resize request loop.
			if (!userAction && reportedBounds
				&& reportedBounds.south <= bounds.south && reportedBounds.north >= bounds.north
				&& reportedBounds.west <= bounds.west && reportedBounds.east >= bounds.east) return;
			reportedBounds = bounds;
			onBoundsChange(bounds, { userAction });
		} catch (_error) {
			// Malformed third-party state never crosses into the viewport loader.
		}
	};

	// The card shares the marker's screen position but lives outside the Maps SDK.
	const positionCard = (allowCenter = false) => {
		const point = pointsById.get(previewPointId);
		if (!card || !map || !point) return;
		const coordinates = [point.lat, point.long];
		const pixels = map.options.get('projection').toGlobalPixels(coordinates, map.getZoom());
		const [pageX, pageY] = map.converter.globalToPage(pixels);
		const host = previewHost.getBoundingClientRect();
		const { scrollX, scrollY } = container.ownerDocument.defaultView;
		const x = pageX - scrollX - host.left;
		const y = pageY - scrollY - host.top;
		const insetX = card.offsetWidth / 2 + 8;
		const insetY = card.offsetHeight / 2 + 8;
		const left = Math.max(insetX, Math.min(x, host.width - insetX));
		const top = Math.max(insetY, Math.min(y, host.height - insetY));
		card.style.left = `${left}px`;
		card.style.top = `${top}px`;
		if (allowCenter && (Math.abs(left - x) > 1 || Math.abs(top - y) > 1)) {
			map.setCenter(coordinates, map.getZoom(), { duration: 0 });
		}
	};

	const closePreview = () => {
		previewRevision += 1;
		previewPointId = null;
		preview = null;
		if (card?.contains(container.ownerDocument.activeElement)) {
			container.focus({ preventScroll: true });
		}
		cardResizeObserver?.disconnect();
		cardResizeObserver = null;
		card?.remove();
		card = null;
	};

	const renderDetails = (point) => {
		const details = projectCustomerPointCard(point);
		const rows = details.details.map(({ label, value }) => (
			`<div class="ydwc-map-balloon__detail"><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`
		)).join('');
		card.querySelector('.ydwc-map-balloon__body').innerHTML =
			`<h3>${escapeHtml(details.title)}</h3><p>${escapeHtml(details.address)}</p><dl>${rows}</dl>`;
	};

	const showPreview = (point, nextPreview) => {
		if (!card) {
			card = container.ownerDocument.createElement('article');
			card.className = 'ydwc-map-balloon ydwc-map-card';
			card.innerHTML = '<button type="button" class="ydwc-map-card__close">×</button>'
				+ '<div class="ydwc-map-balloon__body"></div><p class="ydwc-map-balloon__quote" role="status"></p>'
				+ '<button type="button" data-ydwc-map-confirm></button>';
			const close = card.querySelector('.ydwc-map-card__close');
			close.setAttribute('aria-label', __('Close', 'yandex-delivery-for-woocommerce'));
			close.addEventListener('click', closePreview);
			card.querySelector('[data-ydwc-map-confirm]').addEventListener('click', confirmPreview);
			previewHost.append(card);
			const ResizeObserverRef = container.ownerDocument.defaultView.ResizeObserver;
			if (ResizeObserverRef) {
				cardResizeObserver = new ResizeObserverRef(() => positionCard());
				cardResizeObserver.observe(card);
				cardResizeObserver.observe(previewHost);
			}
		}
		const openingPoint = card.dataset.pointId !== point.id;
		if (openingPoint) {
			card.dataset.pointId = point.id;
			renderDetails(point);
			card.querySelector('.ydwc-map-balloon__body').scrollTop = 0;
			card.querySelector('.ydwc-map-card__close').focus({ preventScroll: true });
		}
		preview = nextPreview;
		const { phase, value } = preview;
		const quote = card.querySelector('.ydwc-map-balloon__quote');
		if (value) {
			const price = container.ownerDocument.createElement('strong');
			price.textContent = value.price_label;
			quote.replaceChildren(price, ` · ${value.eta_label}`);
		} else {
			quote.textContent = phase === 'error'
				? __('Delivery price and time could not be calculated.', 'yandex-delivery-for-woocommerce')
				: __('Calculating delivery price and time…', 'yandex-delivery-for-woocommerce');
		}
		const button = card.querySelector('[data-ydwc-map-confirm]');
		button.dataset.ydwcMapConfirm = point.id;
		button.disabled = phase === 'selecting' || phase === 'loading';
		button.textContent = phase === 'selecting'
			? __('Saving pickup point…', 'yandex-delivery-for-woocommerce')
			: phase === 'error'
				? __('Retry calculation', 'yandex-delivery-for-woocommerce')
				: __('Select this pickup point', 'yandex-delivery-for-woocommerce');
		positionCard(openingPoint);
	};

	const prices = new Map();
	let priceLayout;
	const markerOptions = (point, selected) => {
		const hasPrice = prices.has(point.id);
		if (hasPrice && pinBaseUrl && !priceLayout) {
			priceLayout = maps.templateLayoutFactory.createClass(
				'<span class="ydwc-map-pin-price">$[properties.iconContent]</span>',
			);
		}
		return pinOptions(pinBaseUrl, pinKind(point), selected, hasPrice, priceLayout);
	};
	const markerProperties = (point) => ({
		pointId: point.id,
		hintContent: [point.name, pointTypeLabel(point.type), point.operator_id === '5post' ? '5Post' : '']
			.filter(Boolean).map(escapeHtml).join(' · '),
		iconContent: escapeHtml(prices.get(point.id) || ''),
	});
	const featureFor = (point, selected) => ({
		type: 'Feature',
		id: point.id,
		geometry: { type: 'Point', coordinates: [point.lat, point.long] },
		properties: markerProperties(point),
		options: markerOptions(point, selected),
	});
	const setPrice = (id, label) => {
		if (prices.get(id) === label) return;
		if (label === undefined) prices.delete(id);
		else prices.set(id, label);
		const point = pointsById.get(id);
		if (!point) return;
		// Replacing a feature with the same ID can leave its old overlay on the map.
		objectManager.objects.setObjectProperties(id, markerProperties(point));
		objectManager.objects.setObjectOptions(id, markerOptions(point, id === highlightedPointId));
	};
	const clearPrices = () => {
		for (const id of prices.keys()) setPrice(id, undefined);
	};

	const previewPoint = async (pointId) => {
		const point = pointsById.get(String(pointId));
		if (!point) return;
		if (onPreview === null) {
			await onSelect(point.id);
			return;
		}
		previewPointId = point.id;
		const currentRevision = previewRevision += 1;
		setPrice(point.id, undefined);
		showPreview(point, { phase: 'loading' });
		try {
			const value = await onPreview(point);
			if (destroyed || currentRevision !== previewRevision || !pointsById.has(point.id)) return;
			if (!value || value.pickup_point_id !== point.id || typeof value.preview_reference !== 'string'
				|| typeof value.price_label !== 'string' || !value.price_label.trim()) {
				throw new Error('checkout_preview_invalid');
			}
			setPrice(point.id, value.price_label);
			showPreview(point, { phase: 'ready', value });
		} catch (_error) {
			if (!destroyed && currentRevision === previewRevision && pointsById.has(point.id)) {
				showPreview(point, { phase: 'error' });
			}
		}
	};

	async function confirmPreview() {
		const point = pointsById.get(previewPointId);
		if (!point) return;
		if (preview?.phase === 'error') {
			void previewPoint(point.id);
			return;
		}
		if (preview?.phase !== 'ready') return;
		const currentRevision = previewRevision;
		showPreview(point, { ...preview, phase: 'selecting' });
		try {
			await onSelect(point.id, { previewReference: preview.value.preview_reference });
		} catch (_error) {
			if (!destroyed && currentRevision === previewRevision) showPreview(point, { phase: 'error' });
		}
	}

	const ensureMap = async (center) => {
		if (!loadPromise) {
			onStatus(__('Loading map…', 'yandex-delivery-for-woocommerce'));
			loadPromise = Promise.resolve(loadMaps(apiKey, { documentRef: container.ownerDocument }));
		}
		maps = await loadPromise;
		if (destroyed) return null;
		if (!maps || typeof maps.Map !== 'function' || typeof maps.ObjectManager !== 'function') {
			throw new Error('maps_api_invalid');
		}
		if (!map) {
			// Yandex Maps measures its container during construction. Creating the
			// map while the HTML `hidden` attribute still applies gives it a zero
			// viewport and can leave the first real render zoomed out to the world.
			container.hidden = false;
			map = new maps.Map(container, {
				center,
				zoom: 12,
				controls: ['zoomControl'],
			});
			objectManager = new maps.ObjectManager({
				clusterize: true,
				clusterDisableClickZoom: false,
				clusterOpenBalloonOnClick: false,
				geoObjectOpenBalloonOnClick: false,
				gridSize: 64,
				groupByCoordinates: false,
				minClusterSize: 2,
			});
			map.geoObjects.add(objectManager);
			objectManager.objects.events.add('click', (event) => {
				void previewPoint(event.get('objectId'));
			});
			map.events?.add?.('boundschange', () => positionCard());
			map.events?.add?.('actiontick', () => positionCard());
			map.events?.add?.('actionend', () => emitVisibleBounds(true));
		}
		return map;
	};

	const fail = (error, isCurrent) => {
		if (!destroyed && isCurrent()) {
			closePreview();
			container.hidden = true;
			onStatus(__('Map unavailable. Use the pickup point list.', 'yandex-delivery-for-woocommerce'));
		}
		throw error;
	};

	return Object.freeze({
		refresh() {
			if (destroyed || !map || programmaticViewport) return;
			programmaticViewport = true;
			try {
				map.container?.fitToViewport?.();
			} finally {
				programmaticViewport = false;
			}
			emitVisibleBounds(false);
		},
		async locateAddress(address) {
			if (destroyed || typeof address !== 'string' || address.trim() === '') {
				throw new TypeError('A delivery address is required for map geocoding.');
			}
			if (!loadPromise) {
				onStatus(__('Loading map…', 'yandex-delivery-for-woocommerce'));
				loadPromise = Promise.resolve(loadMaps(apiKey, { documentRef: container.ownerDocument }));
			}
			const currentMaps = await loadPromise;
			if (destroyed || !currentMaps || typeof currentMaps.geocode !== 'function') {
				throw new Error('maps_geocode_unavailable');
			}
			const result = await currentMaps.geocode(address, { results: 1 });
			const location = result?.geoObjects?.get?.(0);
			return coordinatesFrom(location?.geometry?.getCoordinates?.());
		},
		async setViewport(bbox) {
			if (destroyed) return;
			const yandexBounds = toYandexBounds(bbox);
			reportedBounds = null;
			const currentRevision = viewportRevision += 1;
			try {
				const currentMap = await ensureMap(centerOf(bbox));
				if (!currentMap || destroyed || currentRevision !== viewportRevision) return;
				container.hidden = false;
				programmaticViewport = true;
				try {
					await currentMap.setBounds(yandexBounds, { checkZoomRange: true, zoomMargin: 32 });
				} finally {
					if (currentRevision === viewportRevision) programmaticViewport = false;
				}
				if (destroyed || currentRevision !== viewportRevision) return;
				// Fitting the map's aspect ratio and zoom can expose more than bbox.
				emitVisibleBounds(false);
				onStatus('');
			} catch (error) {
				fail(error, () => currentRevision === viewportRevision);
			}
		},
		closePreview,
		clearPrices,
		invalidatePreviews(available) {
			clearPrices();
			const point = pointsById.get(previewPointId);
			if (!point) return;
			if (available) void previewPoint(point.id);
			else {
				previewRevision += 1;
				showPreview(point, { phase: 'error' });
			}
		},
		async update(points, selectedPointId = null) {
			if (destroyed) return;
			if (!Array.isArray(points)) {
				throw new TypeError('Map points must be an array.');
			}
			const currentRevision = revision += 1;
			if (points.length === 0) {
				objectManager?.removeAll?.();
				pointsById.clear();
				closePreview();
				container.setAttribute?.('aria-label', sprintf(
					/* translators: %d: number of pickup point locations on the map. */
					_n('Pickup points map, %d location', 'Pickup points map, %d locations', 0, 'yandex-delivery-for-woocommerce'),
					0,
				));
				return;
			}

			try {
				const currentMap = await ensureMap([points[0].lat, points[0].long]);
				if (!currentMap || destroyed || currentRevision !== revision) return;
				const nextIds = new Set(points.map((point) => point.id));
				for (const id of pointsById.keys()) {
					if (!nextIds.has(id)) {
						objectManager.remove(objectManager.objects.getById(id));
						pointsById.delete(id);
						if (id === previewPointId) closePreview();
					}
				}
				const features = [];
				for (const point of points) {
					const selected = point.id === selectedPointId;
					const previous = pointsById.get(point.id);
					pointsById.set(point.id, point);
					if (previous && previous.lat === point.lat && previous.long === point.long) {
						if (previous !== point) {
							if (point.id === previewPointId) renderDetails(point);
							if (previous.name !== point.name || previous.type !== point.type || previous.operator_id !== point.operator_id) {
								objectManager.objects.setObjectProperties(point.id, markerProperties(point));
							}
						}
						if ((point.id === highlightedPointId) !== selected || pinKind(previous) !== pinKind(point)) {
							objectManager.objects.setObjectOptions(point.id, markerOptions(point, selected));
						}
						continue;
					}
					if (previous) objectManager.remove(objectManager.objects.getById(point.id));
					features.push(featureFor(point, selected));
				}
				highlightedPointId = selectedPointId;
				if (features.length) objectManager.add({ type: 'FeatureCollection', features });
				container.hidden = false;
				container.setAttribute?.('aria-label', sprintf(
					/* translators: %d: number of pickup point locations on the map. */
					_n('Pickup points map, %d location', 'Pickup points map, %d locations', points.length, 'yandex-delivery-for-woocommerce'),
					points.length,
				));
				onStatus('');
			} catch (error) {
				fail(error, () => currentRevision === revision);
			}
		},
		destroy() {
			if (destroyed) return;
			destroyed = true;
			revision += 1;
			viewportRevision += 1;
			map?.destroy?.();
			map = null;
			objectManager = null;
			pointsById.clear();
			closePreview();
			container.hidden = true;
		},
	});
};
