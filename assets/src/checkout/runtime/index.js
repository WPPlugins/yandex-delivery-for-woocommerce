import { createPickupPointRestSource } from '../../point-picker/index.js';
import { mountCheckoutPicker } from './checkout-picker.js';
import { createClassicCheckoutAdapter } from '../classic/classic-checkout.js';
import { renderClassicCheckoutGroup } from '../classic/group-view.js';
import { createBlocksCheckoutAdapter } from '../blocks/index.js';
import {
  blocksCheckoutGroup,
  blocksCheckoutMounts,
  registerBlocksCheckoutSlot,
  validateCheckoutGroup,
} from '../blocks/public-slot.js';
import { __ } from '../../i18n.js';
import { createLatestMutationRunner, createMutationRevisionTracker } from './mutation-revision.js';
import { checkoutLocation, estimateNearbyPickup } from './initial-pickup-estimate.js';
import '../../point-picker/browser-view.css';
import './checkout.css';

const exactAllowedKeys = (value, required, optional = []) => value && typeof value === 'object'
  && required.every((key) => Object.prototype.hasOwnProperty.call(value, key))
  && Object.keys(value).every((key) => required.includes(key) || optional.includes(key));
const id = (value) => typeof value === 'string' && value.trim() !== '';

const validateConfig = (value) => {
  const required = [
    'schema_version', 'checkout_surface', 'classic_selection_endpoint', 'classic_nonce',
    'pickup_search_endpoint', 'store_extensions_endpoint', 'store_nonce',
  ];
  const optional = ['maps_browser_key', 'group'];
  if (!exactAllowedKeys(value, required, optional) || value.schema_version !== 1
    || !['classic', 'blocks'].includes(value.checkout_surface)
    || !id(value.classic_selection_endpoint) || !id(value.classic_nonce) || !id(value.pickup_search_endpoint)
    || !id(value.store_extensions_endpoint) || !id(value.store_nonce)
    || !Object.prototype.hasOwnProperty.call(value, 'group')
    || (value.maps_browser_key !== undefined && typeof value.maps_browser_key !== 'string')) {
    throw new TypeError('Invalid checkout runtime configuration.');
  }
  const normalized = {
    ...value,
    maps_browser_key: value.maps_browser_key || '',
  };
  normalized.group = value.group === null ? null : validateCheckoutGroup(value.group);
  return Object.freeze(normalized);
};

const mutation = (operation, checkoutPackage, pickupPointId, groupRevision, requestRevision, previewReference) => {
  const payload = {
    schema_version: 1,
    operation,
    package_key: checkoutPackage.package_key,
    shipping_method_instance_id: checkoutPackage.shipping_method_instance_id,
    selected_rate_id: checkoutPackage.selected_rate_id,
		group_revision: groupRevision,
		request_revision: requestRevision,
  };
  if (['estimate', 'preview', 'select'].includes(operation)) payload.pickup_point_id = pickupPointId;
  if (operation === 'select' && previewReference) payload.preview_reference = previewReference;
  return payload;
};

const json = async (response) => {
  const payload = await response.json();
  if (!response.ok) throw new Error(payload?.error?.code || 'checkout_selection_failed');
  return payload;
};

// Fragment remounts share revision allocation, but keep response freshness local to each endpoint.
const mutationRevisions = createMutationRevisionTracker();

const classicEndpoint = (url, nonce, checkoutPackage, groupRevision, fetchImpl) => {
	const mutations = createLatestMutationRunner(mutationRevisions);
	const previews = createLatestMutationRunner(mutationRevisions);
  const send = async (operation, pickupPointId, previewReference) => {
		const runner = operation === 'preview' ? previews : mutations;
		const { revision: requestRevision, value: response } = await runner.run(
			(revision) => fetchImpl(url, {
				method: 'POST', credentials: 'same-origin',
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify(mutation(
					operation,
					checkoutPackage,
					pickupPointId,
					groupRevision,
					revision,
					previewReference,
				)),
			}).then(json),
		);
		if (response?.request_revision !== requestRevision || response?.group_revision !== groupRevision) {
			throw new Error('checkout_selection_failed');
		}
		return response;
	};
  return Object.freeze({
    estimate: ({ pickupPointId }) => send('estimate', pickupPointId),
    preview: ({ pickupPointId }) => send('preview', pickupPointId),
    select: ({ pickupPointId, previewReference }) => send('select', pickupPointId, previewReference),
    read: () => send('read'),
    reset: () => send('reset'),
  });
};


