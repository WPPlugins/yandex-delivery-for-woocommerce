import { createYandexMapView } from './map/yandex-maps.js';
import { createPointPickerProjection } from './projection/index.js';
import { customerPointFilters, projectCustomerPointSummary } from './projection/customer-point.js';
import { createViewportLoader } from './viewport/loader.js';
import { __, sprintf } from '../i18n.js';

const defaultLabels = () => Object.freeze({
  choose: __('Choose pickup point', 'yandex-delivery-for-woocommerce'),
  change: __('Change pickup point', 'yandex-delivery-for-woocommerce'),
  selected: __('Selected pickup point', 'yandex-delivery-for-woocommerce'),
  reset: __('Reset pickup point', 'yandex-delivery-for-woocommerce'),
  loading: __('Loading pickup points…', 'yandex-delivery-for-woocommerce'),
  empty: __('No pickup points found.', 'yandex-delivery-for-woocommerce'),
  filteredEmpty: __('No pickup points match the current search or filters.', 'yandex-delivery-for-woocommerce'),
  mapEmpty: __('No pickup points in this map area.', 'yandex-delivery-for-woocommerce'),
  saving: __('Saving pickup point…', 'yandex-delivery-for-woocommerce'),
  quoteLoading: __('Updating delivery price and time…', 'yandex-delivery-for-woocommerce'),
  quoteStale: __('Delivery price and time is being updated.', 'yandex-delivery-for-woocommerce'),
  quoteUnavailable: __('Delivery price and time is unavailable.', 'yandex-delivery-for-woocommerce'),
  resetting: __('Resetting pickup point…', 'yandex-delivery-for-woocommerce'),
  loadError: __('Pickup points could not be loaded.', 'yandex-delivery-for-woocommerce'),
  retry: __('Retry', 'yandex-delivery-for-woocommerce'),
  actionError: __('Pickup point action failed. Please try again.', 'yandex-delivery-for-woocommerce'),
  resetError: __('Pickup point could not be reset.', 'yandex-delivery-for-woocommerce'),
  confirm: __('Select this pickup point', 'yandex-delivery-for-woocommerce'),
  list: __('List', 'yandex-delivery-for-woocommerce'),
  map: __('Map', 'yandex-delivery-for-woocommerce'),
  chooseAria: __('Choose a pickup point', 'yandex-delivery-for-woocommerce'),
  searchRegion: __('Search and filter pickup points', 'yandex-delivery-for-woocommerce'),
  search: __('Search pickup points', 'yandex-delivery-for-woocommerce'),
  filters: __('Pickup point filters', 'yandex-delivery-for-woocommerce'),
  clear: __('Clear search and filters', 'yandex-delivery-for-woocommerce'),
  clearAria: __('Clear pickup point search and filters', 'yandex-delivery-for-woocommerce'),
  closeAria: __('Close pickup point picker', 'yandex-delivery-for-woocommerce'),
  results: __('Pickup points', 'yandex-delivery-for-woocommerce'),
});

const INITIAL_LATITUDE_RADIUS = 0.025;
const INITIAL_LONGITUDE_RADIUS = 0.04;

const nearbyBounds = ({ latitude, longitude }) => ({
  south: Math.max(-90, latitude - INITIAL_LATITUDE_RADIUS),
  north: Math.min(90, latitude + INITIAL_LATITUDE_RADIUS),
  west: Math.max(-180, longitude - INITIAL_LONGITUDE_RADIUS),
  east: Math.min(180, longitude + INITIAL_LONGITUDE_RADIUS),
});

const validCoordinates = ({ latitude, longitude } = {}) => (
  typeof latitude === 'number' && Number.isFinite(latitude) && latitude >= -90 && latitude <= 90
  && typeof longitude === 'number' && Number.isFinite(longitude) && longitude >= -180 && longitude <= 180
);

// Use Moscow only after both the delivery address and browser location fail.
const DEFAULT_BOUNDS = Object.freeze(nearbyBounds({ latitude: 55.75, longitude: 37.625 }));

const locationWithin = (operation, timeoutMs) => new Promise((resolve, reject) => {
  const timer = setTimeout(() => reject(new Error('location_timeout')), timeoutMs);
  Promise.resolve().then(operation).then(resolve, reject).finally(() => clearTimeout(timer));
});

