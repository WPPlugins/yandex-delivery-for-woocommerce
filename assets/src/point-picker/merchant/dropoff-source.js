import { freezePickupPoint } from '../core/point.js';

export const MERCHANT_DROPOFF_MODE = 'dropoff';

/**
 * Creates the data boundary used by the shared point-picker in merchant mode.
 *
 * The endpoint deliberately receives freshly constructed payloads instead of a
 * picker state object. That keeps checkout-only selection, quote and price
 * fields out of merchant requests.
 */
export const createMerchantDropoffSource = ({ routes, request, storage }) => {
  const persist = createMerchantDropoffStorage(storage);

  return {
    mode: MERCHANT_DROPOFF_MODE,

    async search({ geo_id } = {}) {
      if (!Number.isSafeInteger(geo_id) || geo_id <= 0) {
        throw new TypeError('An explicitly selected city is required.');
      }
      const response = await request(routes.search, { geo_id });

      return response.points;
    },

    async assign({ station_id, pickup_point_id, point }) {
      const response = await request(routes.assign, { station_id, pickup_point_id });
      persist.save(response.warehouse, point);

      return response.warehouse;
    },

    async reset({ station_id }) {
      const response = await request(routes.reset, { station_id });
      persist.remove(station_id);

      return response.warehouse;
    },
  };
};

/**
 * Stores the merchant assignment and its public display snapshot, keyed by
 * station. It is not checkout state and has no quote or price surface.
 */
export const createMerchantDropoffStorage = (storage) => ({
  save(warehouse, point) {
    let selectedPoint = null;
    try {
      if (point?.id === warehouse.dropoff_point_id) selectedPoint = freezePickupPoint(point);
    } catch (_) {
      selectedPoint = null;
    }
    storage.setItem(key(warehouse.station_id), JSON.stringify({
      station_id: warehouse.station_id,
      dropoff_point_id: warehouse.dropoff_point_id,
      selected_point: selectedPoint,
    }));
  },

  loadPoint(stationId, pointId) {
    try {
      const serialized = storage.getItem(key(stationId));
      const assignment = serialized ? JSON.parse(serialized) : null;
      if (assignment?.station_id !== stationId
        || assignment?.dropoff_point_id !== pointId
        || assignment?.selected_point?.id !== pointId) return null;

      return freezePickupPoint(assignment.selected_point);
    } catch (_) {
      return null;
    }
  },

  remove(stationId) {
    storage.removeItem(key(stationId));
  },
});

const key = (stationId) => `yandex-delivery:merchant-dropoff:${stationId}`;