const storeExtensionState = () => {
	const selector = globalThis.wp?.data?.select?.('wc/store/cart');
	const cart = selector?.getCartData?.();
	return cart?.extensions?.['yandex-delivery'] || null;
};

const isPendingSelectedRate = (rate) => rate?.selected === true
	&& /^yandex_delivery_(?:courier|pickup):(?:0|[1-9][0-9]*)$/.test(rate.rate_id || '')
	&& (rate.price === '' || (Array.isArray(rate.meta_data)
	&& rate.meta_data.some((entry) => entry?.value === 'yes' && [
		'_ydwc_pickup_selection_required',
		'_ydwc_courier_address_required',
	].includes(entry?.key))));

const projectBlocksPendingShippingTotal = (documentRef, blocks) => {
	const cart = blocks ? globalThis.wp?.data?.select?.('wc/store/cart')?.getCartData?.() : null;
	const packages = cart?.shippingRates || cart?.shipping_rates;
	const pending = Array.isArray(packages) && packages.some(
		(pack) => {
			const rates = pack?.shipping_rates || pack?.shippingRates;
			return Array.isArray(rates) && rates.some(isPendingSelectedRate);
		},
	);
	if (pending) documentRef.documentElement.dataset.ydwcPendingShippingTotal = '1';
	else delete documentRef.documentElement.dataset.ydwcPendingShippingTotal;
};

const storeEndpoint = (checkoutPackage, groupRevision, extensionCartUpdate) => {
	const mutations = createLatestMutationRunner(mutationRevisions);
  const send = async (operation, pickupPointId, previewReference) => {
		const { revision: requestRevision, value: response } = await mutations.run(
			(revision) => extensionCartUpdate({
				namespace: 'yandex-delivery',
				data: mutation(
					operation,
					checkoutPackage,
					pickupPointId,
					groupRevision,
					revision,
					previewReference,
				),
			}),
		);
		const extension = response?.extensions?.['yandex-delivery'] || storeExtensionState();
		if (!extension || !extension.mutation || !Object.prototype.hasOwnProperty.call(extension, 'group')) {
			throw new Error('checkout_selection_failed');
		}
		if (extension.mutation.request_revision !== requestRevision
			|| extension.mutation.group_revision !== groupRevision) {
			throw new Error('checkout_selection_failed');
		}
		return { ...extension.mutation, group: extension.group };
  };
  return Object.freeze({
    estimate: ({ pickupPointId }) => send('estimate', pickupPointId),
    preview: ({ pickupPointId }) => send('preview', pickupPointId),
    select: ({ pickupPointId, previewReference }) => send('select', pickupPointId, previewReference),
    read: () => send('read'),
    reset: () => send('reset'),
  });
};

const mounted = new Map();
const refreshClassicCheckout = (documentRef, jquery) => {
	jquery(documentRef.body).trigger('update_checkout');
};

const cleanupDetached = () => {
	for (const [root, entry] of mounted) {
		if (!root.isConnected) {
			entry.destroy(); mounted.delete(root);
		}
	}
};

const blockGroup = (config) => {
	const current = storeExtensionState();
	return blocksCheckoutGroup(current ? { 'yandex-delivery': current } : null, config);
};

