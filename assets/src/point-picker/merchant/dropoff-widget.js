import { createPointPicker } from '../core/point-picker.js';
import { createMerchantDropoffSource, MERCHANT_DROPOFF_MODE } from './dropoff-source.js';

export const merchantDropoffPoint = (point) => ({
  id: point.id,
  name: point.name,
  full_address: point.full_address,
  lat: point.latitude,
  long: point.longitude,
  type: point.type === 'terminal' ? 'terminal' : 'pickup_point',
  payment_methods: [],
  available_for_dropoff: true,
  operator_id: null,
  schedule: null,
  dayoffs: [],
  services: null,
});

/**
 * Configures the existing point-picker for merchant drop-off. Rendering and
 * core state remain owned by createPointPicker; this module supplies only the
 * explicit mode and merchant data source.
 */
export const createMerchantDropoffWidget = ({
  routes,
  request,
  storage,
  stationId,
  selectionSink,
  createPicker = createPointPicker,
  ...pickerOptions
}) => {
  if (!selectionSink && (typeof stationId !== 'string' || stationId.trim() === '')) {
    throw new TypeError('A merchant warehouse stationId is required.');
  }
  const source = createMerchantDropoffSource({ routes, request, storage });
  const pointSource = Object.freeze({
    search: async (city) => (await source.search(city)).map(merchantDropoffPoint),
  });
  const warehouseSink = {
    select: (point) => source.assign({ station_id: stationId, pickup_point_id: point.id, point }),
    reset: () => source.reset({ station_id: stationId }),
  };

  return createPicker({
    [MERCHANT_DROPOFF_MODE]: Object.freeze({ pointSource, selectionSink: selectionSink || warehouseSink }),
  }, pickerOptions);
};
