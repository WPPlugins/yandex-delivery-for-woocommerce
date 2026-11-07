export const PICKUP_RATE_SELECTOR_SCHEMA_VERSION = 1;

const invalid = (message) => new TypeError(`Invalid pickup rate ${message}.`);
const validId = (value) => typeof value === 'string' && value.trim() !== '';

const freezeState = (state) => Object.freeze({ ...state, rate: state.rate ? Object.freeze({ ...state.rate }) : null });

/**
 * Client state for the selection and exact-quote phases.
 *
 * The client never calculates a price: it sends only the active package and
 * point to a server-owned quote endpoint, and publishes a rate only when that
 * endpoint returns a matching exact quote reference.
 */
export const createPickupRateSelector = ({ packageId, requestExactQuote }) => {
  if (!validId(packageId) || typeof requestExactQuote !== 'function') throw invalid('configuration');

  let epoch = 0;
  let state = freezeState({ phase: 'selection_required', packageId, selectedPointId: null, rate: null });
  const listeners = new Set();
  const emit = () => listeners.forEach((listener) => listener(state));
  const commit = (changes) => {
    state = freezeState({ ...state, ...changes });
    emit();
    return state;
  };

  const acceptExactQuote = (response, pointId) => {
    if (!response || typeof response !== 'object'
      || response.schema_version !== PICKUP_RATE_SELECTOR_SCHEMA_VERSION
      || response.exact !== true
      || response.package_id !== packageId
      || response.pickup_point_id !== pointId
      || !validId(response.quote_reference)
      || !response.rate || !validId(response.rate.id)
      || !Number.isInteger(response.rate.minor_units) || response.rate.minor_units < 0) {
      throw invalid('exact quote response');
    }
    return { id: response.rate.id, minorUnits: response.rate.minor_units, quoteReference: response.quote_reference };
  };

  return Object.freeze({
    getState: () => state,
    subscribe(listener) {
      if (typeof listener !== 'function') throw invalid('subscriber');
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
    async selectPoint(pointId) {
      if (!validId(pointId)) throw invalid('point ID');
      const requestEpoch = ++epoch;
      commit({ phase: 'quoting', selectedPointId: pointId, rate: null });
      const response = await requestExactQuote({ schema_version: PICKUP_RATE_SELECTOR_SCHEMA_VERSION, package_id: packageId, pickup_point_id: pointId });
      if (requestEpoch !== epoch) return state;
      return commit({ phase: 'exact_rate_available', rate: acceptExactQuote(response, pointId) });
    },
    reset() {
      epoch += 1;
      return commit({ phase: 'selection_required', selectedPointId: null, rate: null });
    },
  });
};