const estimateRequests = new Map();
const customerAddress = (documentRef, blocks) => {
  if (blocks) {
    const cart = globalThis.wp?.data?.select?.('wc/store/cart')?.getCartData?.();
    const address = cart?.shippingAddress || cart?.shipping_address || {};
    if (!address.city && !address.address_1 && !address.address1 && !address.postcode) return '';
    return [address.country === 'RU' ? 'Россия' : address.country, address.state, address.city,
      address.address_1 || address.address1, address.postcode].filter(Boolean).join(', ');
  }
  const prefix = documentRef.querySelector('#ship-to-different-address-checkbox')?.checked ? 'shipping' : 'billing';
  if (!['city', 'address_1', 'postcode'].some((field) => documentRef.querySelector(`[name="${prefix}_${field}"]`)?.value)) return '';
  return ['country', 'state', 'city', 'address_1', 'postcode'].map((field) => {
    const value = documentRef.querySelector(`[name="${prefix}_${field}"]`)?.value;
    return field === 'country' && value === 'RU' ? 'Россия' : value;
  }).filter(Boolean).join(', ');
};

const startPickupEstimate = (config, group, documentRef, fetchImpl) => {
  const pickup = group?.pickup_estimate;
  if (!pickup) return;
  const blocks = config.checkout_surface === 'blocks';
  const address = customerAddress(documentRef, blocks);
  const gateway = blocks
    ? globalThis.wp?.data?.select?.('wc/store/payment')?.getActivePaymentMethod?.()
    : documentRef.querySelector('input[name="payment_method"]:checked')?.value;
  const key = `${group.fingerprint}:${pickup.pickup_search_identity}:${gateway || ''}:${address}`;
  if (estimateRequests.has(key)) return;
  const extensionCartUpdate = globalThis.wc?.blocksCheckout?.extensionCartUpdate;
  if (blocks && typeof extensionCartUpdate !== 'function') return;
  const endpoint = blocks
    ? storeEndpoint(pickup, group.fingerprint, extensionCartUpdate)
    : classicEndpoint(config.classic_selection_endpoint, config.classic_nonce, pickup, group.fingerprint, fetchImpl);
  const source = createPickupPointRestSource(config.pickup_search_endpoint, {
    fetchImpl, origin: globalThis.location.origin, groupIdentity: pickup.pickup_search_identity,
    checkoutAuth: blocks
      ? { channel: 'store-api', nonce: config.store_nonce, wpNonce: config.classic_nonce }
      : { channel: 'classic', nonce: config.classic_nonce },
  });
  const current = () => {
    const latest = blocks ? blockGroup(config) : classicMounts(documentRef)[0]?.checkoutGroup;
    return latest?.fingerprint === group.fingerprint && !!latest?.pickup_estimate
      && customerAddress(documentRef, blocks) === address;
  };
  const request = estimateNearbyPickup({
    locate: () => checkoutLocation(address, config.maps_browser_key, documentRef),
    search: (bounds) => source.search(bounds),
    quote: (pickupPointId) => endpoint.estimate({ pickupPointId }),
    isCurrent: current,
  }).then((result) => {
    if (result && !blocks) {
      const jquery = documentRef.defaultView?.jQuery || globalThis.jQuery;
      if (typeof jquery === 'function') refreshClassicCheckout(documentRef, jquery);
    }
  }).catch(() => { /* Exact selection remains available when no estimate can be obtained. */ });
  estimateRequests.set(key, request);
};

const projectPendingPickupPrice = (documentRef, group, blocks) => {
  if (!blocks) return;
  const pending = !!group?.pickup_estimate;
  const message = __('Choose a pickup point for the exact price', 'yandex-delivery-for-woocommerce');
  for (const input of documentRef.querySelectorAll('input[type="radio"][value^="yandex_delivery_pickup:"]')) {
    const price = input.closest('label')?.querySelector('.wc-block-components-radio-control__secondary-label');
    if (pending && price && price.textContent !== message) price.textContent = message;
    if (pending && input.checked) documentRef.documentElement.dataset.ydwcPendingShippingTotal = '1';
  }
};

