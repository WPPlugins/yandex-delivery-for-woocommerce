import { __, _n, sprintf } from '../../i18n.js';

const FAILURE_MESSAGES = Object.freeze({
  package_drift: () => __('The order items, dimensions or weight have changed. Check the package before creating the shipment.', 'yandex-delivery-for-woocommerce'),
  handoff_rejected: () => __('Could not prepare the shipment. Check the delivery details and the WooCommerce log.', 'yandex-delivery-for-woocommerce'),
  manual_action_required: () => __('The result could not be confirmed. The last saved delivery state was kept. Do not repeat creation; refresh the order and open manual review.', 'yandex-delivery-for-woocommerce'),
  document_failed: () => __('The document could not be prepared. The shipment state was kept. Try again later or contact support.', 'yandex-delivery-for-woocommerce'),
  claim_conflict: () => __('The order changed while this action was running. The previous saved result was kept. Refresh the order and try again.', 'yandex-delivery-for-woocommerce'),
  persistence_failure: () => __('The change could not be saved. The previous saved result was kept. Refresh the order before another action.', 'yandex-delivery-for-woocommerce'),
  provider_failure: () => __('Yandex Delivery could not complete the action. The last saved delivery state was kept. Refresh the order before trying again.', 'yandex-delivery-for-woocommerce'),
  document_request_failed: () => __('The document could not be requested. The shipment state was kept. Refresh the order and try again.', 'yandex-delivery-for-woocommerce'),
  document_wait_timeout: () => __('The document is still being prepared. Wait a moment and request it again.', 'yandex-delivery-for-woocommerce'),
  courier_no_options: () => __('No courier pickup slots are currently available for this pickup location.', 'yandex-delivery-for-woocommerce'),
  courier_request_failed: () => __('Courier pickup could not be updated. Refresh the order before trying again.', 'yandex-delivery-for-woocommerce'),
  courier_slot_unavailable: () => __('The selected pickup slot is no longer available. Load the current slots and choose again.', 'yandex-delivery-for-woocommerce'),
  courier_pickup_in_progress: () => __('Another courier pickup is already in progress for this pickup location.', 'yandex-delivery-for-woocommerce'),
  courier_action_unavailable: () => __('This courier pickup action is no longer available. Reload the current local history.', 'yandex-delivery-for-woocommerce'),
  courier_provider_rejected: () => __('Yandex Delivery rejected the courier pickup request. Review the current pickup state before trying again.', 'yandex-delivery-for-woocommerce'),
  courier_provider_unavailable: () => __('Yandex Delivery is temporarily unavailable. The local pickup state was preserved.', 'yandex-delivery-for-woocommerce'),
  empty_selection: () => __('Select at least one ready shipment.', 'yandex-delivery-for-woocommerce'),
  selection_limit: () => __('A pickup can contain no more than 50 shipments.', 'yandex-delivery-for-woocommerce'),
  duplicate_candidate: () => __('The shipment selection contains a duplicate. Reload the page and select again.', 'yandex-delivery-for-woocommerce'),
  mixed_warehouse: () => __('All shipments in one pickup must use the same pickup location.', 'yandex-delivery-for-woocommerce'),
  physical_evidence_missing: () => __('Pickup creation is blocked because shipment dimensions or weight are incomplete.', 'yandex-delivery-for-woocommerce'),
  physical_overflow: () => __('Pickup creation is blocked because the calculated totals are outside the supported range.', 'yandex-delivery-for-woocommerce'),
  warehouse_inactive: () => __('The selected pickup location is inactive. Reload the pickup page.', 'yandex-delivery-for-woocommerce'),
  warehouse_missing: () => __('The selected pickup location is unavailable. Reload the pickup page.', 'yandex-delivery-for-woocommerce'),
  active_membership: () => __('A selected shipment is already included in an active pickup.', 'yandex-delivery-for-woocommerce'),
  cancellation_present: () => __('A selected shipment is being cancelled or has been cancelled.', 'yandex-delivery-for-woocommerce'),
  status_not_ready: () => __('A selected shipment is no longer ready for pickup.', 'yandex-delivery-for-woocommerce'),
  status_terminal: () => __('A selected shipment has reached a terminal state.', 'yandex-delivery-for-woocommerce'),
  candidate_changed: () => __('The selected shipment changed. Reload the page and review the current list.', 'yandex-delivery-for-woocommerce'),
  candidate_missing: () => __('A selected shipment is no longer available. Reload the page.', 'yandex-delivery-for-woocommerce'),
  token_expired: () => __('The shipment selection expired. Reload the pickup page.', 'yandex-delivery-for-woocommerce'),
  token_invalid: () => __('The shipment selection is invalid. Reload the pickup page.', 'yandex-delivery-for-woocommerce'),
  token_context_mismatch: () => __('The shipment selection belongs to another session. Reload the pickup page.', 'yandex-delivery-for-woocommerce'),
});

const SUCCESS_MESSAGES = Object.freeze({
  courier: () => __('Courier pickup updated. Reload the page before taking another pickup action.', 'yandex-delivery-for-woocommerce'),
  places: () => __('Shipment packages saved.', 'yandex-delivery-for-woocommerce'),
});

const WAREHOUSE_MESSAGES = Object.freeze({
  sync: () => __('Pickup locations synchronized. Refresh the order to confirm the latest list.', 'yandex-delivery-for-woocommerce'),
  update: () => __('Pickup location saved. Refresh the order to confirm the latest details.', 'yandex-delivery-for-woocommerce'),
  set_default: () => __('Default pickup location changed. Refresh the order to confirm the latest settings.', 'yandex-delivery-for-woocommerce'),
  delete: () => __('Pickup location deleted. Refresh the order to confirm the latest list.', 'yandex-delivery-for-woocommerce'),
});

