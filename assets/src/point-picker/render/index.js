import { clusterMarkers } from './markers.js';
import { createPointCardView } from './PointCardView.js';
import { projectSchedule, projectCustomerPointSummary } from '../projection/customer-point.js';
import { __, _n, sprintf } from '../../i18n.js';

/**
 * Render the map, result list and selected-point card from one externally
 * owned picker state. This module deliberately keeps no point array or point
 * objects: every render reads the current state through getState().
 */
export function createPointPickerRenderer({
	root,
	getState,
	selectPoint,
	clusterDistance,
	pointCardView = createPointCardView(),
	showMap = true,
	getListPoints = (points) => points,
} = {}) {
	if (!root || typeof root.replaceChildren !== 'function') {
		throw new TypeError('A DOM root is required.');
	}
	if (typeof getState !== 'function' || typeof selectPoint !== 'function') {
		throw new TypeError('getState and selectPoint callbacks are required.');
	}
	if (typeof getListPoints !== 'function') {
		throw new TypeError('getListPoints must be a function.');
	}
	if (!pointCardView || typeof pointCardView.render !== 'function') {
		throw new TypeError('pointCardView must provide render().');
	}

	function render() {
		const state = getState() || {};
		const points = getPoints(state);
		const selectedId = getSelectedId(state);
		const shell = element('section', { className: 'point-picker-renderer' });
		const map = showMap ? element('div', { className: 'point-picker-map', role: 'region', ariaLabel: __('Pickup points map', 'yandex-delivery-for-woocommerce') }) : null;
		const list = element('ul', { className: 'point-picker-list', ariaLabel: __('Pickup points', 'yandex-delivery-for-woocommerce') });
		const cards = element('div', { className: 'point-picker-cards', role: 'status', ariaLive: 'polite', ariaAtomic: 'true' });
		const sourcePointCount = getSourcePointCount(state, points);
		const resultPending = ['loading', 'retry', 'error'].includes(state?.resultStatus);
		const selectionBusy = isSelectionBusy(state);
		const empty = points.length === 0 && !resultPending
			? element('p', {
				className: 'point-picker-empty',
				role: 'status',
				ariaLive: 'polite',
				ariaAtomic: 'true',
				textContent: sourcePointCount > 0
					? __('No pickup points match the current search or filters.', 'yandex-delivery-for-woocommerce')
					: __('No pickup points found.', 'yandex-delivery-for-woocommerce'),
			})
			: null;

		for (const cluster of showMap ? clusterMarkers(points, { distance: clusterDistance }) : []) {
			if (cluster.points.length === 1) {
				map.append(marker(cluster.points[0], selectedId));
			} else {
				const clusterLabel = sprintf(
					/* translators: %d: number of pickup points in a map cluster. */
					_n('%d pickup point', '%d pickup points', cluster.points.length, 'yandex-delivery-for-woocommerce'),
					cluster.points.length,
				);
				const button = element('button', {
					className: 'point-picker-cluster',
					type: 'button',
					textContent: String(cluster.points.length),
					ariaLabel: clusterLabel,
					disabled: selectionBusy,
				});
				button.dataset.pointIds = cluster.points.map(pointId).join(',');
				button.addEventListener('click', () => choose(cluster.points[0]));
				map.append(button);
			}
		}

		for (const point of getListPoints(points)) {
			const entry = element('li', { className: 'point-picker-list-entry' });
			const summary = projectCustomerPointSummary(point);
			const details = [
				/* translators: %s: human-readable pickup point type. */
				sprintf(__('Type: %s', 'yandex-delivery-for-woocommerce'), summary.type),
			];
			if (point?.schedule) {
				const schedule = projectSchedule(point);
				/* translators: %s: pickup point opening hours. */
				details.push(sprintf(__('Opening hours: %s', 'yandex-delivery-for-woocommerce'), schedule.hours));
			}
			const item = element('button', {
				className: 'point-picker-list-item',
				type: 'button',
				ariaLabel: pointAccessibleLabel(point),
				ariaPressed: String(pointId(point) === selectedId),
				disabled: selectionBusy,
			});
			item.dataset.pointId = pointId(point);
			const row = [textElement(
				'span',
				summary.address !== '' ? summary.address : summary.title,
				'point-picker-list-item__address',
			)];
			row.push(textElement('span', details.join(' · '), 'point-picker-list-item__meta'));
			item.append(...row);
			item.addEventListener('click', () => choose(point));
			entry.append(item);
			list.append(entry);
		}

		const canonicalSelected = state.selectedPoint;
		const selectedPoint = points.find((point) => pointId(point) === selectedId)
			|| (canonicalSelected && pointId(canonicalSelected) === selectedId ? canonicalSelected : null);
		if (selectedPoint) {
			if (!points.some((point) => pointId(point) === selectedId)) {
				cards.append(element('p', {
					className: 'point-picker-selected-filter-mismatch',
					textContent: __('Selected pickup point does not match the active filters.', 'yandex-delivery-for-woocommerce'),
				}));
			}
			cards.append(pointCardView.render({ point: selectedPoint, state }));
		}

		if (map) shell.append(map);
		if (empty) shell.append(empty);
		shell.append(list, cards);
		root.replaceChildren(shell);
		return shell;
	}

	function choose(point) {
		if (isSelectionBusy(getState() || {})) return null;
		selectPoint(pointId(point));
		return render();
	}

	function marker(point, selectedId) {
		const button = element('button', {
			className: 'point-picker-marker',
			type: 'button',
			textContent: pointLabel(point),
			ariaPressed: String(pointId(point) === selectedId),
			disabled: isSelectionBusy(getState() || {}),
		});
		button.dataset.pointId = pointId(point);
		button.addEventListener('click', () => choose(point));
		return button;
	}

	return { render };
}

function getPoints(state) {
	const points = Array.isArray(state) ? state : state.points;
	return Array.isArray(points) ? points : [];
}

function getSelectedId(state) {
	const selected = state.selectedPointId ?? state.selectedId ?? state.selectedPoint?.id;
	return selected === undefined || selected === null ? null : String(selected);
}

function pointId(point) {
	const id = point.id ?? point.pointId ?? point.code;
	if (id === undefined || id === null) {
		throw new TypeError('Every pickup point requires an id.');
	}
	return String(id);
}

function pointLabel(point) {
	return String(point.name ?? point.title ?? point.address ?? __('Pickup point', 'yandex-delivery-for-woocommerce'));
}

function pointAccessibleLabel(point) {
	const summary = projectCustomerPointSummary(point);
	const details = [
		summary.address !== '' ? summary.address : summary.title,
		/* translators: %s: human-readable pickup point type. */
		sprintf(__('Type: %s', 'yandex-delivery-for-woocommerce'), summary.type),
	];
	if (point?.schedule) {
		const schedule = projectSchedule(point);
		/* translators: %s: pickup point opening hours. */
		details.push(sprintf(__('Opening hours: %s', 'yandex-delivery-for-woocommerce'), schedule.hours));
	}
	return details.filter(Boolean).join(', ');
}

function isSelectionBusy(state) {
	return state?.selectionStatus === 'selecting';
}

function getSourcePointCount(state, points) {
	if (Number.isSafeInteger(state?.sourcePointCount) && state.sourcePointCount >= 0) {
		return state.sourcePointCount;
	}
	return points.length;
}

function element(name, properties = {}) {
	const node = document.createElement(name);
	Object.assign(node, properties);
	return node;
}

function textElement(name, text, className) {
	const node = element(name, { textContent: text });
	if (className) node.className = className;
	return node;
}

export { clusterMarkers } from './markers.js';
export { createPointCardView } from './PointCardView.js';