const groupMountSignature = (group) => JSON.stringify({
	fingerprint: group.fingerprint,
	leg_count: group.leg_count,
	pickup: group.pickup,
	shipments: group.shipments,
});

const renderCheckoutGroup = (root, nextGroup) => {
	const current = validateCheckoutGroup(nextGroup);
	if (current.fingerprint !== root.dataset.ydwcGroupFingerprint) return;
	if (root.dataset.ydwcClassicGroup === '1') {
		const encoded = JSON.stringify(current);
		if (root.dataset.ydwcGroupJson !== encoded) root.dataset.ydwcGroupJson = encoded;
	}
	const price = root.querySelector('[data-ydwc-aggregate-price]');
	const eta = root.querySelector('[data-ydwc-aggregate-eta]');
	if (current.aggregate && price && eta) {
		if (price.textContent !== current.aggregate.price_label) price.textContent = current.aggregate.price_label;
		if (eta.textContent !== current.aggregate.eta_label) eta.textContent = current.aggregate.eta_label;
	}
};

const classicMounts = (documentRef) => {
  const roots = [...documentRef.querySelectorAll('.ydwc-checkout-mount[data-ydwc-classic-group="1"]')];
  if (roots.length > 1) throw new TypeError('Classic checkout delivery group root is duplicated.');
  return roots.map((root) => {
	let checkoutGroup;
	try {
		checkoutGroup = validateCheckoutGroup(JSON.parse(root.dataset.ydwcGroupJson || 'null'));
	} catch (_error) {
		throw new TypeError('Invalid Classic checkout delivery group.');
	}
	return { root, checkoutGroup, checkoutPackage: checkoutGroup.pickup };
  });
};

