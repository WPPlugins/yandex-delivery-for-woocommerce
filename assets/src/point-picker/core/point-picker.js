import { PointPickerError, safeError } from './errors.js';
import { freezePickupPoint } from './point.js';

export const POINT_PICKER_SCHEMA_VERSION = 1;

const modes = new Set(['pickup', 'dropoff']);
const freezePoint = (point) => freezePickupPoint(point, 'invalid_point');

const freezeState = (state) => Object.freeze({
  ...state,
  points: Object.freeze([...state.points]),
  selectedPoint: state.selectedPoint ? (Object.isFrozen(state.selectedPoint) ? state.selectedPoint : freezePoint(state.selectedPoint)) : null,
  lastError: state.lastError ? Object.freeze({ ...state.lastError }) : null,
});

const assertModeMap = (modeMap) => {
  if (!modeMap || typeof modeMap !== 'object') {
    throw new PointPickerError('invalid_mode_map');
  }
  const entries = Object.entries(modeMap);
  if (entries.length === 0 || entries.some(([mode, adapters]) => !modes.has(mode)
    || !adapters || !adapters.pointSource || typeof adapters.pointSource.search !== 'function'
    || !adapters.selectionSink
    || (typeof adapters.selectionSink !== 'function' && (typeof adapters.selectionSink.select !== 'function' || typeof adapters.selectionSink.reset !== 'function')))) {
    throw new PointPickerError('invalid_mode_map');
  }
};

const defaultView = () => ({ update() {}, destroy() {} });

/**
 * The canonical point store and lifecycle shell. Rendering, viewport work, and checkout
 * mutations remain injected adapters owned by their respective boundaries.
 */