const currentPosition = (navigatorRef) => locationWithin(() => new Promise((resolve, reject) => {
  if (!navigatorRef?.geolocation) return reject(new Error('geolocation_unavailable'));
  navigatorRef.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: false, timeout: 10000 });
}), 10000);

export const resolveInitialBounds = ({ selectedPoint } = {}) => {
  if (validCoordinates({ latitude: selectedPoint?.lat, longitude: selectedPoint?.long })) {
    return nearbyBounds({ latitude: selectedPoint.lat, longitude: selectedPoint.long });
  }
  return DEFAULT_BOUNDS;
};

let pickerSequence = 0;
const filterStateByPackage = new Map();

/** Build the fixed customer filter vocabulary; no provider payment toggle exists. */
export const filtersFromNormalizedPoints = (points) => {
  if (!Array.isArray(points)) throw new TypeError('Normalized points must be an array.');
  return customerPointFilters();
};

const packageFilterKey = (host) => {
  const dataset = (host.parentElement || host.parentNode)?.dataset;
  const values = [dataset?.ydwcPackageKey, dataset?.ydwcShippingMethodInstanceId, dataset?.ydwcSelectedRateId];
  return values.every((value) => typeof value === 'string' && value.trim() !== '')
    ? JSON.stringify(values)
    : null;
};

const focusableDialogItems = (dialog) => [...dialog.querySelectorAll(
  'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])',
)].filter((node) => !node.hidden && node.getAttribute('aria-hidden') !== 'true' && node.getClientRects().length > 0);