export function mountCheckout(rawConfig = globalThis.ydwcCheckout, { documentRef = document, fetchImpl = fetch } = {}) {
  const config = validateConfig(rawConfig);
	const blocks = config.checkout_surface === 'blocks';
	projectBlocksPendingShippingTotal(documentRef, blocks);
	cleanupDetached();
	const group = blocks ? blockGroup(config) : config.group;
	const currentGroup = blocks ? group : classicMounts(documentRef)[0]?.checkoutGroup;
	projectPendingPickupPrice(documentRef, currentGroup, blocks);
	startPickupEstimate(config, currentGroup, documentRef, fetchImpl);
	const mounts = blocks
		? blocksCheckoutMounts(documentRef, group)
		: classicMounts(documentRef);
	return mounts.map(({ root, checkoutPackage, checkoutGroup }, index) => {
		if (!checkoutGroup) return null;
		if (!blocks && root.dataset.ydwcGroupRendered !== checkoutGroup.fingerprint) {
			renderClassicCheckoutGroup(root, checkoutGroup);
		}
		if (!checkoutPackage) {
			const signature = `${blocks ? 'blocks' : 'classic'}:${groupMountSignature(checkoutGroup)}`;
			const previous = mounted.get(root);
			if (previous?.signature === signature) {
				previous.renderGroup(checkoutGroup);
				return null;
			}
			if (previous) previous.destroy();
			const entry = Object.freeze({
				root,
				signature,
				renderGroup: (nextGroup) => renderCheckoutGroup(root, nextGroup),
				destroy: () => {},
			});
			mounted.set(root, entry);
			return entry;
		}
		root.dataset.ydwcPackageKey = checkoutPackage.package_key;
		root.dataset.ydwcShippingMethodInstanceId = checkoutPackage.shipping_method_instance_id;
		root.dataset.ydwcSelectedRateId = checkoutPackage.selected_rate_id;
		root.dataset.ydwcPickupSearchIdentity = checkoutPackage.pickup_search_identity;
		root.dataset.ydwcPackageLabel = checkoutPackage.package_label;
		root.dataset.ydwcMapEnabled = checkoutPackage.map_enabled ? '1' : '0';
		root.dataset.ydwcPickupFiltersEnabled = checkoutPackage.pickup_filters_enabled ? '1' : '0';
		const signature = blocks
			? `blocks:${config.maps_browser_key}:${groupMountSignature(checkoutGroup)}`
			: `classic:${config.maps_browser_key}:${groupMountSignature(checkoutGroup)}`;
		const previous = mounted.get(root);
		if (previous?.signature === signature) {
			previous.renderGroup?.(checkoutGroup);
			return null;
		}
		if (previous) { previous.destroy(); mounted.delete(root); }
		root.dataset.ydwcMounted = '1';
    const endpoint = blocks
		? storeEndpoint(checkoutPackage, checkoutGroup.fingerprint, globalThis.wc?.blocksCheckout?.extensionCartUpdate)
      : classicEndpoint(config.classic_selection_endpoint, config.classic_nonce, checkoutPackage, checkoutGroup.fingerprint, fetchImpl);
		if (blocks && typeof globalThis.wc?.blocksCheckout?.extensionCartUpdate !== 'function') throw new TypeError('Woo Blocks extensionCartUpdate is unavailable.');
		let picker;
		let currentGroup = checkoutGroup;
		let aggregateFresh = true;
		let aggregateSignature = JSON.stringify(currentGroup.aggregate);
		const selectionStatus = () => {
			let status = root.querySelector(':scope > .ydwc-checkout-selection');
			if (!status) {
				status = documentRef.createElement('div');
				status.className = 'ydwc-checkout-selection';
				status.setAttribute('role', 'status');
				status.setAttribute('aria-live', 'polite');
				status.setAttribute('aria-atomic', 'true');
				root.prepend(status);
			}
			return status;
		};
		const announceSelectionError = (error) => {
			const status = selectionStatus();
			status.dataset.state = 'error';
			status.textContent = error?.code === 'pickup_point_required'
				? __('Select a pickup point before placing your order.', 'yandex-delivery-for-woocommerce')
				: __('Pickup point selection could not be updated. Please try again.', 'yandex-delivery-for-woocommerce');
		};
		const render = (selection) => {
			root.dataset.ydwcSelectedPoint = selection?.pickup_point_id || '';
			picker?.restoreSelection(selection?.pickup_point_id || null, selection?.pickup_point || null);
			const status = selectionStatus();
			status.dataset.state = selection ? 'success' : 'idle';
			status.textContent = '';
		};
		const renderGroup = (nextGroup, { authoritative = false } = {}) => {
			if (nextGroup === null) return;
			const validated = validateCheckoutGroup(nextGroup);
			const nextAggregateSignature = JSON.stringify(validated.aggregate);
			const aggregateChanged = nextAggregateSignature !== aggregateSignature;
			const refreshSummary = aggregateChanged || (authoritative && !aggregateFresh);
			currentGroup = validated;
			aggregateSignature = nextAggregateSignature;
			if (aggregateChanged || authoritative) aggregateFresh = true;
			renderCheckoutGroup(root, currentGroup);
			if (refreshSummary) picker?.refresh?.();
		};
		const jquery = documentRef.defaultView?.jQuery || globalThis.jQuery;
		const eventTarget = !blocks && typeof jquery === 'function'
			? {
				addEventListener: (name, listener) => jquery(documentRef.body).on(`${name}.ydwcCheckout${index}`, listener),
				removeEventListener: (name) => jquery(documentRef.body).off(`${name}.ydwcCheckout${index}`),
			}
			: documentRef.body;
		const adapter = blocks
				? createBlocksCheckoutAdapter({
					selectionEndpoint: endpoint,
					renderSelection: render,
					renderGroup: (nextGroup) => renderGroup(nextGroup, { authoritative: true }),
					onError: announceSelectionError,
				})
			: createClassicCheckoutAdapter({
				selectionEndpoint: endpoint,
				renderFragment: render,
				renderGroup: (nextGroup) => renderGroup(nextGroup, { authoritative: true }),
				eventTarget,
				form: documentRef.querySelector('form.checkout'),
				isConnected: () => root.isConnected,
				requiresPickup: () => true,
				onError: announceSelectionError,
				onPaymentMethodChanged: () => {
					if (typeof jquery === 'function') refreshClassicCheckout(documentRef, jquery);
				},
				onQuoteRevalidated: () => {
					if (typeof jquery === 'function') jquery(documentRef.body).trigger('update_checkout');
				},
			});
		const binding = {
			signature,
			root,
			remountClosedPicker() {
				const entry = mounted.get(root);
				if (entry?.picker !== picker || picker.getState().open) return;
				const triggerHadFocus = root.contains(documentRef.activeElement);
				entry.destroy();
				mounted.delete(root);
				mountCheckout(rawConfig, { documentRef, fetchImpl });
				if (triggerHadFocus) root.querySelector('.ydwc-point-picker__choose')?.focus();
			},
			pointSource: createPickupPointRestSource(config.pickup_search_endpoint, {
				fetchImpl,
				origin: globalThis.location.origin,
				groupIdentity: checkoutPackage.pickup_search_identity,
				checkoutAuth: blocks
					? { channel: 'store-api', nonce: config.store_nonce, wpNonce: config.classic_nonce }
					: { channel: 'classic', nonce: config.classic_nonce },
			}),
			select: async (point, context = {}) => {
				aggregateFresh = false;
				picker?.refresh?.();
				try {
					return await adapter.select({
						pickupPointId: point.id,
						previewReference: context.previewReference,
					});
				} catch (error) {
					aggregateFresh = true;
					picker?.refresh?.();
					throw error;
				}
			},
			reset: async () => {
				const selection = await adapter.reset();
				if (!blocks && typeof jquery === 'function') refreshClassicCheckout(documentRef, jquery);
				return selection;
			},
			previewPoint: async (point) => {
				const response = await endpoint.preview({ pickupPointId: point.id });
				if (!response?.quote_preview || response.quote_preview.pickup_point_id !== point.id) {
					throw new Error('checkout_preview_failed');
				}
				return response.quote_preview;
			},
			getAggregate: () => currentGroup.aggregate,
			isAggregateFresh: () => aggregateFresh,
		};
		const checkoutPicker = mountCheckoutPicker(binding, {
			classic: !blocks,
			packageLabel: checkoutPackage.package_label,
			mapEnabled: checkoutPackage.map_enabled,
			mapsBrowserKey: config.maps_browser_key,
			getCustomerAddress: () => customerAddress(documentRef, blocks),
			locateCustomer: (address) => checkoutLocation(address, config.maps_browser_key, documentRef),
			filtersEnabled: checkoutPackage.pickup_filters_enabled,
			onSelectionCommitted: () => {
				if (!blocks && typeof jquery === 'function') refreshClassicCheckout(documentRef, jquery);
			},
		});
		picker = checkoutPicker.picker;
		const entry = Object.freeze({
			picker,
			adapter,
			root,
			signature,
			renderGroup: (nextGroup) => renderGroup(nextGroup),
			destroy: () => {
				adapter.destroy?.();
				checkoutPicker.release();
			},
		});
		mounted.set(root, entry);
		if (!blocks) adapter.mount(); else void adapter.read().catch(() => {});
		return entry;
  }).filter(Boolean);
}

const boot = () => {
  if (!globalThis.ydwcCheckout) return;
	try { mountCheckout(); } catch (_error) { /* Invalid server config fails closed. */ }
};

if (typeof document !== 'undefined') {
  registerBlocksCheckoutSlot({ onRootReady: boot });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true }); else boot();
  if (typeof MutationObserver === 'function') new MutationObserver(boot).observe(document.documentElement, { childList: true, subtree: true });
	if (typeof globalThis.wp?.data?.subscribe === 'function') globalThis.wp.data.subscribe(boot);
}