export const createPointPicker = (modeMap, { viewFactory = defaultView } = {}) => {
  assertModeMap(modeMap);
  if (typeof viewFactory !== 'function') {
    throw new PointPickerError('invalid_view_factory');
  }

  const initialMode = modeMap.pickup ? 'pickup' : Object.keys(modeMap)[0];
  let state = freezeState({
    schemaVersion: POINT_PICKER_SCHEMA_VERSION,
    mounted: false,
    open: false,
    mode: initialMode,
    points: [],
    selectedPoint: null,
    selectedPointId: null,
    selectionStatus: 'idle',
    lastError: null,
  });
  let root = null;
  let host = null;
  let view = null;
  let unsubscribeView = null;
  let destroyed = false;
  let mutation = null;
  let modeEpoch = 0;
  const subscribers = new Set();

  const assertLive = () => {
    if (destroyed) throw new PointPickerError('destroyed');
  };
  const emit = () => subscribers.forEach((listener) => listener(state));
  const commit = (changes) => {
    state = freezeState({ ...state, ...changes });
    emit();
    return state;
  };
  const actions = {
    open: (mode) => api.open(mode),
    close: () => api.close(),
    searchPoints: (bounds, options) => api.searchPoints(bounds, options),
    setPoints: (points) => api.setPoints(points),
    select: (pointId, context) => api.select(pointId, context),
    restoreSelection: (pointId, point) => api.restoreSelection(pointId, point),
    reset: () => api.reset(),
  };
  const currentSink = () => modeMap[state.mode].selectionSink;
  const sinkCall = (sink, method, point, context) => {
    if (typeof sink === 'function') return sink(point, context);
    return sink[method](point, context);
  };

  const api = {
    mount(nextRoot) {
      assertLive();
      if (typeof Element === 'undefined' || !(nextRoot instanceof Element)) {
        throw new PointPickerError('invalid_mount_root');
      }
      if (root === nextRoot) return state;
      if (root) throw new PointPickerError('already_mounted');

      const nextHost = document.createElement('div');
      nextHost.dataset.yandexDeliveryPointPicker = '1';
      nextRoot.appendChild(nextHost);
      commit({ mounted: true });
      try {
        const nextView = viewFactory({ host: nextHost, actions, initialState: state });
        if (!nextView || typeof nextView.update !== 'function' || typeof nextView.destroy !== 'function') {
          throw new PointPickerError('invalid_view');
        }
        root = nextRoot;
        host = nextHost;
        view = nextView;
        unsubscribeView = api.subscribe((snapshot) => view.update(snapshot));
      } catch (error) {
        nextHost.remove();
        commit({ mounted: false, open: false });
        throw error;
      }
      return state;
    },
    moveTo(nextRoot) {
      assertLive();
      nextRoot.appendChild(host);
      root = nextRoot;
    },
    checkoutContextChanged(available) {
      view?.checkoutContextChanged?.(available);
    },
    unmount() {
      assertLive();
      if (!root) return state;
      unsubscribeView();
      view.destroy();
      host.remove();
      root = null;
      host = null;
      view = null;
      unsubscribeView = null;
      return commit({ mounted: false, open: false });
    },
    destroy() {
      if (destroyed) return;
      if (root) api.unmount();
      destroyed = true;
      subscribers.clear();
    },
    open(nextMode = state.mode) {
      assertLive();
      if (!root) throw new PointPickerError('not_mounted');
      if (!modes.has(nextMode) || !modeMap[nextMode]) throw new PointPickerError('invalid_mode');
      if (nextMode !== state.mode) {
        modeEpoch += 1;
        return commit({ mode: nextMode, open: true, points: [], selectedPoint: null, selectedPointId: null, selectionStatus: 'idle', lastError: null });
      }
      return commit({ open: true });
    },
    close() {
      assertLive();
      return commit({ open: false });
    },
    searchPoints(bounds, options) {
      assertLive();
      return modeMap[state.mode].pointSource.search(bounds, options);
    },
    setPoints(points) {
      assertLive();
      if (!Array.isArray(points)) throw new PointPickerError('invalid_points');
      const normalized = points.map(freezePoint);
      const selectedPoint = state.selectedPoint || normalized.find((point) => point.id === state.selectedPointId) || null;
      return commit({ points: normalized, selectedPoint });
    },
    restoreSelection(pointId, point) {
      assertLive();
      if (pointId !== null && (typeof pointId !== 'string' || pointId.trim() === '')) {
        throw new PointPickerError('invalid_point_id');
      }
      if (pointId === null && point !== undefined && point !== null) {
        throw new PointPickerError('invalid_point_id');
      }
      const restoredPoint = point === undefined || point === null ? null : freezePoint(point);
      if (restoredPoint && restoredPoint.id !== pointId) {
        throw new PointPickerError('invalid_point_id');
      }
      const selectedPoint = pointId === null
        ? null
        : restoredPoint
          || state.points.find((candidate) => candidate.id === pointId)
          || (state.selectedPoint?.id === pointId ? state.selectedPoint : null);
      return commit({
        selectedPoint,
        selectedPointId: pointId,
        selectionStatus: pointId === null ? 'idle' : 'selected',
        lastError: null,
      });
    },
    async select(pointId, context = {}) {
      assertLive();
      if (mutation) throw new PointPickerError('selection_in_flight');
      const point = state.points.find((candidate) => candidate.id === pointId);
      if (!point) throw new PointPickerError('unknown_point');
      const token = { epoch: modeEpoch, mode: state.mode };
      mutation = token;
      commit({ selectionStatus: 'selecting', lastError: null });
      try {
        await sinkCall(currentSink(), 'select', point, context);
        if (destroyed || token !== mutation || token.epoch !== modeEpoch || token.mode !== state.mode) return state;
        return commit({ selectedPoint: point, selectedPointId: point.id, selectionStatus: 'selected', lastError: null });
      } catch (error) {
        if (!destroyed && token === mutation && token.epoch === modeEpoch && token.mode === state.mode) {
          commit({ selectionStatus: state.selectedPoint ? 'selected' : 'idle', lastError: safeError(error) });
        }
        throw error;
      } finally {
        if (mutation === token) mutation = null;
      }
    },
    async reset() {
      assertLive();
      if (mutation) throw new PointPickerError('selection_in_flight');
      const token = {};
      mutation = token;
      try {
        await sinkCall(currentSink(), 'reset');
        if (!destroyed && mutation === token) {
          return commit({ points: [], selectedPoint: null, selectedPointId: null, selectionStatus: 'idle', lastError: null });
        }
        return state;
      } finally {
        if (mutation === token) mutation = null;
      }
    },
    getState() {
      return state;
    },
    refresh() {
      assertLive();
      if (view) view.update(state);
      return state;
    },
    subscribe(listener) {
      assertLive();
      if (typeof listener !== 'function') throw new PointPickerError('invalid_subscriber');
      subscribers.add(listener);
      return () => subscribers.delete(listener);
    },
  };

  return Object.freeze(api);
};
