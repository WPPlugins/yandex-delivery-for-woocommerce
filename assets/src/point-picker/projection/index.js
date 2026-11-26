import { createPointPickerRenderer } from '../render/index.js';
import { createPointCardView } from '../render/PointCardView.js';
import { projectCustomerPointCard } from './customer-point.js';
import { __, _n, sprintf } from '../../i18n.js';

const defaultLabels = () => Object.freeze({
	choose: __('Choose a pickup point', 'yandex-delivery-for-woocommerce'),
	searchRegion: __('Search and filter pickup points', 'yandex-delivery-for-woocommerce'),
	search: __('Search pickup points', 'yandex-delivery-for-woocommerce'),
	filters: __('Pickup point filters', 'yandex-delivery-for-woocommerce'),
	clear: __('Clear search and filters', 'yandex-delivery-for-woocommerce'),
	clearAria: __('Clear pickup point search and filters', 'yandex-delivery-for-woocommerce'),
	closeAria: __('Close pickup point picker', 'yandex-delivery-for-woocommerce'),
	results: __('Pickup points', 'yandex-delivery-for-woocommerce'),
});

/**
 * Add search, filters and accessible picker actions around the public renderer.
 * Point data and selection remain owned by getState()/selectPoint().
 */
export function createPointPickerProjection({
	root,
	getState,
	selectPoint,
	filters = [],
	filterPanelId = null,
	labels = {},
	searchText = defaultSearchText,
	matchesSearch = (text, query) => text.includes(query),
	clusterDistance,
	onClose = () => {},
	returnFocusTo,
	getViewportWidth = () => root.clientWidth,
	showMap = true,
	dialogSemantics = true,
	showClose = true,
	showResults = true,
	listPageSize = null,
	getResultStatus = () => 'ready',
	onProjectionChange = () => {},
	onFilterChange = () => {},
} = {}) {
	if (!root || typeof root.replaceChildren !== 'function') {
		throw new TypeError('A DOM root is required.');
	}
	if (typeof getState !== 'function' || typeof selectPoint !== 'function') {
		throw new TypeError('getState and selectPoint callbacks are required.');
	}
	if (typeof searchText !== 'function') {
		throw new TypeError('searchText must be a function.');
	}
	if (listPageSize !== null && (!Number.isSafeInteger(listPageSize) || listPageSize < 1)) {
		throw new TypeError('List page size must be a positive integer or null.');
	}
	if (typeof onClose !== 'function') {
		throw new TypeError('onClose must be a function.');
	}
	if (typeof getViewportWidth !== 'function') {
		throw new TypeError('getViewportWidth must be a function.');
	}
	if (typeof getResultStatus !== 'function') {
		throw new TypeError('getResultStatus must be a function.');
	}
	if (typeof onProjectionChange !== 'function') {
		throw new TypeError('onProjectionChange must be a function.');
	}
	if (typeof onFilterChange !== 'function') {
		throw new TypeError('onFilterChange must be a function.');
	}
	if (typeof dialogSemantics !== 'boolean' || typeof showClose !== 'boolean' || typeof showResults !== 'boolean') {
		throw new TypeError('Projection dialog options must be booleans.');
	}
	const text = Object.freeze({ ...defaultLabels(), ...labels });

	let supportedFilters = validateFilters(filters);
	const activeFilters = new Set();
	let query = '';
	let page = 0;

	const shellProperties = {
		className: 'point-picker-projection',
		tabIndex: -1,
	};
	if (dialogSemantics) {
		Object.assign(shellProperties, {
			role: 'dialog',
			ariaLabel: text.choose,
			ariaModal: 'false',
		});
	}
	const shell = element('section', shellProperties);
	const toolbar = element('div', {
		className: 'point-picker-projection__toolbar',
		role: 'search',
		ariaLabel: text.searchRegion,
	});
	const search = element('input', {
		className: 'point-picker-projection__search',
		type: 'search',
		ariaLabel: text.search,
		placeholder: text.search,
	});
	const filterGroup = element('div', {
		className: 'point-picker-projection__filters',
		role: 'group',
		ariaLabel: text.filters,
	});
	const clearFilters = element('button', {
		className: 'point-picker-projection__clear-filters',
		type: 'button',
		textContent: text.clear,
		ariaLabel: text.clearAria,
	});
	clearFilters.hidden = true;
	const filterButtons = new Map();
	const filterToggle = filterPanelId && element('button', {
		type: 'button',
		className: 'point-picker-projection__filter-toggle',
	});
	let filtersOpen = false;
	if (filterToggle) {
		filterGroup.id = filterPanelId;
		filterGroup.classList.add('point-picker-projection__checklist');
		filterToggle.setAttribute('aria-controls', filterPanelId);
		filterToggle.addEventListener('click', () => {
			filtersOpen = !filtersOpen;
			updateFilterControls();
		});
	}
	const close = element('button', {
		className: 'point-picker-projection__close',
		type: 'button',
		textContent: __('Close', 'yandex-delivery-for-woocommerce'),
		ariaLabel: text.closeAria,
	});
	const results = element('div', {
		className: 'point-picker-projection__results',
		role: 'region',
		ariaLabel: text.results,
	});
	results.hidden = !showResults;
	const pagination = element('div', {
		className: 'point-picker-projection__pagination',
		role: 'group',
		ariaLabel: text.results,
	});
	pagination.hidden = true;
	const previous = element('button', {
		type: 'button',
		textContent: __('Previous page', 'yandex-delivery-for-woocommerce'),
	});
	const next = element('button', {
		type: 'button',
		textContent: __('Next page', 'yandex-delivery-for-woocommerce'),
	});
	const pageStatus = element('span', { role: 'status', ariaLive: 'polite', ariaAtomic: 'true' });
	pagination.append(previous, pageStatus, next);
	previous.addEventListener('click', () => {
		page = Math.max(0, page - 1);
		renderResults();
	});
	next.addEventListener('click', () => {
		page += 1;
		renderResults();
	});

	search.addEventListener('input', () => {
		query = search.value;
		page = 0;
		renderResults();
	});

	function renderFilterButtons() {
		filterGroup.replaceChildren();
		filterButtons.clear();
		filterGroup.hidden = supportedFilters.length === 0;
		const grouped = new Map();
		for (const filter of supportedFilters) {
			const filters = grouped.get(filter.group) || [];
			filters.push(filter);
			grouped.set(filter.group, filters);
		}
		const createFilterButton = (filter, siblings) => {
			if (filterToggle) {
				const label = element('label', { className: 'point-picker-projection__choice' });
				const input = element('input', { type: 'checkbox' });
				input.dataset.filterId = filter.id;
				filterButtons.set(filter.id, input);
				input.addEventListener('change', () => {
					if (siblings.length > 1) {
						// Store only restrictions. Checking every option clears this group.
						const chosen = siblings.filter(({ id }) => filterButtons.get(id).checked);
						if (chosen.length) {
							for (const { id } of siblings) activeFilters.delete(id);
							if (chosen.length < siblings.length) {
								for (const { id } of chosen) activeFilters.add(id);
							}
						}
					} else if (input.checked) activeFilters.add(filter.id);
					else activeFilters.delete(filter.id);
					page = 0;
					onFilterChange(Object.freeze([...activeFilters]));
					renderResults();
				});
				label.append(input, filter.shortLabel);
				return label;
			}
			const button = element('button', {
				className: 'point-picker-projection__filter',
				type: 'button',
				textContent: filter.shortLabel,
				ariaLabel: filter.label,
				ariaPressed: String(activeFilters.has(filter.id)),
			});
			button.dataset.filterId = filter.id;
			filterButtons.set(filter.id, button);
			button.addEventListener('click', () => {
				page = 0;
				if (activeFilters.has(filter.id)) activeFilters.delete(filter.id);
				else activeFilters.add(filter.id);
				button.setAttribute('aria-pressed', String(activeFilters.has(filter.id)));
				onFilterChange(Object.freeze([...activeFilters]));
				renderResults();
			});
			return button;
		};
		for (const [groupId, filters] of grouped) {
			if (filters.length === 1 && filters[0].groupLabel === '') {
				filterGroup.append(createFilterButton(filters[0], filters));
				continue;
			}
			const set = element('div', {
				className: 'point-picker-projection__filter-set',
				role: 'group',
				ariaLabel: filters[0].groupLabel || filters[0].label,
			});
			set.dataset.filterGroup = groupId;
			if (filterToggle) {
				set.append(element('strong', { textContent: filters[0].groupLabel }));
			}
			set.append(...filters.map((filter) => createFilterButton(filter, filters)));
			filterGroup.append(set);
		}
	}
	renderFilterButtons();

	function updateFilterControls() {
		clearFilters.hidden = query.trim() === '' && (activeFilters.size === 0 || (filterToggle && !filtersOpen));
		if (!filterToggle) return;
		filterToggle.hidden = supportedFilters.length === 0;
		filterToggle.setAttribute('aria-expanded', String(filtersOpen));
		const label = __('Filters', 'yandex-delivery-for-woocommerce');
		filterToggle.textContent = activeFilters.size ? `${label} · ${activeFilters.size}` : label;
		filterGroup.hidden = filterToggle.hidden || !filtersOpen;
		for (const filter of supportedFilters) {
			const siblings = supportedFilters.filter(({ group }) => group === filter.group);
			const unrestricted = siblings.length > 1 && !siblings.some(({ id }) => activeFilters.has(id));
			filterButtons.get(filter.id).checked = unrestricted || activeFilters.has(filter.id);
		}
	}
	clearFilters.addEventListener('click', () => {
		page = 0;
		query = '';
		search.value = '';
		activeFilters.clear();
		if (!filterToggle) for (const button of filterButtons.values()) button.setAttribute('aria-pressed', 'false');
		onFilterChange(Object.freeze([]));
		renderResults();
	});

	function closePicker() {
		onClose();
		const focusTarget = typeof returnFocusTo === 'function' ? returnFocusTo() : returnFocusTo;
		if (focusTarget && typeof focusTarget.focus === 'function') {
			focusTarget.focus();
		}
	}

	if (showClose) close.addEventListener('click', closePicker);
	shell.addEventListener('keydown', (event) => {
		if (dialogSemantics && event.key === 'Escape') {
			event.preventDefault();
			closePicker();
		}
	});

	if (filterToggle) {
		const row = element('div', { className: 'point-picker-projection__search-row' });
		row.append(search, filterToggle);
		toolbar.append(row, filterGroup, clearFilters);
		updateFilterControls();
	} else toolbar.append(search, filterGroup, clearFilters);
	if (showClose) toolbar.append(close);
	shell.append(toolbar, results, pagination);
	root.replaceChildren(shell);

	const pointCardView = createPointCardView({
		project: ({ point }) => projectCustomerPointCard(point),
	});
	const projectState = () => {
		const source = getState();
		const sourcePoints = Array.isArray(source) ? source : source?.points;
		const projected = projectPointState(source, {
			query,
			filters: supportedFilters.filter(({ id }) => activeFilters.has(id)),
			searchText,
			matchesSearch,
		});
		Object.defineProperty(projected, 'sourcePointCount', {
			value: Array.isArray(sourcePoints) ? sourcePoints.length : 0,
			enumerable: false,
			configurable: true,
		});
		Object.defineProperty(projected, 'resultStatus', {
			value: String(getResultStatus()),
			enumerable: false,
			configurable: true,
		});
		return projected;
	};
	const renderer = createPointPickerRenderer({
		root: results,
		getState: () => projectedState,
		selectPoint: (pointId) => {
			const result = selectPoint(pointId);
			projectedState = projectState();
			return result;
		},
		clusterDistance,
		pointCardView,
		showMap,
		getListPoints: (points) => listPageSize === null
			? points : points.slice(page * listPageSize, (page + 1) * listPageSize),
	});
	let projectedState = getState();

	function renderResults() {
		shell.dataset.layout = pointPickerLayout(getViewportWidth());
		updateFilterControls();
		projectedState = projectState();
		const points = Array.isArray(projectedState) ? projectedState : projectedState.points;
		const pageCount = listPageSize === null ? 1 : Math.max(1, Math.ceil(points.length / listPageSize));
		page = Math.min(page, pageCount - 1);
		pagination.hidden = results.hidden || pageCount <= 1;
		const busy = projectedState.selectionStatus === 'selecting';
		previous.disabled = busy || page === 0;
		next.disabled = busy || page === pageCount - 1;
		pageStatus.textContent = `${page + 1} / ${pageCount}`;
		const rendered = results.hidden ? projectedState : renderer.render();
		onProjectionChange(projectedState);
		return rendered;
	}

	return {
		render: renderResults,
		collapseFilters() {
			filtersOpen = false;
			updateFilterControls();
		},
		focusSearch() {
			search.focus();
		},
		close: closePicker,
		setSearch(nextQuery = '') {
			page = 0;
			query = String(nextQuery);
			search.value = query;
			return renderResults();
		},
		setFilters(filterIds = []) {
			page = 0;
			const requested = new Set(Array.from(filterIds, String));
			for (const filter of supportedFilters) {
				const active = requested.has(filter.id);
				if (active) {
					activeFilters.add(filter.id);
				} else {
					activeFilters.delete(filter.id);
				}
			}
			if (!filterToggle) for (const [filterId, button] of filterButtons) {
				button.setAttribute('aria-pressed', String(activeFilters.has(filterId)));
			}
			onFilterChange(Object.freeze([...activeFilters]));
			return renderResults();
		},
		setAvailableFilters(nextFilters = []) {
			supportedFilters = validateFilters(nextFilters);
			const ids = new Set(supportedFilters.map(({ id }) => id));
			for (const active of activeFilters) {
				if (!ids.has(active)) activeFilters.delete(active);
			}
			renderFilterButtons();
			return renderResults();
		},
		setResultsVisible(visible) {
			results.hidden = !visible;
			return renderResults();
		},
	};
}