/** Shared accessible browser view for checkout pickup and merchant drop-off. */
export const createBrowserPointPickerView = ({
  labels = {},
  packageLabel = '',
  filters,
  filtersEnabled = true,
  searchScope = 'viewport',
  catalogControls = null,
  matchesSearch,
  listPageSize = null,
  mapEnabled = false,
  mapsBrowserKey = '',
  pinBaseUrl,
  mapViewFactory = createYandexMapView,
  viewportDebounceMs = 150,
  dialogMode = false,
  resetEnabled = true,
  selectedCardEnabled = false,
  changeTriggerOnSelection = false,
  isTriggerVisible = () => true,
  getCustomerAddress = () => '',
  locateCustomer = null,
  previewPoint = null,
  getAggregate = () => null,
  isAggregateFresh = () => true,
  onSelectionCommitted = () => {},
} = {}) => {
  const text = Object.freeze({ ...defaultLabels(), ...labels });
  const fixedFilters = filters === undefined ? null : filters;
  if (!['viewport', 'catalog'].includes(searchScope)) throw new TypeError('Search scope is invalid.');
  if (typeof dialogMode !== 'boolean') throw new TypeError('Dialog mode must be a boolean.');
  if (typeof resetEnabled !== 'boolean' || typeof selectedCardEnabled !== 'boolean'
    || typeof changeTriggerOnSelection !== 'boolean'
    || typeof isTriggerVisible !== 'function'
    || typeof getCustomerAddress !== 'function'
    || (locateCustomer !== null && typeof locateCustomer !== 'function')
    || (previewPoint !== null && typeof previewPoint !== 'function')
    || typeof getAggregate !== 'function'
    || typeof isAggregateFresh !== 'function'
    || typeof onSelectionCommitted !== 'function') {
    throw new TypeError('Picker action options are invalid.');
  }

  return ({ host, actions, initialState }) => {
    const documentRef = host.ownerDocument;
    const navigatorRef = documentRef.defaultView?.navigator || globalThis.navigator;
    const shell = documentRef.createElement('section');
    shell.className = 'ydwc-point-picker';
    if (typeof packageLabel !== 'string') throw new TypeError('Package label must be a string.');
    const trigger = documentRef.createElement('button');
    trigger.type = 'button';
    trigger.className = 'ydwc-point-picker__choose';
    trigger.textContent = text.choose;
    trigger.setAttribute('aria-expanded', 'false');
    const status = documentRef.createElement('div');
    status.className = 'ydwc-point-picker__status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.setAttribute('aria-atomic', 'true');
    const retryButton = documentRef.createElement('button');
    retryButton.type = 'button';
    retryButton.className = 'ydwc-point-picker__retry';
    retryButton.textContent = text.retry;
    retryButton.hidden = true;
    const selected = documentRef.createElement('p');
    selected.className = 'ydwc-point-picker__selected';
    selected.hidden = true;
    selected.setAttribute('role', 'status');
    selected.setAttribute('aria-live', 'polite');
    selected.setAttribute('aria-atomic', 'true');
    const selectedLabel = documentRef.createElement('span');
    selectedLabel.className = 'ydwc-point-picker__selected-label';
    selectedLabel.textContent = text.selected;
    const selectedName = documentRef.createElement('strong');
    selectedName.className = 'ydwc-point-picker__selected-name';
    const selectedAddress = documentRef.createElement('span');
    selectedAddress.className = 'ydwc-point-picker__selected-address';
    const selectedQuote = documentRef.createElement('span');
    selectedQuote.className = 'ydwc-point-picker__selected-quote';
    selectedQuote.hidden = true;
    selected.append(selectedLabel, selectedName, selectedAddress, selectedQuote);
    const selection = documentRef.createElement('div');
    selection.className = 'ydwc-point-picker__selection';
    selection.append(selected, trigger);
    let reset = null;
    if (resetEnabled) {
      reset = documentRef.createElement('button');
      reset.type = 'button';
      reset.className = 'ydwc-point-picker__reset';
      reset.textContent = text.reset;
      reset.hidden = true;
    }
    const panel = documentRef.createElement('div');
    panel.className = 'ydwc-point-picker__panel';
    panel.hidden = true;
    panel.id = `ydwc-point-picker-${pickerSequence += 1}`;
    trigger.setAttribute('aria-controls', panel.id);
    if (dialogMode) trigger.setAttribute('aria-haspopup', 'dialog');
    const listHost = documentRef.createElement('div');
    listHost.className = 'ydwc-point-picker__list';
    const mapStatus = documentRef.createElement('div');
    mapStatus.className = 'ydwc-point-picker__map-status';
    mapStatus.setAttribute('role', 'status');
    mapStatus.setAttribute('aria-live', 'polite');
    mapStatus.setAttribute('aria-atomic', 'true');
    mapStatus.hidden = mapEnabled !== true;
    mapStatus.dataset.state = 'idle';
    const mapHost = documentRef.createElement('div');
    mapHost.className = 'ydwc-point-picker__map';
    mapHost.setAttribute('role', 'region');
    mapHost.setAttribute('aria-label', __('Pickup points map', 'yandex-delivery-for-woocommerce'));
    mapHost.hidden = true;
    let mapLayer = null;
    let spinner = null;
    let overlay = null;
    let dialogClose = null;
    if (dialogMode) {
      overlay = documentRef.createElement('div');
      overlay.className = 'ydwc-point-picker__overlay';
      overlay.dataset.ydwcPointPickerOverlay = '1';
      overlay.hidden = true;
      const headingId = `${panel.id}-title`;
      const header = documentRef.createElement('header');
      header.className = 'ydwc-point-picker__dialog-header';
      const heading = documentRef.createElement('h2');
      heading.id = headingId;
      heading.textContent = text.choose;
      header.append(heading);
      if (packageLabel.trim() !== '') {
        const packageHeading = documentRef.createElement('p');
        packageHeading.className = 'ydwc-point-picker__package-label';
        packageHeading.textContent = packageLabel;
        header.append(packageHeading);
      }
      dialogClose = documentRef.createElement('button');
      dialogClose.type = 'button';
      dialogClose.className = 'ydwc-point-picker__dialog-close';
      dialogClose.textContent = __('Close', 'yandex-delivery-for-woocommerce');
      dialogClose.setAttribute('aria-label', text.closeAria);
      header.append(dialogClose);
      const workspace = documentRef.createElement('div');
      workspace.className = 'ydwc-point-picker__workspace';
      workspace.append(listHost, mapHost);
      if (previewPoint && mapEnabled) {
        mapHost.tabIndex = -1;
        mapLayer = documentRef.createElement('div');
        mapLayer.className = 'ydwc-point-picker__map-layer';
        spinner = documentRef.createElement('span');
        spinner.className = 'ydwc-point-picker__spinner';
        spinner.hidden = true;
        spinner.setAttribute('aria-hidden', 'true');
        mapLayer.append(spinner);
        workspace.append(mapLayer);
        panel.classList.add('ydwc-point-picker--map-layer');
      }
      panel.classList.add('ydwc-point-picker', 'ydwc-point-picker__dialog');
      panel.setAttribute('role', 'dialog');
      panel.setAttribute('aria-modal', 'true');
      panel.setAttribute('aria-labelledby', headingId);
      panel.tabIndex = -1;
      const feedback = documentRef.createElement('div');
      feedback.className = 'ydwc-point-picker__feedback';
      feedback.append(status, retryButton, mapStatus);
      panel.append(header, feedback, workspace);
      overlay.append(panel);
      documentRef.body.append(overlay);
    } else {
      if (packageLabel.trim() !== '') {
        const packageHeading = documentRef.createElement('h3');
        packageHeading.className = 'ydwc-point-picker__package-label';
        packageHeading.textContent = packageLabel;
        shell.append(packageHeading);
      }
      panel.append(listHost, mapStatus, mapHost);
    }
    trigger.hidden = !isTriggerVisible();
    shell.append(selection);
    if (!dialogMode) shell.append(status, retryButton);
    if (reset) shell.append(reset);
    if (!dialogMode) shell.append(panel);
    host.append(shell);

    let state = initialState;
    let searchPhase = 'idle';
    let filterSignature = '';
    let viewportLoader = null;
    let catalog = null;
    let destroyed = false;
    let viewportRetry = null;
    let retryAction = null;
    let locationPending = false;
    let locationRevision = 0;
    const filterStateKey = packageFilterKey(host);
    const mapRequested = mapEnabled === true;
    const mapAvailable = mapRequested && typeof mapsBrowserKey === 'string' && mapsBrowserKey.trim() !== '';
    if (catalogControls && mapAvailable) panel.classList.add('ydwc-point-picker--city-map');
    if (dialogMode) panel.dataset.mapAvailable = mapAvailable ? 'true' : 'false';
    let previousBodyOverflow = null;
    let mapMessage = '';
    let mapFailed = false;
    const setRetryAction = (action) => {
      retryAction = typeof action === 'function' ? action : null;
      retryButton.hidden = retryAction === null;
    };
    retryButton.addEventListener('click', () => {
      const action = retryAction;
      if (!action) return;
      setRetryAction(null);
      action();
    });
    const notifySelectionCommitted = () => {
      // Follow-up checkout work must not turn an already persisted selection
      // into an action failure, including when this view has been replaced.
      void Promise.resolve().then(onSelectionCommitted).catch(() => {});
    };
    const renderMapStatus = () => {
      mapStatus.dataset.state = mapMessage ? 'status' : 'idle';
      mapStatus.textContent = mapMessage;
      if (spinner) {
        const loadingMap = mapMessage === __('Loading map…', 'yandex-delivery-for-woocommerce');
        spinner.hidden = !mapAvailable || mapFailed || !(searchPhase === 'loading' || loadingMap);
        mapStatus.classList.toggle('ydwc-point-picker__sr-status', loadingMap && !spinner.hidden);
        const overlayStatus = !mapFailed && mapAvailable && (status.textContent === text.saving
          || (status.textContent === text.loading && !spinner.hidden));
        status.classList.toggle('ydwc-point-picker__sr-status', overlayStatus);
        mapLayer.hidden = !mapAvailable || mapFailed;
      }
    };
    const setBusy = (busy) => {
      shell.setAttribute('aria-busy', String(busy));
      panel.setAttribute('aria-busy', String(busy || searchPhase === 'loading'));
      for (const node of [shell, panel]) {
        node.querySelectorAll?.('button, input, select, textarea').forEach((control) => {
          if (busy && !control.disabled) {
            control.dataset.ydwcBusyDisabled = '1';
            control.disabled = true;
          } else if (!busy && control.dataset.ydwcBusyDisabled === '1') {
            delete control.dataset.ydwcBusyDisabled;
            control.disabled = false;
          }
        });
      }
      listHost.style.pointerEvents = busy ? 'none' : '';
      mapHost.style.pointerEvents = busy ? 'none' : '';
    };
    if (mapRequested && !mapAvailable) {
      mapMessage = __('Map unavailable. Use the pickup point list.', 'yandex-delivery-for-woocommerce');
      renderMapStatus();
    }

    let selectionPromise = null;
    const selectPoint = (pointId, context = {}) => {
      locationRevision += 1;
      if (selectionPromise) return selectionPromise;
      selectionPromise = (async () => {
        try {
          await actions.select(pointId, context);
        } catch (error) {
          // Checkout fragments may replace and destroy this picker while the
          // selection request is completing. The remount restores server state.
          if (!destroyed) throw error;
          return;
        }
        if (!destroyed && dialogMode) projection.close();
        notifySelectionCommitted();
      })().finally(() => { selectionPromise = null; });
      return selectionPromise;
    };
    const choosePoint = selectPoint;
    const mapView = mapAvailable
      ? mapViewFactory({
        container: mapHost,
        previewHost: mapLayer || mapHost,
        apiKey: mapsBrowserKey,
        pinBaseUrl,
        onSelect: choosePoint,
        onPreview: previewPoint,
        onStatus: (message) => {
          if (mapFailed) return;
          mapMessage = message;
          if (message === __('Map unavailable. Use the pickup point list.', 'yandex-delivery-for-woocommerce')) {
            // A rejected Maps loader remains rejected for this view. Rendering
            // its fallback must not schedule another failed map update.
            mapFailed = true;
            if (dialogMode) panel.dataset.mapAvailable = 'false';
            projection.setResultsVisible(true);
          }
          renderMapStatus();
        },
        onBoundsChange: (bounds, { userAction = true } = {}) => {
          if (!destroyed && state.open && searchScope === 'viewport') {
            if (locationPending && !userAction) return;
            if (userAction) {
              // Layout changes only load points; a customer gesture also
              // supersedes pending geolocation and address lookup results.
              locationRevision += 1;
              locationPending = false;
            }
            viewportLoader?.load(bounds);
          }
        },
      })
      : null;
    const windowRef = documentRef.defaultView;
    let mapRefreshFrame = null;
    const refreshVisibleMap = () => {
      if (!mapView || mapFailed || destroyed || !state.open || locationPending) return;
      const refresh = () => {
        mapRefreshFrame = null;
        if (!destroyed && state.open) {
          const mapHeight = mapHost.clientHeight;
          if (mapHeight > 0) {
            mapHost.style.setProperty(
              '--ydwc-map-balloon-max-block-size',
              `${Math.max(112, mapHeight - 32)}px`,
            );
          }
          mapView.refresh?.();
        }
      };
      if (typeof windowRef?.requestAnimationFrame !== 'function') {
        refresh();
        return;
      }
      if (mapRefreshFrame !== null) windowRef.cancelAnimationFrame?.(mapRefreshFrame);
      mapRefreshFrame = windowRef.requestAnimationFrame(refresh);
    };
    const ResizeObserverRef = windowRef?.ResizeObserver;
    const mapResizeObserver = mapView && typeof ResizeObserverRef === 'function'
      ? new ResizeObserverRef(refreshVisibleMap)
      : null;
    mapResizeObserver?.observe(mapHost);
    const handleWindowResize = () => refreshVisibleMap();
    if (mapView && !mapResizeObserver) windowRef?.addEventListener('resize', handleWindowResize);

    const projection = createPointPickerProjection({
      root: listHost,
      filterPanelId: dialogMode && searchScope === 'viewport' ? `${panel.id}-filters` : null,
      getState: () => state,
      selectPoint: choosePoint,
      filters: filtersEnabled && fixedFilters ? fixedFilters : [],
      labels: {
        choose: text.chooseAria,
        searchRegion: text.searchRegion,
        search: text.search,
        filters: text.filters,
        clear: text.clear,
        clearAria: text.clearAria,
        closeAria: text.closeAria,
        results: text.results,
      },
      onClose: actions.close,
      returnFocusTo: trigger,
      getViewportWidth: () => panel.clientWidth,
      showMap: false,
      dialogSemantics: !dialogMode,
      showClose: !dialogMode,
      showResults: !mapAvailable || searchScope === 'catalog',
      getResultStatus: () => searchPhase,
      listPageSize,
      matchesSearch,
      onProjectionChange: (projectedState) => {
        if (!mapView || mapFailed || locationPending) return;
        const filteredEmpty = projectedState.points.length === 0
          && projectedState.sourcePointCount > 0;
        if (filteredEmpty && (!mapMessage || mapMessage === text.mapEmpty)) {
          mapMessage = text.filteredEmpty;
        } else if (!filteredEmpty && mapMessage === text.filteredEmpty) {
          mapMessage = '';
        }
        renderMapStatus();
        void mapView.update(projectedState.points, projectedState.selectedPointId).catch(() => {});
      },
      onFilterChange: (filterIds) => {
        if (filterStateKey) filterStateByPackage.set(filterStateKey, [...filterIds]);
      },
    });
    if (mapAvailable && previewPoint && dialogMode) {
      const hint = documentRef.createElement('p');
      hint.className = 'ydwc-point-picker__price-hint';
      hint.textContent = __('Open pickup points to compare delivery prices on the map.', 'yandex-delivery-for-woocommerce');
      listHost.append(hint);
    }
    const closeOnEscape = (event) => {
      if (!state.open || event.key !== 'Escape') return;
      event.preventDefault();
      event.stopPropagation();
      projection.close();
    };
    if (dialogMode) {
      const closeDialog = () => projection.close();
      dialogClose.addEventListener('click', closeDialog);
      overlay.addEventListener('click', (event) => {
        if (event.target === overlay) closeDialog();
      });
      panel.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') return;
        const items = focusableDialogItems(panel);
        if (items.length === 0) {
          event.preventDefault();
          panel.focus();
          return;
        }
        const first = items[0];
        const last = items[items.length - 1];
        if (documentRef.activeElement === panel) {
          event.preventDefault();
          (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && documentRef.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && documentRef.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      });
    }
    let wasOpen = Boolean(initialState.open);

    const focusPickerContent = () => {
      const avoidsSoftKeyboard = windowRef
        ?.matchMedia?.('(max-width: 800px), (pointer: coarse)')
        ?.matches === true;
      if (dialogMode && (locationPending || avoidsSoftKeyboard)) panel.focus();
      else if (catalog && !catalog.hasSelection()) catalog.focus();
      else projection.focusSearch();
    };

    const locateForPicker = locateCustomer || (async (address, isCurrent) => {
      if (typeof address === 'string' && address.trim() !== '' && mapView?.locateAddress) {
        try {
          const coords = await locationWithin(() => mapView.locateAddress(address), 6000);
          if (validCoordinates(coords)) return coords;
        } catch (_error) { /* Try browser location if the picker still needs it. */ }
      }
      if (!isCurrent()) return null;
      return (await currentPosition(navigatorRef)).coords;
    });

    const loadInitialViewport = () => {
      if (catalog) {
        actions.open();
        catalog.focus();
        return;
      }
      const revision = ++locationRevision;
      const selectedPoint = state.selectedPoint;
      const address = getCustomerAddress();
      const bounds = resolveInitialBounds({ selectedPoint });
      locationPending = true;
      viewportLoader.cancel();
      searchPhase = 'loading';
      shell.dataset.state = 'loading';
      setRetryAction(null);
      mapHost.hidden = true;
      actions.setPoints([]);
      actions.open();
      const showViewport = (nextBounds) => {
        locationPending = false;
        viewportLoader.load(nextBounds);
        if (dialogMode && state.open && documentRef.activeElement === panel) focusPickerContent();
        void mapView?.setViewport?.(nextBounds).catch(() => {});
      };
      if (searchScope === 'catalog'
        || validCoordinates({ latitude: selectedPoint?.lat, longitude: selectedPoint?.long })) {
        showViewport(bounds);
        return;
      }

      const isCurrent = () => !destroyed && state.open && revision === locationRevision
        && getCustomerAddress() === address;
      const applyLocation = (coords) => {
        if (isCurrent()) showViewport(validCoordinates(coords || {}) ? nearbyBounds(coords) : bounds);
      };
      void locateForPicker(address, isCurrent).then(applyLocation, () => applyLocation(null));
    };
    // A pending location belongs to this opening only and must not override
    // map gestures, point selection or work in the search/filter controls.
    const keepCustomerViewport = () => { if (!locationPending) locationRevision += 1; };
    ['pointerdown', 'wheel', 'keydown'].forEach((event) => {
      panel.addEventListener(event, keepCustomerViewport, { capture: true, passive: true });
    });
    trigger.addEventListener('click', loadInitialViewport);
    reset?.addEventListener('click', () => {
      shell.dataset.state = 'loading';
      status.dataset.state = 'loading';
      status.textContent = text.resetting;
      void actions.reset().catch(() => {
        shell.dataset.state = 'error';
        status.dataset.state = 'error';
        status.textContent = text.resetError;
      });
    });

    const update = (nextState) => {
      state = nextState;
      const justOpened = state.open && !wasOpen;
      if (!state.open && wasOpen) {
        locationRevision += 1;
        projection.collapseFilters();
        mapView?.closePreview?.();
        mapView?.clearPrices?.();
      }
      wasOpen = state.open;
      if (justOpened && dialogMode && previousBodyOverflow === null) {
        documentRef.addEventListener('keydown', closeOnEscape, true);
        previousBodyOverflow = documentRef.body.style.overflow;
        documentRef.body.style.overflow = 'hidden';
      } else if (!state.open && dialogMode && previousBodyOverflow !== null) {
        documentRef.removeEventListener('keydown', closeOnEscape, true);
        documentRef.body.style.overflow = previousBodyOverflow;
        previousBodyOverflow = null;
      }
      trigger.setAttribute('aria-expanded', String(state.open));
      trigger.dataset.selected = state.selectedPointId ? 'true' : 'false';
      trigger.textContent = changeTriggerOnSelection && state.selectedPointId ? text.change : text.choose;
      const pickupModeActive = isTriggerVisible();
      trigger.hidden = !pickupModeActive;
      const showSelectedPoint = selectedCardEnabled && pickupModeActive && Boolean(state.selectedPoint);
      selected.hidden = !showSelectedPoint;
      selectedName.replaceChildren();
      selectedAddress.replaceChildren();
      selectedAddress.hidden = true;
      selectedQuote.replaceChildren();
      selectedQuote.hidden = true;
      if (showSelectedPoint) {
        const summary = projectCustomerPointSummary(state.selectedPoint);
        const selectedSummary = [
          summary.title,
          summary.address,
        ].filter(Boolean).join(' · ');
        selectedName.textContent = summary.title;
        selectedAddress.textContent = summary.address;
        selectedAddress.hidden = summary.address === '';
        const aggregate = getAggregate();
        const quoteReady = aggregate && typeof aggregate.price_label === 'string'
          && aggregate.price_label.trim() !== '' && typeof aggregate.eta_label === 'string'
          && aggregate.eta_label.trim() !== '';
        selectedQuote.hidden = false;
        const aggregateFresh = isAggregateFresh();
        selectedQuote.dataset.state = state.selectionStatus === 'selecting'
          ? 'loading'
          : state.lastError || !aggregateFresh
            ? 'stale'
            : quoteReady ? 'ready' : 'unavailable';
        selectedQuote.textContent = state.selectionStatus === 'selecting'
          ? text.quoteLoading
          : state.lastError || !aggregateFresh
            ? text.quoteStale
            : quoteReady
              ? `${aggregate.price_label} · ${aggregate.eta_label}`
              : text.quoteUnavailable;
        selected.setAttribute(
          'aria-label',
          `${text.selected}: ${selectedSummary}. ${selectedQuote.textContent}`,
        );
      } else {
        selected.removeAttribute('aria-label');
      }
      panel.hidden = !state.open;
      listHost.hidden = locationPending || (catalog !== null && !catalog.hasSelection());
      if (locationPending) mapHost.hidden = true;
      if (overlay) overlay.hidden = !state.open;
      panel.setAttribute('aria-hidden', String(!state.open));
      if (reset) reset.hidden = !state.selectedPointId;

      let uiState = 'idle';
      if (state.lastError) {
        uiState = 'error';
        status.textContent = text.actionError;
      } else if (state.selectionStatus === 'selecting') {
        uiState = 'loading';
        status.textContent = text.saving;
      } else if (searchPhase === 'error' || searchPhase === 'retry') {
        uiState = 'error';
        status.textContent = text.loadError;
      } else if (searchPhase === 'loading') {
        uiState = 'loading';
        status.textContent = text.loading;
      } else if (state.selectedPoint) {
        uiState = 'success';
        status.textContent = selectedCardEnabled ? '' : sprintf(__('Selected: %s', 'yandex-delivery-for-woocommerce'), state.selectedPoint.name);
      } else if (state.selectedPointId) {
        uiState = 'success';
        status.textContent = __('Pickup point selected.', 'yandex-delivery-for-woocommerce');
      } else if (state.open && state.points.length === 0 && (!catalog || catalog.hasSelection())) {
        uiState = 'empty';
        status.textContent = text.empty;
      } else status.textContent = '';
      shell.dataset.state = uiState;
      panel.dataset.state = uiState;
      status.dataset.state = uiState;
      if (mapAvailable && state.open && searchPhase === 'empty' && !mapMessage) {
        mapMessage = text.mapEmpty;
      } else if (mapMessage === text.mapEmpty && searchPhase !== 'empty') {
        mapMessage = '';
      }
      renderMapStatus();

      if (state.open) {
        if (filtersEnabled) {
          const available = fixedFilters || filtersFromNormalizedPoints(state.points);
          const nextSignature = available.map(({ id }) => id).join('|');
          if (filterSignature !== nextSignature) {
            filterSignature = nextSignature;
            projection.setAvailableFilters(available);
            if (filterStateKey && filterStateByPackage.has(filterStateKey)) {
              projection.setFilters(filterStateByPackage.get(filterStateKey));
            }
          } else projection.render();
        } else projection.render();
      }
      const busy = state.selectionStatus === 'selecting';
      setBusy(busy);
      catalog?.setBusy(busy);
      if (busy) {
        setRetryAction(null);
      } else if (viewportRetry) {
        setRetryAction(viewportRetry);
      } else {
        setRetryAction(null);
      }
      if (justOpened) {
        refreshVisibleMap();
        focusPickerContent();
      }
    };

    viewportLoader = createViewportLoader({
      debounceMs: viewportDebounceMs,
      loadPoints: (bounds, options) => actions.searchPoints(bounds, options),
    });
    const unsubscribeViewport = viewportLoader.subscribe((viewportState) => {
      searchPhase = viewportState.status;
      viewportRetry = viewportState.retry;
      if (['ready', 'empty'].includes(searchPhase)) {
        actions.setPoints(viewportState.points);
        return;
      }
      update(state);
    });

    if (catalogControls !== null) {
      if (searchScope !== 'catalog' || typeof catalogControls !== 'function') {
        throw new TypeError('Catalog controls require catalog search.');
      }
      const controlsHost = documentRef.createElement('div');
      if (dialogMode) panel.querySelector('.ydwc-point-picker__feedback').prepend(controlsHost);
      else panel.insertBefore(controlsHost, listHost);
      catalog = catalogControls({
        host: controlsHost,
        searchPoints: (query) => actions.searchPoints(query),
        clearAddressSearch: () => projection.setSearch(''),
        setSearchState: ({ status: phase, points, retry }) => {
          searchPhase = phase;
          viewportRetry = retry;
          actions.setPoints(points);
          if (mapView && !mapFailed && points.length) {
            const lat = points.map((point) => point.lat);
            const lon = points.map((point) => point.long);
            void mapView.setViewport({
              south: Math.max(-90, Math.min(...lat) - 0.002),
              north: Math.min(90, Math.max(...lat) + 0.002),
              west: Math.max(-180, Math.min(...lon) - 0.002),
              east: Math.min(180, Math.max(...lon) + 0.002),
            }).catch(() => {});
          }
        },
      });
      listHost.hidden = !catalog.hasSelection();
    }

    return {
      update,
      checkoutContextChanged(available) {
        mapView?.invalidatePreviews?.(available);
        if (locationPending) {
          locationRevision += 1;
          if (available) loadInitialViewport();
          return;
        }
        const bounds = viewportLoader.getState().bbox;
        viewportLoader.cancel();
        if (available && bounds) viewportLoader.load(bounds);
      },
      destroy() {
        destroyed = true;
        documentRef.removeEventListener('keydown', closeOnEscape, true);
        catalog?.destroy();
        unsubscribeViewport();
        viewportLoader.cancel();
        mapResizeObserver?.disconnect();
        windowRef?.removeEventListener('resize', handleWindowResize);
        if (mapRefreshFrame !== null) windowRef?.cancelAnimationFrame?.(mapRefreshFrame);
        mapView?.destroy();
        if (previousBodyOverflow !== null) documentRef.body.style.overflow = previousBodyOverflow;
        overlay?.remove();
        shell.remove();
      },
    };
  };
};
