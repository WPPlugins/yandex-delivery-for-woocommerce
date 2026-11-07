/**
 * Builds the selected-point card from the current externally-owned picker
 * state. The view deliberately retains neither the state nor a point model.
 */
export function createPointCardView({ project } = {}) {
	if (project !== undefined && typeof project !== 'function') {
		throw new TypeError('project must be a function.');
	}

	return {
		render({ point, state } = {}) {
			const model = project
				? validateModel(project({ point, state }))
				: defaultModel(point);
			return renderModel(model, point);
		},
	};
}

function defaultModel(point) {
	return {
		title: pointLabel(point),
		address: point?.address,
		details: [],
	};
}

function validateModel(model) {
	if (!model || typeof model !== 'object' || Array.isArray(model)) {
		throw new TypeError('project must return a point card model.');
	}

	const allowed = new Set(['title', 'address', 'ariaLabel', 'details']);
	for (const key of Object.keys(model)) {
		if (!allowed.has(key)) {
			throw new TypeError(`Unsupported point card model field: ${key}.`);
		}
	}

	if (!Object.hasOwn(model, 'title') || typeof model.title !== 'string') {
		throw new TypeError('Point card model title must be an own string.');
	}
	if (!Object.hasOwn(model, 'address') || typeof model.address !== 'string') {
		throw new TypeError('Point card model address must be an own string.');
	}

	const closedModel = { title: model.title, address: model.address, details: [] };
	for (const key of ['ariaLabel']) {
		if (!Object.hasOwn(model, key)) {
			continue;
		}
		if (model[key] !== undefined && model[key] !== null && typeof model[key] !== 'string') {
			throw new TypeError(`Point card model ${key} must be a string when present.`);
		}
		closedModel[key] = model[key];
	}
	if (Object.hasOwn(model, 'details')) {
		if (!Array.isArray(model.details) || model.details.some((detail) => !detail || typeof detail !== 'object'
			|| Array.isArray(detail) || Object.keys(detail).length !== 2
			|| typeof detail.label !== 'string' || typeof detail.value !== 'string')) {
			throw new TypeError('Point card model details must contain exact label/value strings.');
		}
		closedModel.details = model.details.map(({ label, value }) => ({ label, value }));
	}

	return closedModel;
}

function renderModel(model, point) {
	const card = document.createElement('article');
	card.setAttribute('class', 'point-picker-card');
	card.setAttribute('data-point-id', pointId(point));
	if (model.ariaLabel) {
		card.setAttribute('aria-label', model.ariaLabel);
	}

	card.append(textElement('h3', model.title));
	if (model.address) {
		card.append(textElement('p', model.address, 'point-picker-card-address'));
	}
	if (model.details.length > 0) {
		const details = document.createElement('dl');
		details.setAttribute('class', 'point-picker-card-details');
		for (const detail of model.details) {
			const row = document.createElement('div');
			row.setAttribute('class', 'point-picker-card-detail');
			row.append(
				textElement('dt', detail.label, 'point-picker-card-detail-label'),
				textElement('dd', detail.value, 'point-picker-card-detail-value'),
			);
			details.append(row);
		}
		card.append(details);
	}
	return card;
}

function textElement(name, text, className) {
	const node = document.createElement(name);
	if (className) {
		node.setAttribute('class', className);
	}
	node.textContent = text;
	return node;
}

function pointId(point) {
	const id = point?.id ?? point?.pointId ?? point?.code;
	if (id === undefined || id === null) {
		throw new TypeError('Every pickup point requires an id.');
	}
	return String(id);
}

function pointLabel(point) {
	return String(point?.name ?? point?.title ?? point?.address ?? pointId(point));
}