export const merchantPendingMessage = () => __('Request in progress…', 'yandex-delivery-for-woocommerce');

export const merchantShipmentContinuationMessage = (code) => {
  switch (code) {
    case 'provider_outcome_unknown':
      return __('Yandex Delivery has not confirmed the shipment yet. You can check again later.', 'yandex-delivery-for-woocommerce');
    case 'account_changed':
      return __('Reconnect the Yandex Delivery account originally used for this shipment.', 'yandex-delivery-for-woocommerce');
    case 'offer_terms_unavailable':
      return __('Yandex Delivery did not return the full price and delivery window. Try again later.', 'yandex-delivery-for-woocommerce');
    case 'input_rejected':
      return __('The saved shipment no longer matches the order. Check the order details before continuing.', 'yandex-delivery-for-woocommerce');
    default:
      return __('Could not continue the shipment. Refresh the order and try again.', 'yandex-delivery-for-woocommerce');
  }
};

export const merchantShipmentUpdatedMessage = () => __('Shipment action accepted. Refresh the order to see the latest state.', 'yandex-delivery-for-woocommerce');

export const merchantShipmentPendingRefreshState = () => __('Update submitted', 'yandex-delivery-for-woocommerce');

export const merchantShipmentPendingRefreshStep = () => __('Refresh the order before taking another shipment action.', 'yandex-delivery-for-woocommerce');

export const merchantFailureMessage = (code) => (
  FAILURE_MESSAGES[code]?.()
  || __('The requested action is unavailable or invalid. Refresh the order state.', 'yandex-delivery-for-woocommerce')
);

export const merchantOperationMessage = (operation, status, subOperation = '') => {
  if (operation === 'document') {
    if (status === 'queued') return __('Document generation is in progress.', 'yandex-delivery-for-woocommerce');
    if (status === 'completed') return __('Document is ready.', 'yandex-delivery-for-woocommerce');
    return __('Request could not be completed.', 'yandex-delivery-for-woocommerce');
  }

  if (operation === 'warehouse') {
    return WAREHOUSE_MESSAGES[subOperation]?.()
      || __('Pickup location updated. Refresh the order to confirm the latest details.', 'yandex-delivery-for-woocommerce');
  }

  if (operation === 'courier' && status === 'options') {
    return __('Pickup slots loaded. Confirm the totals and choose a slot before calling the courier.', 'yandex-delivery-for-woocommerce');
  }

  return SUCCESS_MESSAGES[operation]?.() || __('Saved.', 'yandex-delivery-for-woocommerce');
};

export const merchantOperationState = (operation, status) => {
  if (operation !== 'document') return 'complete';
  if (status === 'queued') return 'pending';
  return status === 'completed' ? 'complete' : 'error';
};

export const merchantDocumentDownloadLabel = () => __('Download PDF', 'yandex-delivery-for-woocommerce');

export const merchantDocumentPrintLabel = () => __('Open print view', 'yandex-delivery-for-woocommerce');

export const merchantDropoffLabels = () => Object.freeze({
  choose: __('Choose drop-off point', 'yandex-delivery-for-woocommerce'),
  change: __('Change drop-off point', 'yandex-delivery-for-woocommerce'),
  selected: __('Selected drop-off point', 'yandex-delivery-for-woocommerce'),
  assigned: __('Self drop-off assigned; validate before using this route.', 'yandex-delivery-for-woocommerce'),
  unassigned: __('Drop-off point not selected.', 'yandex-delivery-for-woocommerce'),
  reset: __('Reset drop-off point', 'yandex-delivery-for-woocommerce'),
  loading: __('Loading drop-off points…', 'yandex-delivery-for-woocommerce'),
  empty: __('No drop-off points found.', 'yandex-delivery-for-woocommerce'),
  filteredEmpty: __('No drop-off points match the current search or filters.', 'yandex-delivery-for-woocommerce'),
  saving: __('Saving drop-off point…', 'yandex-delivery-for-woocommerce'),
  resetting: __('Resetting drop-off point…', 'yandex-delivery-for-woocommerce'),
  loadError: __('Drop-off points could not be loaded.', 'yandex-delivery-for-woocommerce'),
  actionError: __('Drop-off point action failed. Please try again.', 'yandex-delivery-for-woocommerce'),
  resetError: __('Drop-off point could not be reset.', 'yandex-delivery-for-woocommerce'),
  chooseAria: __('Choose a drop-off point', 'yandex-delivery-for-woocommerce'),
  searchRegion: __('Search and filter drop-off points', 'yandex-delivery-for-woocommerce'),
  search: __('Street or house number', 'yandex-delivery-for-woocommerce'),
  filters: __('Drop-off point filters', 'yandex-delivery-for-woocommerce'),
  clear: __('Clear search', 'yandex-delivery-for-woocommerce'),
  clearAria: __('Clear drop-off point search', 'yandex-delivery-for-woocommerce'),
  closeAria: __('Close drop-off point picker', 'yandex-delivery-for-woocommerce'),
  results: __('Drop-off points', 'yandex-delivery-for-woocommerce'),
});

export const merchantBootErrorCode = () => 'merchant_boot_failed';

export const merchantPickupTotals = (shipmentCount, weightGrams, volumeM3) => sprintf(
  /* translators: 1: number of shipments, 2: total weight in grams, 3: total volume in cubic metres. */
  _n(
    '%1$d shipment; %2$d g; %3$s m³',
    '%1$d shipments; %2$d g; %3$s m³',
    shipmentCount,
    'yandex-delivery-for-woocommerce',
  ),
  shipmentCount,
  weightGrams,
  volumeM3,
);
