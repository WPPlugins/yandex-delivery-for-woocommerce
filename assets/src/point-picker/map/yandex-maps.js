import { __, _n, sprintf } from '../../i18n.js';
import { projectCustomerPointCard } from '../projection/customer-point.js';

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
	apiKey,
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
	let balloonAutoPan = false;
	let reportedBounds = null;
	const pointsById = new Map();
	const previewsById = new Map();
	const balloonViewportActions = new Set();

	const emitVisibleBounds = (userAction) => {
		if (destroyed || !map || programmaticViewport || balloonAutoPan) return;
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

	const balloonHtml = (point, preview = { phase: 'loading' }) => {
		const card = projectCustomerPointCard(point);
		const details = card.details.map(({ label, value }) => (
			`<div class="ydwc-map-balloon__detail"><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`
		)).join('');
		let quote = `<p class="ydwc-map-balloon__quote">${escapeHtml(__('Calculating delivery price and time…', 'yandex-delivery-for-woocommerce'))}</p>`;
		if (['ready', 'selecting'].includes(preview.phase) && preview.value) {
			quote = `<p class="ydwc-map-balloon__quote"><strong>${escapeHtml(preview.value.price_label)}</strong> · ${escapeHtml(preview.value.eta_label)}</p>`;
		} else if (preview.phase === 'error') {
			quote = `<p class="ydwc-map-balloon__quote ydwc-map-balloon__quote--error">${escapeHtml(__('Delivery price and time could not be calculated.', 'yandex-delivery-for-woocommerce'))}</p>`;
		}
		const disabled = ['ready', 'error'].includes(preview.phase) ? '' : ' disabled';
		const label = preview.phase === 'selecting'
			? __('Saving pickup point…', 'yandex-delivery-for-woocommerce')
			: preview.phase === 'error'
				? __('Retry calculation', 'yandex-delivery-for-woocommerce')
				: __('Select this pickup point', 'yandex-delivery-for-woocommerce');

		return `<article class="ydwc-map-balloon"><div class="ydwc-map-balloon__body"><h3>${escapeHtml(card.title)}</h3><p>${escapeHtml(card.address)}</p><dl>${details}</dl></div>${quote}<button type="button" data-ydwc-map-confirm="${escapeHtml(point.id)}"${disabled}>${escapeHtml(label)}</button></article>`;
	};

	const objectProperties = (point, preview) => ({
		pointId: point.id,
		hintContent: escapeHtml(point.name),
		balloonContent: balloonHtml(point, preview),
	});

	const showPreview = (pointId, preview) => {
		const point = pointsById.get(String(pointId));
		if (!point || !objectManager) return;
		previewsById.set(point.id, preview);
		objectManager.objects.setObjectProperties?.(point.id, objectProperties(point, preview));
		objectManager.objects.balloon?.open?.(point.id);
	};

	const previewPoint = async (pointId) => {
		const point = pointsById.get(String(pointId));
		if (!point) return;
		if (onPreview === null) {
			await onSelect(point.id);
			return;
		}
		const currentRevision = previewRevision += 1;
		showPreview(point.id, { phase: 'loading' });
		try {
			const value = await onPreview(point);
			if (destroyed || currentRevision !== previewRevision || !pointsById.has(point.id)) return;
			if (!value || value.pickup_point_id !== point.id || typeof value.preview_reference !== 'string') {
				throw new Error('checkout_preview_invalid');
			}
			showPreview(point.id, { phase: 'ready', value });
		} catch (_error) {
			if (!destroyed && currentRevision === previewRevision && pointsById.has(point.id)) {
				showPreview(point.id, { phase: 'error' });
			}
		}
	};

	const confirmFromBalloon = async (event) => {
		const button = event.target?.closest?.('[data-ydwc-map-confirm]');
		if (!button || !container.contains?.(button)) return;
		const pointId = button.dataset.ydwcMapConfirm;
		const preview = previewsById.get(pointId);
		if (preview?.phase === 'error') {
			void previewPoint(pointId);
			return;
		}
		if (preview?.phase !== 'ready') return;
		showPreview(pointId, { ...preview, phase: 'selecting' });
		try {
			await onSelect(pointId, { previewReference: preview.value.preview_reference });
		} catch (_error) {
			showPreview(pointId, { phase: 'error' });
		}
	};
	container.addEventListener?.('click', confirmFromBalloon);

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
			objectManager.objects.balloon?.events?.add?.('autopanbegin', () => {
				balloonAutoPan = true;
			});
			objectManager.objects.balloon?.events?.add?.('autopanend', () => {
				balloonAutoPan = false;
			});
			map.events?.add?.('actionbegin', (event) => {
				const action = event?.get?.('action');
				if (balloonAutoPan && action !== undefined && action !== null) {
					balloonViewportActions.add(action);
				}
			});
			map.events?.add?.('actionbreak', (event) => {
				balloonViewportActions.delete(event?.get?.('action'));
			});
			map.events?.add?.('actionend', (event) => {
				const action = event?.get?.('action');
				const balloonAction = balloonAutoPan || balloonViewportActions.delete(action);
				if (balloonAction) return;
				emitVisibleBounds(true);
			});
		}
		return map;
	};

	const fail = (error, isCurrent) => {
		if (!destroyed && isCurrent()) {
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
		async update(points, selectedPointId = null) {
			if (destroyed) return;
			if (!Array.isArray(points)) {
				throw new TypeError('Map points must be an array.');
			}
			if (points.length === 0) {
				objectManager?.removeAll?.();
				pointsById.clear();
				previewsById.clear();
				container.setAttribute?.('aria-label', sprintf(
					/* translators: %d: number of pickup point locations on the map. */
					_n('Pickup points map, %d location', 'Pickup points map, %d locations', 0, 'yandex-delivery-for-woocommerce'),
					0,
				));
				return;
			}

			const currentRevision = revision += 1;
			try {
				const currentMap = await ensureMap([points[0].lat, points[0].long]);
				if (!currentMap || destroyed || currentRevision !== revision) return;
				objectManager.removeAll();
				pointsById.clear();
				previewsById.clear();
				const features = [];
				for (const point of points) {
					const selected = point.id === selectedPointId;
					pointsById.set(point.id, point);
					features.push({
						type: 'Feature',
						id: point.id,
						geometry: { type: 'Point', coordinates: [point.lat, point.long] },
						properties: objectProperties(point, { phase: 'loading' }),
						options: { preset: selected ? 'islands#redDotIcon' : 'islands#blueDotIcon' },
					});
				}
				objectManager.add({ type: 'FeatureCollection', features });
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
			container.removeEventListener?.('click', confirmFromBalloon);
			map = null;
			objectManager = null;
			balloonAutoPan = false;
			balloonViewportActions.clear();
			pointsById.clear();
			previewsById.clear();
			container.hidden = true;
		},
	});
};