/** Public responsive breakpoint used by the projection wrapper. */
export function pointPickerLayout(width) {
	if (!Number.isFinite(width) || width < 0) {
		throw new TypeError('Viewport width must be a non-negative finite number.');
	}
	return width <= 640 ? 'narrow' : 'wide';
}

/** Return a filtered state copy while preserving every non-point field. */
export function projectPointState(state, {
	query = '', filters = [], searchText = defaultSearchText,
	matchesSearch = (text, query) => text.includes(query),
} = {}) {
	const sourcePoints = Array.isArray(state) ? state : state?.points;
	const points = Array.isArray(sourcePoints) ? sourcePoints : [];
	const normalizedQuery = normalize(query);
	const groupedFilters = groupFilters(filters);
	const projectedPoints = points.filter((point) => {
		if (normalizedQuery && !matchesSearch(normalize(searchText(point)), normalizedQuery)) {
			return false;
		}
		return [...groupedFilters.values()].every((group) => group.some(({ matches }) => matches(point)));
	});

	return Array.isArray(state)
		? copyArrayMetadata(projectedPoints, state)
		: { ...(state || {}), points: projectedPoints };
}

/** Format, but never calculate, server-supplied adjusted quote evidence. */
export function formatQuoteSnapshot(quote) {
	const minorUnits = quote?.adjusted_price_minor_units;
	const currency = quote?.currency;
	const days = quote?.estimated_delivery_days;
	if (!Number.isSafeInteger(minorUnits) || minorUnits < 0) {
		throw new TypeError('adjusted_price_minor_units must be a non-negative safe integer.');
	}
	if (typeof currency !== 'string' || !/^[A-Z]{3}$/.test(currency)) {
		throw new TypeError('currency must be a three-letter uppercase code.');
	}
	if (days !== null && days !== undefined && (!Number.isSafeInteger(days) || days < 0)) {
		throw new TypeError('estimated_delivery_days must be a non-negative safe integer or null.');
	}

	const major = Math.floor(minorUnits / 100);
	const minor = String(minorUnits % 100).padStart(2, '0');
	const model = { priceText: `${major}.${minor} ${currency}` };
	if (days !== null && days !== undefined) {
		model.estimateText = sprintf(
			/* translators: %d: estimated number of delivery days. */
			_n('Estimated delivery: %d day', 'Estimated delivery: %d days', days, 'yandex-delivery-for-woocommerce'),
			days,
		);
	}
	return model;
}

