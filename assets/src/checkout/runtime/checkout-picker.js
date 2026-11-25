import { createPointPicker } from '../../point-picker/core/point-picker.js';
import { createBrowserPointPickerView } from '../../point-picker/browser-view.js';

// Classic Checkout may briefly have no pickup row at all. Its open dialog
// remains attached to the document while its server adapters are replaced.
const detachedDialogs = new WeakMap();

export function mountCheckoutPicker(binding, { classic, ...viewOptions }) {
	const documentRef = binding.root.ownerDocument;
	const retained = classic && detachedDialogs.get(documentRef);
	const presentation = JSON.stringify([viewOptions.packageLabel, viewOptions.mapEnabled, viewOptions.mapsBrowserKey, viewOptions.filtersEnabled]);
	const dialog = retained || { presentation };
	const contextChanged = retained && dialog.signature !== binding.signature;
	dialog.rebuildOnClose = dialog.presentation !== presentation;
	dialog.signature = binding.signature;
	dialog.binding = binding;

	if (retained) {
		detachedDialogs.delete(documentRef);
		dialog.picker.moveTo(binding.root);
		if (contextChanged) dialog.picker.checkoutContextChanged(true);
	} else {
		const current = () => {
			if (!dialog.binding?.root.isConnected) throw new Error('checkout_pickup_unavailable');
			return dialog.binding;
		};
		dialog.picker = createPointPicker({
			pickup: {
				pointSource: { search: (bounds, options) => current().pointSource.search(bounds, options) },
				selectionSink: {
					select: async (point, context) => {
						const checkout = current();
						const selection = await checkout.select(point, context);
						if (classic && current().signature !== checkout.signature) throw new Error('checkout_selection_superseded');
						return selection;
					},
					reset: () => current().reset(),
				},
			},
		}, {
			viewFactory: createBrowserPointPickerView({
				...viewOptions,
				dialogMode: true,
				resetEnabled: false,
				selectedCardEnabled: true,
				changeTriggerOnSelection: true,
				getAggregate: () => dialog.binding?.getAggregate(),
				isAggregateFresh: () => dialog.binding?.isAggregateFresh(),
				previewPoint: (point) => current().previewPoint(point),
			}),
		});
		dialog.picker.mount(binding.root);
		if (classic) dialog.picker.subscribe(({ open }) => {
			if (open) return;
			if (detachedDialogs.get(documentRef) === dialog) {
				detachedDialogs.delete(documentRef);
				queueMicrotask(() => dialog.picker.destroy());
			} else if (dialog.rebuildOnClose) {
				queueMicrotask(() => dialog.binding?.remountClosedPicker());
			}
		});
	}

	return {
		picker: dialog.picker,
		release() {
			if (!classic || !dialog.picker.getState().open) {
				dialog.picker.destroy();
				return;
			}
			dialog.binding = null;
			detachedDialogs.set(documentRef, dialog);
			queueMicrotask(() => {
				if (detachedDialogs.get(documentRef) === dialog) {
					dialog.signature = null;
					dialog.picker.checkoutContextChanged(false);
				}
			});
		},
	};
}