function validateFilters(filters) {
	if (!Array.isArray(filters)) {
		throw new TypeError('filters must be an array.');
	}
	const ids = new Set();
	return filters.map((filter) => {
		if (!filter || typeof filter !== 'object' || typeof filter.matches !== 'function') {
			throw new TypeError('Every filter requires a matches function.');
		}
		const id = String(filter.id ?? '');
		const label = String(filter.label ?? '');
		const shortLabel = String(filter.shortLabel ?? label);
		const groupLabel = filter.groupLabel === undefined || filter.groupLabel === null
			? ''
			: String(filter.groupLabel);
		if (!id || !label || !shortLabel || ids.has(id)) {
			throw new TypeError('Every filter requires a unique id and label.');
		}
		ids.add(id);
		const group = filter.group === undefined || filter.group === null ? id : String(filter.group);
		if (!group) throw new TypeError('Filter group must be non-empty when present.');
		return {
			id,
			group,
			label,
			shortLabel,
			groupLabel,
			matches: filter.matches,
		};
	});
}

function groupFilters(filters) {
	const groups = new Map();
	filters.forEach((filter, index) => {
		if (!filter || typeof filter.matches !== 'function') {
			throw new TypeError('Every filter requires a matches function.');
		}
		const groupId = filter.group === undefined || filter.group === null
			? `__filter:${index}`
			: String(filter.group);
		const group = groups.get(groupId) || [];
		group.push(filter);
		groups.set(groupId, group);
	});
	return groups;
}

function defaultSearchText(point) {
	return [point?.name, point?.title, point?.full_address, point?.address]
		.filter((value) => value !== undefined && value !== null)
		.join(' ');
}

function normalize(value) {
	return String(value).trim().toLocaleLowerCase();
}

function copyArrayMetadata(projectedPoints, source) {
	for (const key of Reflect.ownKeys(source)) {
		if (key === 'length' || isArrayIndex(key)) {
			continue;
		}
		Object.defineProperty(projectedPoints, key, Object.getOwnPropertyDescriptor(source, key));
	}
	return projectedPoints;
}

function isArrayIndex(key) {
	if (typeof key !== 'string') {
		return false;
	}
	const index = Number(key);
	return Number.isInteger(index)
		&& index >= 0
		&& index < 4294967295
		&& String(index) === key;
}

function element(name, properties = {}) {
	const node = document.createElement(name);
	Object.assign(node, properties);
	return node;
}
